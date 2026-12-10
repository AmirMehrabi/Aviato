<?php

namespace Tests\Feature;

use App\Jobs\ProvisionCloudVirtualMachine;
use App\Jobs\RebuildCloudVirtualMachine;
use App\Jobs\ReconcilePendingVirtualMachine;
use App\Jobs\SendAdminOperationalSms;
use App\Models\AppSetting;
use App\Models\CloudImage;
use App\Models\Customer;
use App\Models\HetznerAccount;
use App\Models\HetznerServerType;
use App\Models\InfrastructureLocation;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\ProjectMember;
use App\Models\ProxmoxServer;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmBundle;
use App\Models\VmBundleLocationMapping;
use App\Services\CloudVmProvisioningService;
use App\Services\HetznerCloudService;
use App\Services\IpPoolService;
use App\Services\ProjectAccessService;
use App\Services\ProxmoxPlacementService;
use App\Services\ProxmoxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FundsCustomerWallet;
use Tests\TestCase;

class CloudVmProvisioningTest extends TestCase
{
    use FundsCustomerWallet, RefreshDatabase;

    private string $customerBaseUrl = 'https://cp.localhost';

    private const VALID_SSH_PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEaZGz5J0yLGlSd0oJ2vI4+HMH8YMft24+XUeUd/K5Xy customer@example.com';

    public function test_customer_can_queue_cloud_vps_and_reserve_ip(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();
        $image->update(['network_bridge' => 'vmbr0']);
        IpPool::query()->update(['network_bridge' => 'vmbr0']);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('assignedGuestIpAddresses');
        });

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'customer-vps-101',
            'hostname' => 'customer-vps-101',
            'login_username' => 'ubuntu',
            'ssh_public_key' => self::VALID_SSH_PUBLIC_KEY,
        ])->assertRedirect($this->customerBaseUrl.'/servers');

        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertSame($customer->id, $vm->customer_id);
        $this->assertSame($image->id, $vm->cloud_image_id);
        $this->assertNotSame('customer-vps-101', $vm->name);
        $this->assertMatchesRegularExpression('/^UBNT-'.now()->format('ym').'-2C4G40G-[A-Z0-9]{6}$/', $vm->name);
        $this->assertSame(strtolower($vm->name), $vm->hostname);
        $this->assertSame('192.168.10.50', $vm->ip_address);
        $this->assertSame('vmbr0', $vm->network_bridge);
        $this->assertNull($vm->login_password);
        $this->assertFalse($vm->retain_login_password);
        $this->assertStringStartsWith('$6$', $vm->login_password_hash);
        $password = session('provisioning_password');
        $this->assertSame($vm->login_password_hash, crypt($password, $vm->login_password_hash));
        $this->assertArrayNotHasKey('login_password_hash', $vm->toArray());
        $this->assertSame(VirtualMachine::PROVISION_PENDING, $vm->provisioning_status);

        $this->assertDatabaseHas('ip_addresses', [
            'address' => '192.168.10.50',
            'virtual_machine_id' => $vm->id,
            'status' => IpAddress::STATUS_RESERVED,
        ]);

        Bus::assertDispatched(ProvisionCloudVirtualMachine::class, fn ($job) => $job->options['initial_password'] === $password);
    }

    public function test_provisioning_uses_the_selected_node_vlan_even_when_it_is_blank(): void
    {
        $customer = Customer::factory()->create();
        [$image, $bundle] = $this->catalog('192.168.10.51');
        $image->update(['vlan_tag' => 200]);
        $mapping = $image->nodeMappings()->create([
            'proxmox_server_id' => $image->proxmox_server_id,
            'node' => $image->node,
            'template_vmid' => $image->template_vmid,
            'storage' => $image->storage,
            'network_bridge' => $image->network_bridge,
            'is_enabled' => true,
        ]);

        $this->mock(ProxmoxPlacementService::class, function ($mock) use ($mapping): void {
            $mock->shouldReceive('select')->twice()->andReturnUsing(fn () => [
                'mapping' => $mapping->fresh(),
                'snapshot' => [],
            ]);
        });

        $untagged = app(CloudVmProvisioningService::class)->create($customer, [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
        ], dispatch: false)['vm'];

        $this->assertSame($mapping->id, $untagged->cloud_image_node_mapping_id);
        $this->assertNull($untagged->vlan_tag);

        $mapping->update(['vlan_tag' => 200]);
        $tagged = app(CloudVmProvisioningService::class)->create($customer, [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
        ], dispatch: false)['vm'];

        $this->assertSame(200, $tagged->vlan_tag);
    }

    public function test_customer_create_page_marks_images_without_available_ip(): void
    {
        $customer = Customer::factory()->create();
        [$image] = $this->catalog();
        $pool = IpPool::query()->firstOrFail();
        IpAddress::create([
            'ip_pool_id' => $pool->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_RESERVED,
        ]);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertViewHas('ipAvailability', fn ($availability): bool => (int) $availability[$image->id] === 0)
            ->assertSee('ظرفیت IP محدود است');
    }

    public function test_customer_create_ignores_tampered_name_and_hostname(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create(['name' => 'Ali Customer']);
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'user-controlled-name',
            'hostname' => 'user-controlled-hostname',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers')
            ->assertSessionHas('provisioning_password');

        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertStringStartsWith('UBNT-'.now()->format('ym').'-2C4G40G-', $vm->name);
        $this->assertSame(strtolower($vm->name), $vm->hostname);
        $this->assertNotSame('user-controlled-name', $vm->name);
        $this->assertNotSame('user-controlled-hostname', $vm->hostname);
    }

    public function test_customer_create_requires_password_confirmation_when_password_is_entered(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'login_username' => 'ubuntu',
                'login_password' => 'secret-password',
                'login_password_confirmation' => 'different-password',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHasErrors('login_password');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_customer_creation_rejects_root_and_replaces_root_image_defaults(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        $project = $customer->ensureDefaultProject();
        $token = $customer->createToken('VM creation', ['vm:create'])->plainTextToken;
        [$image, $bundle] = $this->catalog('192.168.10.51');
        $image->update(['default_username' => 'root']);

        $this->actingAs($customer, 'customer');
        $portalUrl = $this->customerBaseUrl.'/servers';
        $apiUrl = '/api/v1/projects/'.$project->uuid.'/virtual-machines';
        $payload = ['cloud_image_id' => $image->id, 'vm_bundle_id' => $bundle->id];

        $this->from($portalUrl.'/create')->post($portalUrl, $payload + ['login_username' => 'root'])
            ->assertRedirect($portalUrl.'/create')
            ->assertSessionHasErrors('login_username');
        $this->withToken($token)->postJson($apiUrl, $payload + ['login_username' => ' RoOt '])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.login_username.0', 'The root username is not allowed. Choose a different username.');
        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);

        $this->post($portalUrl, $payload)->assertRedirect($portalUrl);
        $this->withToken($token)->postJson($apiUrl, $payload + ['login_username' => ''])->assertCreated();
        $this->assertSame(['aviato', 'aviato'], VirtualMachine::query()->pluck('login_username')->all());
    }

    public function test_customer_create_rejects_invalid_ssh_public_key(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'login_username' => 'ubuntu',
                'ssh_public_key' => 'not-a-public-key',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHasErrors('ssh_public_key');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_customer_create_rejects_ssh_key_with_invalid_decoded_blob(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();
        $mismatchedBlob = base64_encode(pack('N', strlen('ssh-rsa')).'ssh-rsa');

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'login_username' => 'ubuntu',
                'ssh_public_key' => 'ssh-ed25519 '.$mismatchedBlob.' customer@example.com',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHasErrors('ssh_public_key');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_create_uses_local_ip_pool_as_source_of_truth_when_reserving(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog('192.168.10.51');

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'customer-vps-102',
            'hostname' => 'customer-vps-102',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers');

        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertSame('192.168.10.50', $vm->ip_address);
        $this->assertDatabaseHas('ip_addresses', [
            'address' => '192.168.10.50',
            'virtual_machine_id' => $vm->id,
            'status' => IpAddress::STATUS_RESERVED,
        ]);
    }

    public function test_customer_cannot_queue_cloud_vps_without_available_ip(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();
        $pool = IpPool::query()->firstOrFail();
        IpAddress::create([
            'ip_pool_id' => $pool->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_RESERVED,
        ]);

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'no-ip-vps',
        ])->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHasErrors('cloud_image_id');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_generated_customer_vm_names_are_unique_for_same_customer_and_bundle(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create(['name' => 'Repeat Customer']);
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog('192.168.10.51');

        $this->actingAs($customer, 'customer');

        for ($i = 0; $i < 2; $i++) {
            $this->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'login_username' => 'ubuntu',
            ])->assertRedirect($this->customerBaseUrl.'/servers');
        }

        $names = VirtualMachine::query()->pluck('name')->all();
        $this->assertCount(2, $names);
        $this->assertCount(2, array_unique($names));
        $this->assertSame(array_map('strtolower', $names), VirtualMachine::query()->pluck('hostname')->all());
    }

    public function test_proxmox_cloud_init_encodes_sshkeys_and_applies_vlan_tag(): void
    {
        [$image] = $this->catalog();
        $server = $image->proxmoxServer;
        $capturedPayload = null;

        Http::fake(function (HttpRequest $request) use (&$capturedPayload) {
            if (str_ends_with($request->url(), '/nodes/pve1/qemu/101/config')) {
                $capturedPayload = $request->data();

                return Http::response(['data' => null]);
            }

            return Http::response(['data' => null]);
        });

        $result = app(ProxmoxService::class)->configureCloudInit($server, [
            'node' => 'pve1',
            'vmid' => 101,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'login_username' => 'ubuntu',
            'login_password' => 'secret-password',
            'ssh_public_key' => self::VALID_SSH_PUBLIC_KEY."\n",
            'network_bridge' => 'vmbr0',
            'vlan_tag' => 120,
        ]);

        $this->assertSame('ssh-ed25519%20AAAAC3NzaC1lZDI1NTE5AAAAIEaZGz5J0yLGlSd0oJ2vI4%2BHMH8YMft24%2BXUeUd%2FK5Xy%20customer%40example.com', $capturedPayload['sshkeys'] ?? null);
        $this->assertSame('virtio,bridge=vmbr0,firewall=1,tag=120', $capturedPayload['net0'] ?? null);
        $this->assertArrayNotHasKey('sshkeys', $result['payload']);
        $this->assertArrayNotHasKey('cipassword', $result['payload']);
    }

    public function test_disabled_cloud_init_image_ignores_guest_access_fields(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $bundle] = $this->catalog();
        $image->update(['cloud_init_enabled' => false]);

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'plain-template-vps',
            'hostname' => 'should-not-apply',
            'login_username' => 'should-not-apply',
            'login_password' => 'should-not-apply',
            'ssh_public_key' => self::VALID_SSH_PUBLIC_KEY,
        ])->assertRedirect($this->customerBaseUrl.'/servers');

        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertNull($vm->hostname);
        $this->assertNull($vm->login_username);
        $this->assertNull($vm->login_password);
        $this->assertNull($vm->ssh_public_key);
    }

    public function test_provisioning_filters_the_reserved_ip_without_cloud_init(): void
    {
        Queue::fake();
        AppSetting::setValue(AppSetting::SMS_GATEWAY, 'kavenegar');
        $admin = User::factory()->create(['phone' => '09121234567']);
        [$image, $bundle] = $this->catalog();
        $image->update(['cloud_init_enabled' => false]);
        $customer = Customer::factory()->create();
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'created_by_customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'template_vmid' => $image->template_vmid,
            'name' => 'plain-template-vps',
            'node' => $image->node,
            'storage' => $image->storage,
            'network_bridge' => $image->network_bridge,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
        ]);

        $address = IpAddress::create([
            'ip_pool_id' => IpPool::query()->firstOrFail()->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_RESERVED,
            'virtual_machine_id' => $vm->id,
        ]);
        $vm->update(['ip_address_id' => $address->id, 'ip_address' => $address->address]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('nextVmid')->once()->andReturn(['vmid' => 101]);
            $mock->shouldReceive('assignedGuestVmids')->once()->andReturn([]);
            $mock->shouldReceive('cloneCloudTemplate')->once()->andReturn(['task_id' => null]);
            $mock->shouldReceive('configureCloudInit')->never();
            $mock->shouldReceive('resizeDisk')->never();
            $mock->shouldReceive('regenerateCloudInit')->never();
            $mock->shouldReceive('vmConfig')->once()->andReturn([]);
            $mock->shouldReceive('applyVmIpAntiSpoofing')->once()
                ->withArgs(fn ($server, $node, $vmid, $ip): bool => $node === 'pve1' && $vmid === 101 && $ip === '192.168.10.50')
                ->ordered()->andReturn(['mac_address' => '02:00:00:00:00:01']);
            $mock->shouldReceive('startVm')->once()->ordered()->andReturn(['task_id' => null]);
        });

        Queue::assertNotPushed(SendAdminOperationalSms::class);

        (new ProvisionCloudVirtualMachine($vm->id))->handle(
            app(ProxmoxService::class),
            app(IpPoolService::class),
        );

        $this->assertSame(VirtualMachine::PROVISION_READY, $vm->refresh()->provisioning_status);
        $this->assertSame('02:00:00:00:00:01', $vm->mac_address);
        $this->assertSame('192.168.10.50', $vm->ip_address);
        Queue::assertPushed(SendAdminOperationalSms::class, fn ($job) => $job->recipientId === $admin->id
            && $job->reference === (string) $vm->id && $job->detail === $address->address);
    }

    public function test_hetzner_provisioning_queues_the_admin_sms_with_the_provider_ip(): void
    {
        Queue::fake();
        AppSetting::setValue(AppSetting::SMS_GATEWAY, 'kavenegar');
        $admin = User::factory()->create(['phone' => '09121234567']);
        $customer = Customer::factory()->create(['name' => 'Public Cloud Creator']);
        [$image, $bundle] = $this->catalog();
        $account = HetznerAccount::create(['name' => 'Cloud test', 'api_token' => 'test-token', 'is_active' => true]);
        $location = InfrastructureLocation::create([
            'provider' => 'hetzner', 'name' => 'Germany', 'remote_name' => 'fsn1', 'hetzner_account_id' => $account->id,
        ]);
        $type = HetznerServerType::create(['hetzner_account_id' => $account->id, 'remote_id' => 101, 'name' => 'cx-test']);
        VmBundleLocationMapping::create([
            'vm_bundle_id' => $bundle->id, 'infrastructure_location_id' => $location->id,
            'hetzner_server_type_id' => $type->id, 'is_active' => true,
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'created_by_customer_id' => $customer->id, 'name' => 'hetzner-vm',
            'provider' => 'hetzner', 'infrastructure_location_id' => $location->id,
            'vm_bundle_id' => $bundle->id, 'cloud_image_id' => $image->id,
            'provider_metadata' => ['hetzner_price' => ['monthly_price_irr' => 1000000]],
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40, 'provisioning_status' => VirtualMachine::PROVISION_PENDING,
        ]);
        $this->mock(HetznerCloudService::class, function ($mock): void {
            $mock->shouldReceive('createServer')->once()->andReturn(['server' => ['id' => 55], 'action' => ['id' => 310]]);
            $mock->shouldReceive('waitForAction')->once()->andReturnUsing(function (): array {
                Queue::assertNotPushed(SendAdminOperationalSms::class);

                return ['status' => 'success'];
            });
            $mock->shouldReceive('server')->once()->andReturn([
                'id' => 55, 'status' => 'running', 'public_net' => ['ipv6' => ['ip' => '2001:db8::55']],
            ]);
        });

        app()->call([new ProvisionCloudVirtualMachine($vm->id), 'handle']);

        $this->assertSame('2001:db8::55', $vm->fresh()->ip_address);
        Queue::assertPushed(SendAdminOperationalSms::class, fn ($job) => $job->recipientId === $admin->id
            && $job->detail === '2001:db8::55' && $job->actorName === 'Public Cloud Creator');
    }

    public function test_provisioning_skips_a_vmid_retained_by_a_deleted_panel_record(): void
    {
        [$image, $bundle] = $this->catalog();
        $image->update(['cloud_init_enabled' => false]);
        $customer = Customer::factory()->create();
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'template_vmid' => $image->template_vmid,
            'name' => 'new-vps-after-deletion',
            'node' => $image->node,
            'storage' => $image->storage,
            'network_bridge' => $image->network_bridge,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 0,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
        ]);
        VirtualMachine::create([
            'customer_id' => Customer::factory()->create()->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vmid' => 101,
            'name' => 'deleted-old-vps',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'status' => VirtualMachine::STATUS_DELETED,
            'provisioning_status' => VirtualMachine::PROVISION_FAILED,
            'deleted_at' => now()->subDay(),
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('nextVmid')->once()->andReturn(['vmid' => 101]);
            $mock->shouldReceive('assignedGuestVmids')->once()->andReturn([]);
            $mock->shouldReceive('cloneCloudTemplate')->once()->withArgs(fn ($server, array $options): bool => (int) $options['newid'] === 102)->andReturn(['task_id' => null]);
            $mock->shouldReceive('configureCloudInit')->never();
            $mock->shouldReceive('resizeDisk')->never();
            $mock->shouldReceive('regenerateCloudInit')->never();
            $mock->shouldReceive('startVm')->never();
            $mock->shouldReceive('vmConfig')->once()->andReturn([]);
        });

        (new ProvisionCloudVirtualMachine($vm->id, ['start_after_create' => false]))->handle(
            app(ProxmoxService::class),
            app(IpPoolService::class),
        );

        $this->assertSame(102, $vm->refresh()->vmid);
        $this->assertSame(VirtualMachine::PROVISION_READY, $vm->provisioning_status);
    }

    public function test_rebuild_filters_the_reserved_ip_without_cloud_init(): void
    {
        [$image, $bundle] = $this->catalog();
        $image->update(['cloud_init_enabled' => false]);
        $vm = VirtualMachine::create([
            'customer_id' => Customer::factory()->create()->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 101, 'template_vmid' => $image->template_vmid,
            'name' => 'plain-template-vps', 'node' => $image->node, 'storage' => $image->storage,
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40, 'ip_count' => 1,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
            'remote_state' => ['rebuild_requested_at' => now()->toISOString()],
        ]);
        $address = IpAddress::create([
            'ip_pool_id' => IpPool::query()->firstOrFail()->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_ASSIGNED,
            'virtual_machine_id' => $vm->id,
        ]);
        $vm->update(['ip_address_id' => $address->id, 'ip_address' => $address->address]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturnNull();
            $mock->shouldReceive('cloneCloudTemplate')->once()->andReturn(['task_id' => null]);
            $mock->shouldNotReceive('configureCloudInit');
            $mock->shouldReceive('applyVmIpAntiSpoofing')->once()
                ->withArgs(fn ($server, $node, $vmid, $ip, $interface, $bridge): bool => $node === 'pve1'
                    && $vmid === 101 && $ip === '192.168.10.50' && $interface === 'net0' && $bridge === null)
                ->ordered()->andReturn(['mac_address' => '02:00:00:00:00:01']);
            $mock->shouldReceive('startVm')->once()->ordered()->andReturn(['task_id' => null]);
            $mock->shouldReceive('vmConfig')->once()->andReturn([]);
        });

        (new RebuildCloudVirtualMachine($vm->id))->handle(app(ProxmoxService::class), app(IpPoolService::class));

        $this->assertSame(VirtualMachine::PROVISION_READY, $vm->refresh()->provisioning_status);
        $this->assertSame('02:00:00:00:00:01', $vm->mac_address);
    }

    public function test_cloud_image_minimum_resources_are_enforced(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'name' => 'too-small',
            'login_username' => 'ubuntu',
            'cpu_cores' => 1,
            'ram_gb' => 1,
            'disk_gb' => 10,
        ])->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_customer_below_wallet_threshold_cannot_queue_cloud_vps(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 4799999]);
        [$image, $bundle] = $this->catalog();
        $bundle->update(['monthly_price' => 9600000]);

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'blocked-vps',
            'hostname' => 'ubuntu-blocked-vps',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_depleted_customer_cannot_bypass_wallet_guard_with_custom_resources(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 0]);
        [$image] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error', 'برای ساخت ماشین مجازی، ابتدا کیف پول را شارژ کنید.');

        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_enabled_vm_creation_charge_is_collected_from_wallet(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, true, 'boolean', 'billing');
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_PERCENTAGE, 10, 'float', 'billing');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 4800000]);
        [$image, $bundle] = $this->catalog();
        $bundle->update(['monthly_price' => 9600000]);

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'charged-vps',
            'hostname' => 'ubuntu-charged-vps',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers');

        $vm = VirtualMachine::query()->firstOrFail();

        $this->assertSame(3840000, $customer->wallet()->firstOrFail()->balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'customer_id' => $customer->id,
            'type' => 'charge',
            'amount' => -960000,
            'reference_type' => $vm->getMorphClass(),
            'reference_id' => $vm->id,
        ]);

        $transaction = $customer->walletTransactions()->firstOrFail();
        $this->assertSame('vm_creation_fee', $transaction->metadata['category']);
        $this->assertSame(10, $transaction->metadata['percentage']);

        Bus::assertDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_unverified_customer_cannot_create_more_than_configured_vm_slots(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 2, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog('192.168.10.52');

        $this->actingAs($customer, 'customer');

        foreach (['first-vps', 'second-vps'] as $name) {
            $this->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'name' => $name,
                'login_username' => 'ubuntu',
            ])->assertRedirect($this->customerBaseUrl.'/servers');
        }

        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'name' => 'third-vps',
                'login_username' => 'ubuntu',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('virtual_machines', 2);
    }

    public function test_unverified_customer_limit_zero_requires_national_code_before_first_vm(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 0, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'name' => 'blocked-before-verification',
                'login_username' => 'ubuntu',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error', 'برای ادامه، کد ملی حساب خود را تأیید کنید.');

        $this->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertSee('برای ساخت ماشین، تأیید حساب لازم است', false)
            ->assertSee('برای ادامه، کد ملی حساب خود را تأیید کنید.', false)
            ->assertSee('تأیید کد ملی حساب', false)
            ->assertDontSee('customerVmCreate({', false);

        $this->get($this->customerBaseUrl.'/profile')
            ->assertOk()
            ->assertSee('نیازمند تایید کد ملی', false)
            ->assertSee('نیازمند تایید', false)
            ->assertDontSee('0 / بدون سقف');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_deleted_vm_keeps_unverified_quota_slot_during_cooldown(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 2, 'integer', 'customer');
        AppSetting::setValue(AppSetting::CUSTOMER_DELETED_VM_COOLDOWN_DAYS, 30, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        foreach (['deleted-a', 'deleted-b'] as $name) {
            VirtualMachine::create([
                'customer_id' => $customer->id,
                'proxmox_server_id' => $image->proxmox_server_id,
                'vm_bundle_id' => $bundle->id,
                'cloud_image_id' => $image->id,
                'name' => $name,
                'node' => $image->node,
                'cpu_cores' => 2,
                'ram_gb' => 4,
                'disk_gb' => 40,
                'ip_count' => 1,
                'status' => VirtualMachine::STATUS_DELETED,
                'provisioning_status' => VirtualMachine::PROVISION_READY,
                'deleted_at' => now()->subDays(3),
            ]);
        }

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'name' => 'blocked-by-cooldown',
                'login_username' => 'ubuntu',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('virtual_machines', 2);
    }

    public function test_deleted_vm_no_longer_counts_after_cooldown(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 2, 'integer', 'customer');
        AppSetting::setValue(AppSetting::CUSTOMER_DELETED_VM_COOLDOWN_DAYS, 30, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'old-deleted',
            'node' => $image->node,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_DELETED,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'deleted_at' => now()->subDays(31),
        ]);

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'allowed-after-cooldown',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers');

        $this->assertDatabaseCount('virtual_machines', 2);
    }

    public function test_verified_customer_uses_configured_verified_vm_limit(): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::CUSTOMER_VERIFIED_VM_LIMIT, 1, 'integer', 'customer');

        $customer = Customer::factory()->create([
            'national_code' => '0100000002',
            'national_code_hash' => hash('sha256', '0100000002'),
            'national_code_verified_at' => now(),
        ]);
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'existing-vps',
            'node' => $image->node,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')
            ->post($this->customerBaseUrl.'/servers', [
                'cloud_image_id' => $image->id,
                'vm_bundle_id' => $bundle->id,
                'name' => 'blocked-verified-vps',
                'login_username' => 'ubuntu',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('virtual_machines', 1);
    }

    public function test_customer_create_rejects_bundle_not_whitelisted_for_image(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000000]);
        [$image, $allowedBundle] = $this->catalog();
        $disallowedBundle = VmBundle::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'cpu_cores' => 4,
            'ram_gb' => 8,
            'disk_gb' => 80,
            'ip_count' => 1,
            'monthly_price' => 1490000,
            'is_active' => true,
        ]);

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/create')->post($this->customerBaseUrl.'/servers', [
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $disallowedBundle->id,
            'name' => 'blocked-by-whitelist',
            'login_username' => 'ubuntu',
        ])->assertRedirect($this->customerBaseUrl.'/servers/create')
            ->assertSessionHasErrors('vm_bundle_id');

        $this->assertDatabaseCount('virtual_machines', 0);
        Bus::assertNotDispatched(ProvisionCloudVirtualMachine::class);
    }

    public function test_create_page_exposes_os_family_and_version_options(): void
    {
        $customer = Customer::factory()->create();
        [$image, $bundle] = $this->catalog();

        $this->actingAs($customer, 'customer');
        $response = $this->get($this->customerBaseUrl.'/servers/create');

        $response->assertOk();
        $this->assertSame('ubuntu', $response->viewData('osFamilies')[0]['key']);
        $this->assertSame('Ubuntu', $response->viewData('osFamilies')[0]['label']);
        $this->assertTrue($response->viewData('cloudImages')->contains($image));
        $viewImage = $response->viewData('cloudImages')->firstWhere('id', $image->id);
        $this->assertSame([$bundle->id], $viewImage->allowedBundles->pluck('id')->all());
        $response->assertDontSee('quota.limit > 0', false);
        $response->assertDontSee('حساب هنوز با کد ملی تایید نشده است.');
        $response->assertDontSee('حساب با کد ملی تایید شده است.');
        $response->assertDontSee('هزینه اولیه ساخت');
        $response->assertDontSee('creation_charge_label');
        $response->assertDontSee('vmCreationChargeEnabled');
    }

    public function test_create_page_shows_profile_verification_message_when_unverified_customer_is_quota_blocked(): void
    {
        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 1, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'existing-unverified-vps',
            'node' => $image->node,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertSee('برای ساخت ماشین، تأیید حساب لازم است', false)
            ->assertSee('برای ادامه، کد ملی حساب خود را تأیید کنید.', false)
            ->assertSee('تأیید کد ملی حساب', false)
            ->assertDontSee('quota.limit > 0', false)
            ->assertDontSee('حساب هنوز با کد ملی تایید نشده است.')
            ->assertDontSee('هزینه اولیه ساخت')
            ->assertDontSee('customerVmCreate({', false);
    }

    public function test_create_page_shows_limited_availability_message_when_verified_customer_is_quota_blocked(): void
    {
        AppSetting::setValue(AppSetting::CUSTOMER_VERIFIED_VM_LIMIT, 1, 'integer', 'customer');

        $customer = Customer::factory()->create([
            'national_code' => '0100000002',
            'national_code_hash' => hash('sha256', '0100000002'),
            'national_code_verified_at' => now(),
        ]);
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();

        VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'existing-verified-vps',
            'node' => $image->node,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertSee('سقف ساخت ماشین این فضای کاری تکمیل شده است', false)
            ->assertSee('ظرفیت ساخت ماشین برای حساب مالک این فضای کاری تکمیل شده است.', false)
            ->assertDontSee('تأیید کد ملی حساب')
            ->assertDontSee('quota.limit > 0', false)
            ->assertDontSee('حساب با کد ملی تایید شده است.')
            ->assertDontSee('هزینه اولیه ساخت')
            ->assertDontSee('customerVmCreate({', false);
    }

    public function test_member_sees_owner_aware_verification_blocker_without_profile_action(): void
    {
        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 0, 'integer', 'customer');

        $owner = Customer::factory()->create(['name' => 'Workspace Owner']);
        $member = Customer::factory()->create(['name' => 'Workspace Member']);
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $member->id,
            'role' => ProjectMember::ROLE_MEMBER,
        ]);
        $owner->wallet()->update(['balance' => 10000000]);

        $this->actingAs($member, 'customer');
        $this->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertSee('این فضای کاری هنوز آماده ساخت ماشین نیست', false)
            ->assertSee('Workspace Owner', false)
            ->assertSee('حساب شما مشکلی ندارد و لازم نیست پروفایل خود را تغییر دهید.', false)
            ->assertSee('انتخاب فضای کاری دیگر', false)
            ->assertDontSee('تأیید کد ملی حساب', false)
            ->assertDontSee('افزایش اعتبار', false)
            ->assertDontSee('تراکنش ها', false)
            ->assertDontSee('customerVmCreate({', false);
    }

    public function test_create_page_shows_wallet_top_up_message_only_as_a_blocker(): void
    {
        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 1000]);
        [, $bundle] = $this->catalog();
        $bundle->update(['monthly_price' => 9600000]);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/servers/create')
            ->assertOk()
            ->assertSee('کیف پول کافی نیست', false)
            ->assertSee('برای ساخت این ماشین مجازی موجودی کیف پول باید حداقل', false)
            ->assertSee('افزایش موجودی کیف پول', false)
            ->assertDontSee('هزینه اولیه ساخت');
    }

    public function test_customer_can_poll_owned_server_statuses(): void
    {
        $owner = Customer::factory()->create();
        $other = Customer::factory()->create();
        [$image, $bundle] = $this->catalog();

        $owned = VirtualMachine::create([
            'customer_id' => $owner->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'poll-owned',
            'hostname' => 'poll-owned',
            'node' => $image->node,
            'ip_address' => '192.168.10.50',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
        ]);

        $foreign = VirtualMachine::create([
            'customer_id' => $other->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'name' => 'poll-foreign',
            'hostname' => 'poll-foreign',
            'node' => $image->node,
            'ip_address' => '192.168.10.51',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($owner, 'customer');
        $this->getJson($this->customerBaseUrl.'/servers/statuses?ids[]='.$owned->uuid.'&ids[]='.$foreign->uuid)
            ->assertOk()
            ->assertJsonCount(1, 'servers')
            ->assertJsonPath('servers.0.id', $owned->uuid)
            ->assertJsonPath('servers.0.status_label', 'خاموش')
            ->assertJsonPath('servers.0.provisioning_pending', true)
            ->assertJsonPath('servers.0.console_ready', false)
            ->assertJsonPath('servers.0.console_unavailable_reason', 'سرور برای اتصال به کنسول آماده نیست.')
            ->assertJsonPath('servers.0.ssh_ready', false)
            ->assertJsonPath('servers.0.ssh_label', 'اتصال در انتظار');

        $owned->forceFill([
            'vmid' => 101,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ])->save();

        $this->getJson($this->customerBaseUrl.'/servers/statuses?ids[]='.$owned->uuid)
            ->assertOk()
            ->assertJsonPath('servers.0.status_label', 'روشن')
            ->assertJsonPath('servers.0.provisioning_pending', false)
            ->assertJsonPath('servers.0.ssh_ready', true)
            ->assertJsonPath('servers.0.ssh_label', 'SSH آماده')
            ->assertJsonPath('servers.0.console_ready', true)
            ->assertJsonPath('servers.0.console_unavailable_reason', null);

        $owned->update(['provider_metadata' => ['guest_type' => 'lxc']]);

        $this->getJson($this->customerBaseUrl.'/servers/statuses?ids[]='.$owned->uuid)
            ->assertOk()
            ->assertJsonPath('servers.0.console_ready', false)
            ->assertJsonPath('servers.0.console_unavailable_reason', 'کنسول برای این نوع سرور در دسترس نیست.');
    }

    public function test_stale_pending_reconciliation_marks_matching_remote_vm_ready(): void
    {
        $customer = Customer::factory()->create();
        [$image, $bundle] = $this->catalog();
        $pool = IpPool::query()->firstOrFail();
        $address = IpAddress::create([
            'ip_pool_id' => $pool->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_RESERVED,
            'reserved_at' => now()->subMinutes(15),
        ]);

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'provider' => VirtualMachine::PROVIDER_PROXMOX,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'ip_address_id' => $address->id,
            'ip_address' => $address->address,
            'vmid' => 123,
            'name' => 'pending-match',
            'hostname' => 'pending-match',
            'node' => $image->node,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
        ]);
        $address->forceFill(['virtual_machine_id' => $vm->id])->save();

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')
                ->once()
                ->andReturn(['name' => 'pending-match']);
            $mock->shouldReceive('vmStatus')
                ->once()
                ->andReturn(['status' => 'running']);
        });

        (new ReconcilePendingVirtualMachine($vm->id))->handle(
            app(ProxmoxService::class),
            app(IpPoolService::class),
        );

        $vm->refresh();
        $address->refresh();

        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->status);
        $this->assertSame(VirtualMachine::PROVISION_READY, $vm->provisioning_status);
        $this->assertSame(IpAddress::STATUS_ASSIGNED, $address->status);
        $this->assertSame('matched_ready', data_get($vm->remote_state, 'reconcile_result'));
    }

    public function test_customer_can_queue_vm_rebuild_with_strong_confirmation(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        [$image, $bundle] = $this->catalog();

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 108,
            'template_vmid' => $image->template_vmid,
            'name' => 'rebuild-me',
            'hostname' => 'old-host',
            'node' => $image->node,
            'storage' => $image->storage,
            'os_template' => $image->name,
            'network_bridge' => $image->network_bridge,
            'login_username' => 'ubuntu',
            'login_password' => 'old-password',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild')
            ->assertOk()
            ->assertSee('value="old-host" dir="ltr" readonly', false);

        $this->post($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild', [
            'rebuild_confirmation' => 'rebuild-me',
            'hostname' => 'new-host',
            'login_username' => 'admin',
            'login_password' => 'new-password',
        ])->assertRedirect($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild');

        $vm->refresh();
        $this->assertDatabaseHas('vm_activities', ['virtual_machine_id' => $vm->id, 'event' => 'rebuild', 'outcome' => 'requested']);
        $this->assertSame(VirtualMachine::PROVISION_PENDING, $vm->provisioning_status);
        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->status);
        $this->assertSame('old-host', $vm->hostname);
        $this->assertSame('admin', $vm->login_username);
        $this->assertSame('new-password', $vm->login_password);
        $this->assertNotNull(data_get($vm->remote_state, 'rebuild_started_at'));

        Bus::assertDispatched(RebuildCloudVirtualMachine::class);
    }

    public static function rebuildCreationOverrides(): array
    {
        return [
            'inherited' => [null, 50000],
            'free' => [0, 0],
            'custom' => [20, 100000],
        ];
    }

    #[DataProvider('rebuildCreationOverrides')]
    public function test_customer_rebuild_charges_configured_rebuild_fee(?int $percentage, int $expectedCharge): void
    {
        Bus::fake();

        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, true, 'boolean', 'billing');
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_PERCENTAGE, 10, 'float', 'billing');
        AppSetting::setValue(AppSetting::VM_REBUILD_FEE_MULTIPLIER_PERCENTAGE, 50, 'float', 'billing');

        $customer = Customer::factory()->create();
        if ($percentage !== null) {
            $customer->billingSetting()->create(['vm_creation_charge_percentage' => $percentage]);
        }
        $customer->wallet()->update(['balance' => 500000]);
        [$image, $bundle] = $this->catalog();
        $bundle->update(['monthly_price' => 1000000]);

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 108,
            'template_vmid' => $image->template_vmid,
            'name' => 'rebuild-fee',
            'hostname' => 'rebuild-fee',
            'node' => $image->node,
            'storage' => $image->storage,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now(),
        ]);

        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild', [
            'rebuild_confirmation' => 'rebuild-fee',
        ])->assertRedirect($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild');

        $this->assertSame(500000 - $expectedCharge, $customer->wallet()->firstOrFail()->balance);
        if ($expectedCharge > 0) {
            $this->assertDatabaseHas('wallet_transactions', [
                'customer_id' => $customer->id,
                'type' => 'charge',
                'amount' => -$expectedCharge,
                'reference_type' => $vm->getMorphClass(),
                'reference_id' => $vm->id,
            ]);
            $this->assertSame('vm_rebuild_fee', $customer->walletTransactions()->firstOrFail()->metadata['category']);
        } else {
            $this->assertSame(0, $customer->walletTransactions()->where('type', 'charge')->count());
        }
        Bus::assertDispatched(RebuildCloudVirtualMachine::class);
    }

    public function test_customer_rebuild_requires_exact_server_name_confirmation(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        [$image, $bundle] = $this->catalog();

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 108,
            'template_vmid' => $image->template_vmid,
            'name' => 'needs-confirmation',
            'hostname' => 'needs-confirmation',
            'node' => $image->node,
            'storage' => $image->storage,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        $this->actingAs($customer, 'customer');
        $this->from($this->customerBaseUrl.'/servers/'.$vm->uuid)
            ->post($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild', [
                'rebuild_confirmation' => 'wrong-name',
            ])
            ->assertRedirect($this->customerBaseUrl.'/servers/'.$vm->uuid)
            ->assertSessionHasErrors('rebuild_confirmation');

        $this->assertSame(VirtualMachine::PROVISION_READY, $vm->refresh()->provisioning_status);
        Bus::assertNotDispatched(RebuildCloudVirtualMachine::class);
    }

    public function test_stale_rebuild_job_cannot_shutdown_a_ready_running_vm(): void
    {
        [$image, $bundle] = $this->catalog();
        $customer = Customer::factory()->create();
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 109,
            'template_vmid' => $image->template_vmid,
            'name' => 'ready-running-vm',
            'hostname' => 'ready-running-vm',
            'node' => $image->node,
            'storage' => $image->storage,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'remote_state' => ['rebuild_requested_at' => now()->subMinute()->toISOString()],
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('vmConfigOrNull');
            $mock->shouldNotReceive('vmStatus');
            $mock->shouldNotReceive('shutdownVm');
            $mock->shouldNotReceive('deleteVm');
        });

        (new RebuildCloudVirtualMachine($vm->id))->handle(
            app(ProxmoxService::class),
            app(IpPoolService::class),
        );

        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
    }

    public function test_rebuild_job_refuses_to_delete_reused_remote_vmid(): void
    {
        [$image, $bundle] = $this->catalog();
        $customer = Customer::factory()->create();

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'cloud_image_id' => $image->id,
            'vmid' => 108,
            'template_vmid' => $image->template_vmid,
            'name' => 'panel-owned-vm',
            'hostname' => 'panel-owned-vm',
            'node' => $image->node,
            'storage' => $image->storage,
            'login_username' => 'ubuntu',
            'login_password' => 'secret-password',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_PENDING,
            'remote_state' => ['rebuild_started_at' => now()->toISOString()],
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturn(['name' => 'someone-elses-vm']);
            $mock->shouldReceive('deleteVm')->never();
            $mock->shouldReceive('cloneCloudTemplate')->never();
        });

        (new RebuildCloudVirtualMachine($vm->id))->handle(
            app(ProxmoxService::class),
            app(IpPoolService::class),
        );

        $vm->refresh();
        $this->assertSame(VirtualMachine::PROVISION_FAILED, $vm->provisioning_status);
        $this->assertStringContainsString('does not belong', data_get($vm->remote_state, 'rebuild_error'));
    }

    /**
     * @return array{CloudImage, VmBundle}
     */
    public function test_new_server_rebuild_preserves_hash_without_recoverable_password(): void
    {
        Bus::fake();
        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 10000000]);
        [$image, $bundle] = $this->catalog();
        $hash = VirtualMachine::hashCloudInitPassword('original-secret');
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $image->proxmox_server_id,
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'modern-server', 'node' => $image->node,
            'vmid' => 101, 'template_vmid' => $image->template_vmid,
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40,
            'status' => 'running', 'provisioning_status' => 'ready',
            'retain_login_password' => false, 'login_password_hash' => $hash,
        ]);
        $this->actingAs($customer, 'customer');
        $this->post($this->customerBaseUrl.'/servers/'.$vm->uuid.'/rebuild', ['rebuild_confirmation' => 'modern-server'])->assertSessionHasNoErrors();
        $this->assertSame($hash, $vm->refresh()->cloudInitPassword());
        $this->assertNull($vm->login_password);
        Bus::assertDispatched(RebuildCloudVirtualMachine::class);
    }

    public function test_windows_bootstrap_password_is_encrypted_in_queue_payload(): void
    {
        $job = new ProvisionCloudVirtualMachine(123, ['bootstrap_password' => 'temporary-windows-secret']);
        $queue = app('queue')->connection('sync');
        $payload = (new \ReflectionMethod($queue, 'createPayload'))->invoke($queue, $job, 'provisioning');
        $this->assertStringNotContainsString('temporary-windows-secret', $payload);
        $command = json_decode($payload, true)['data']['command'];
        $this->assertStringContainsString('temporary-windows-secret', Crypt::decryptString($command));
    }

    public static function customerCreationOverrides(): array
    {
        return [
            'portal inherited' => [false, null, null, 800000],
            'api inherited' => [true, null, null, 800000],
            'portal free' => [false, null, 0, 0],
            'api free' => [true, null, 0, 0],
            'portal custom' => [false, null, 60, 600000],
            'api custom' => [true, null, 60, 600000],
            'portal disabled' => [false, false, null, 0],
            'api disabled' => [true, false, null, 0],
        ];
    }

    #[DataProvider('customerCreationOverrides')]
    public function test_creation_uses_owner_override_for_preview_minimum_balance_and_charge(bool $api, ?bool $enabled, ?int $percentage, int $expectedCharge): void
    {
        Bus::fake();
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, true, 'boolean', 'billing');
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_PERCENTAGE, 80, 'float', 'billing');
        $owner = Customer::factory()->create();
        $member = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create(['customer_id' => $member->id, 'role' => ProjectMember::ROLE_ADMIN]);
        $owner->billingSetting()->create([
            'vm_creation_charge_enabled' => $enabled, 'vm_creation_charge_percentage' => $percentage,
        ]);
        $member->billingSetting()->create(['vm_creation_charge_percentage' => 10]);
        $minimumBalance = max(500000, $expectedCharge);
        $owner->wallet()->update(['balance' => $minimumBalance]);
        [$image, $bundle] = $this->catalog();
        $bundle->update(['monthly_price' => 1000000]);
        $this->actingAs($member, 'customer')->withSession([ProjectAccessService::SESSION_KEY => $project->id]);
        $this->get($this->customerBaseUrl.'/servers/create')->assertOk()
            ->assertViewHas('creationPricing', fn ($pricing) => $pricing->amount(1000000) === $expectedCharge
                && $pricing->minimumBalance(1000000) === $minimumBalance);
        $payload = ['cloud_image_id' => $image->id, 'vm_bundle_id' => $bundle->id, 'display_name' => 'owner-pricing'];
        if ($api) {
            $token = $member->createToken('VM creation', ['vm:create'])->plainTextToken;
            $this->withToken($token)->postJson('/api/v1/projects/'.$project->uuid.'/virtual-machines', $payload)
                ->assertCreated();
        } else {
            $this->post($this->customerBaseUrl.'/servers', $payload)
                ->assertRedirect($this->customerBaseUrl.'/servers')->assertSessionHasNoErrors();
        }
        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertSame($project->id, $vm->project_id);
        $this->assertSame($minimumBalance - $expectedCharge, $owner->wallet()->firstOrFail()->balance);
        $this->assertSame(10000000, $member->wallet()->firstOrFail()->balance);
        $transactions = $owner->walletTransactions()->where('type', 'charge')->get();
        if ($expectedCharge === 0) {
            $this->assertCount(0, $transactions);
        } else {
            $this->assertCount(1, $transactions);
            $this->assertSame(-$expectedCharge, $transactions->first()->amount);
            $this->assertEquals($percentage ?? 80, $transactions->first()->metadata['percentage']);
            $this->assertSame($percentage === null ? 'global' : 'customer', $transactions->first()->metadata['settings_sources']['percentage']);
        }
        Bus::assertDispatched(ProvisionCloudVirtualMachine::class);
    }

    private function catalog(string $poolEnd = '192.168.10.50'): array
    {
        $server = ProxmoxServer::create([
            'name' => 'THR Proxmox',
            'datacenter' => 'THR-1',
            'host' => 'pve.local',
            'port' => 8006,
            'realm' => 'pam',
            'username' => 'root',
            'api_token_id' => 'root@pam!panel',
            'api_token_secret' => 'secret',
            'is_active' => true,
            'maintenance_mode' => false,
        ]);

        $image = CloudImage::create([
            'proxmox_server_id' => $server->id,
            'name' => 'Ubuntu 24.04',
            'slug' => 'ubuntu-2404',
            'os_family' => 'ubuntu',
            'os_version' => '24.04 LTS',
            'logo_key' => 'ubuntu',
            'node' => 'pve1',
            'template_vmid' => 9000,
            'default_username' => 'ubuntu',
            'storage' => 'local-lvm',
            'disk_device' => 'scsi0',
            'network_bridge' => 'vmbr1',
            'ostype' => 'l26',
            'min_cpu_cores' => 2,
            'min_ram_gb' => 4,
            'min_disk_gb' => 40,
            'is_active' => true,
        ]);

        IpPool::create([
            'proxmox_server_id' => $server->id,
            'name' => 'THR public',
            'node' => 'pve1',
            'network_bridge' => 'vmbr1',
            'gateway' => '192.168.10.1',
            'prefix_length' => 24,
            'nameservers' => '1.1.1.1',
            'start_ip' => '192.168.10.50',
            'end_ip' => $poolEnd,
            'is_active' => true,
        ]);

        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 790000,
            'is_active' => true,
        ]);

        $image->allowedBundles()->sync([$bundle->id]);

        return [$image, $bundle];
    }
}

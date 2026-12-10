<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Jobs\DeleteVirtualMachineJob;
use App\Jobs\MoveVirtualMachinesToNodeJob;
use App\Models\CloudImage;
use App\Models\Customer;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\ProjectMember;
use App\Models\ProxmoxServer;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmBundle;
use App\Notifications\VmNodeMoveNotification;
use App\Services\ProxmoxService;
use App\Services\VirtualMachineNodeMoveService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminVirtualMachineActionsTest extends TestCase
{
    use RefreshDatabase;

    private string $adminBaseUrl = 'https://admin.localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'console.proxy_path' => '/console-ws',
            'portals.admin.domain' => 'admin.localhost',
            'portals.customer.domain' => 'cp.localhost',
        ]);
    }

    public function test_vm_index_displays_creation_dates_and_sorts_by_them(): void
    {
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $newer = $this->readyVm($customer, ['name' => 'newer-vm', 'created_at' => '2026-10-15 12:00:00']);
        $newer->forceFill(['created_at' => '2026-10-15 12:00:00'])->save();
        $older = $newer->replicate(['uuid']);
        $older->forceFill(['name' => 'older-vm', 'vmid' => 102, 'created_at' => '2026-10-01 12:00:00']);
        $older->save();

        $this->actingAs($admin, 'admin')
            ->get($this->adminBaseUrl.'/virtual-machines')
            ->assertOk()
            ->assertSee('تاریخ ایجاد')
            ->assertSee('data-sort-column="created_at"', false)
            ->assertSee('2026/10/15')
            ->assertSee('2026/10/01')
            ->assertViewHas('vms', fn ($vms) => $vms->modelKeys() === [$newer->id, $older->id]);

        foreach (['asc' => [$older->id, $newer->id], 'desc' => [$newer->id, $older->id]] as $direction => $ids) {
            $this->get($this->adminBaseUrl.'/virtual-machines?sort=created_at&direction='.$direction)
                ->assertOk()
                ->assertViewHas('vms', fn ($vms) => $vms->modelKeys() === $ids);
        }
    }

    public function test_admin_can_open_vm_console_page(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());

        $this->actingAs($admin, 'admin');

        $this->get($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console')
            ->assertOk()
            ->assertSee('کنسول مدیریتی ماشین')
            ->assertSee($vm->name);
    }

    public function test_admin_can_create_console_proxy_session(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmEffectiveConfig')->once()->andReturn(['vga' => 'std']);
            $mock->shouldReceive('qemuConsoleSession')
                ->once()
                ->andReturn([
                    'port' => 5901,
                    'ticket' => 'PVEVNC:admin-ticket',
                ]);
        });

        $this->actingAs($admin, 'admin');

        $response = $this->postJson($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console/session')
            ->assertOk()
            ->assertJsonPath('password', 'PVEVNC:admin-ticket');

        $this->assertStringStartsWith('/console-ws/'.$vm->proxmox_server_id.'/nodes/pve1/qemu/101/vncwebsocket?', $response->json('websocket_url'));
    }

    public function test_console_records_admin_actor_and_shows_both_portals_session_history(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());
        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmEffectiveConfig')->once()->andReturn(['vga' => 'std']);
            $mock->shouldReceive('qemuConsoleSession')->once()->andReturn(['port' => 5901, 'ticket' => 'private-admin-ticket']);
        });
        $this->actingAs($admin, 'admin');
        $this->postJson($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console/session')->assertOk();
        $entry = $vm->activities()->where('event', 'console.session')->sole();
        $this->assertSame('admin', $entry->metadata['portal']);
        $this->assertSame($admin->id, $entry->metadata['actor_id']);
        $this->assertStringNotContainsString('private-admin-ticket', $entry->toJson());
        $this->get($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console')->assertOk()
            ->assertSee($admin->name)->assertSee($entry->metadata['reference'])
            ->assertViewHas('powerActions', fn ($actions) => array_column($actions, 'key') === ['stop', 'force-stop']);
    }

    public function test_console_access_does_not_grant_power_controls(): void
    {
        $admin = User::factory()->create(['role' => AdminRole::Custom, 'permissions' => ['virtual-machines.read', 'virtual-machines.console']]);
        $vm = $this->readyVm(Customer::factory()->create());
        $this->actingAs($admin, 'admin')->get($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console')
            ->assertOk()->assertViewHas('powerActions', [])->assertDontSee('برق سرور');
        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/stop')->assertForbidden();
    }

    public function test_console_failure_does_not_expose_provider_exception_to_admin(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());
        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmEffectiveConfig')->once()->andReturn(['vga' => 'std']);
            $mock->shouldReceive('qemuConsoleSession')->once()->andThrow(new \RuntimeException('private-provider-secret'));
        });
        $this->actingAs($admin, 'admin')->postJson($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/console/session')
            ->assertUnprocessable()->assertJsonPath('code', 'upstream')->assertJsonStructure(['reference'])
            ->assertDontSee('private-provider-secret');
    }

    public function test_admin_delete_queues_remote_delete_for_connected_vm(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());

        $this->actingAs($admin, 'admin');

        $this->delete($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->adminBaseUrl.'/virtual-machines')
            ->assertSessionHas('status');

        $this->assertSame(VirtualMachine::STATUS_DELETING, $vm->fresh()->status);
        Bus::assertDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_admin_delete_marks_panel_record_deleted_when_proxmox_connection_is_missing(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), [
            'node' => null,
        ]);

        $this->actingAs($admin, 'admin');

        $this->delete($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->adminBaseUrl.'/virtual-machines')
            ->assertSessionHas('status');

        $vm->refresh();

        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertNull($vm->vmid);
        $this->assertNotNull($vm->deleted_at);
        $this->assertSame('local_finalize', data_get($vm->remote_state, 'delete_steps.0.step'));
        $this->assertSame('missing_proxmox_connection', data_get($vm->remote_state, 'delete_finalized_by'));
        $notice = $admin->notifications()->where('data->event', 'vm_deleted_admin')->sole()->data;
        $this->assertSame('vm_deleted_admin', $notice['event']);
        $this->assertSame($admin->name, $notice['actor_name']);
        $this->assertStringContainsString('رکورد ماشین فقط از پنل آویاتو حذف شد.', $notice['body']);
        $this->get($notice['url'])->assertOk()->assertSee($vm->display_name)->assertSee('حذف‌شده');
        Bus::assertNotDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_admin_stop_shuts_down_remote_vm_before_marking_panel_stopped(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('shutdownVm')
                ->once()
                ->andReturn(['task_id' => 'UPID:pve1:shutdown']);
            $mock->shouldReceive('vmConfig')->twice()->andReturn([]);
            $mock->shouldReceive('taskStatus')->once()->andReturn(['status' => 'stopped', 'exitstatus' => 'OK']);
            $mock->shouldReceive('vmStatus')->once()->andReturn(['status' => 'stopped']);
        });

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/stop', [
            'power_generation' => 0,
        ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $vm->refresh();

        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->status);
        $this->assertNotNull($vm->last_stopped_at);
        $this->assertSame(1, data_get($vm->desired_state, 'power_generation'));
        $this->assertSame('admin_stop', data_get($vm->desired_state, 'power_intent_source'));
    }

    public function test_admin_can_request_force_stop_separately_from_shutdown(): void
    {
        Queue::fake();
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());
        $this->actingAs($admin, 'admin')->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/force-stop', [
            'power_generation' => 0, 'confirm_force_stop' => 1,
        ])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseHas('vm_operations', ['virtual_machine_id' => $vm->id, 'action' => 'force-stop', 'actor_type' => 'admin', 'actor_id' => $admin->id]);
    }

    public function test_admin_stale_stop_request_cannot_override_a_newer_start_intent(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), [
            'desired_state' => [
                'status' => VirtualMachine::STATUS_RUNNING,
                'power_generation' => 4,
            ],
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('shutdownVm');
        });

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/stop', [
            'power_generation' => 3,
        ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $vm->refresh();

        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->status);
        $this->assertSame(4, data_get($vm->desired_state, 'power_generation'));
    }

    public function test_admin_cannot_start_vm_when_billing_owner_wallet_is_negative(): void
    {
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $vm = $this->readyVm($customer);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('stopVm');
            $mock->shouldNotReceive('startVm');
        });

        app(WalletService::class)->charge($customer, 1000, 'کسر آزمایشی');

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/start')
            ->assertRedirect()
            ->assertSessionHas('error');

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->status);
    }

    public function test_admin_create_persists_selected_proxmox_node_storage_and_os_template(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $server = ProxmoxServer::create([
            'name' => 'THR Proxmox',
            'datacenter' => 'THR-1',
            'host' => 'pve.local',
            'port' => 8006,
            'realm' => 'pam',
            'username' => 'root',
            'api_token_id' => 'root@pam!panel',
            'api_token_secret' => 'secret',
            'verify_tls' => false,
            'is_active' => true,
            'maintenance_mode' => false,
        ]);
        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter-create',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 100000,
            'is_active' => true,
        ]);
        $image = CloudImage::create([
            'proxmox_server_id' => $server->id,
            'name' => 'Ubuntu 24.04',
            'slug' => 'ubuntu-2404-create-admin-test',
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
            'cloud_init_enabled' => true,
        ]);
        $image->allowedBundles()->sync([$bundle->id]);

        IpPool::create([
            'proxmox_server_id' => $server->id,
            'name' => 'PVE2 public',
            'node' => 'pve2',
            'network_bridge' => 'vmbr1',
            'gateway' => '192.168.20.1',
            'prefix_length' => 24,
            'nameservers' => '1.1.1.1',
            'start_ip' => '192.168.20.50',
            'end_ip' => '192.168.20.50',
            'is_active' => true,
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('assignedGuestIpAddresses');
        });

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines', [
            'customer_id' => $customer->id,
            'proxmox_server_id' => $server->id,
            'cloud_image_id' => $image->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'admin-created-vps',
            'hostname' => 'admin-created-vps',
            'node' => 'pve2',
            'storage' => 'fast-zfs',
            'os_template' => 'Ubuntu 24.04 PVE2',
            'login_username' => 'ubuntu',
        ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $vm = VirtualMachine::query()->where('name', 'admin-created-vps')->firstOrFail();

        $this->assertSame('pve2', $vm->node);
        $this->assertSame('fast-zfs', $vm->storage);
        $this->assertSame('Ubuntu 24.04 PVE2', $vm->os_template);
        $this->assertSame('192.168.20.50', $vm->ip_address);
    }

    public function test_admin_can_change_vm_ip_and_push_cloud_init_network_config(): void
    {
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 100000,
            'is_active' => true,
        ]);
        $vm = $this->readyVm($customer, ['vm_bundle_id' => $bundle->id]);
        $image = CloudImage::create([
            'proxmox_server_id' => $vm->proxmox_server_id,
            'name' => 'Ubuntu 24.04',
            'slug' => 'ubuntu-2404-admin-test',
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
            'cloud_init_enabled' => true,
        ]);
        $vm->update(['cloud_image_id' => $image->id]);

        $oldPool = IpPool::create([
            'proxmox_server_id' => $vm->proxmox_server_id,
            'name' => 'Old public',
            'node' => 'pve1',
            'network_bridge' => 'vmbr1',
            'gateway' => '192.168.10.1',
            'prefix_length' => 24,
            'nameservers' => '1.1.1.1',
            'start_ip' => '192.168.10.50',
            'end_ip' => '192.168.10.50',
            'is_active' => true,
        ]);
        $oldAddress = IpAddress::create([
            'ip_pool_id' => $oldPool->id,
            'virtual_machine_id' => $vm->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_ASSIGNED,
            'reserved_at' => now(),
            'assigned_at' => now(),
        ]);
        $vm->update(['ip_address_id' => $oldAddress->id]);

        $newPool = IpPool::create([
            'proxmox_server_id' => $vm->proxmox_server_id,
            'name' => 'New public',
            'node' => 'pve1',
            'network_bridge' => 'vmbr1',
            'gateway' => '10.20.30.1',
            'prefix_length' => 24,
            'nameservers' => '8.8.8.8',
            'start_ip' => '10.20.30.10',
            'end_ip' => '10.20.30.10',
            'is_active' => true,
        ]);
        $newAddress = IpAddress::create([
            'ip_pool_id' => $newPool->id,
            'address' => '10.20.30.10',
            'status' => IpAddress::STATUS_AVAILABLE,
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('setVmNetworkLinkState')
                ->twice()
                ->andReturn(['task_id' => 'UPID:pve1:link']);
            $mock->shouldReceive('configureCloudInit')
                ->once()
                ->withArgs(fn ($server, array $options): bool => $options['ipconfig0'] === 'ip=10.20.30.10/24,gw=10.20.30.1'
                    && $options['nameserver'] === '8.8.8.8'
                    && $options['node'] === 'pve1'
                    && $options['vmid'] === 101)
                ->andReturn(['task_id' => 'UPID:pve1:config']);
            $mock->shouldReceive('waitForTask')
                ->times(4)
                ->andReturn(['status' => 'OK']);
            $mock->shouldReceive('regenerateCloudInit')
                ->once()
                ->andReturn(['task_id' => 'UPID:pve1:cloudinit']);
            $mock->shouldReceive('applyVmIpAntiSpoofing')
                ->once()
                ->andReturn(['mac_address' => 'BC:24:11:AA:22:33', 'allowed_ip' => '10.20.30.10']);
        });

        $this->actingAs($admin, 'admin');

        $this->put($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid, [
            'customer_id' => $customer->id,
            'project_id' => $vm->project_id,
            'proxmox_server_id' => $vm->proxmox_server_id,
            'vm_bundle_id' => $bundle->id,
            'ip_pool_id' => $newPool->id,
            'ip_address_id' => $newAddress->id,
            'vmid' => $vm->vmid,
            'name' => $vm->name,
            'hostname' => $vm->hostname,
            'node' => $vm->node,
            'storage' => $vm->storage,
            'os_template' => $vm->os_template,
            'iso_volume' => $vm->iso_volume,
            'network_bridge' => $vm->network_bridge,
            'tax_exempt' => $vm->tax_exempt,
        ])
            ->assertRedirect($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid)
            ->assertSessionHas('status');

        $vm->refresh();
        $oldAddress->refresh();
        $newAddress->refresh();

        $this->assertSame('10.20.30.10', $vm->ip_address);
        $this->assertSame('vmbr1', $vm->network_bridge);
        $this->assertSame(IpAddress::STATUS_RELEASED, $oldAddress->status);
        $this->assertNull($oldAddress->virtual_machine_id);
        $this->assertSame(IpAddress::STATUS_ASSIGNED, $newAddress->status);
        $this->assertSame($vm->id, $newAddress->virtual_machine_id);
        $this->assertSame('10.20.30.10', data_get($vm->remote_state, 'cloudinit_network_ip'));
    }

    public function test_admin_can_cleanup_failed_deleting_record_when_proxmox_connection_is_missing(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), [
            'node' => null,
            'status' => VirtualMachine::STATUS_DELETING,
            'delete_failed_at' => now(),
            'delete_error' => 'VM is missing Proxmox server, node, or VMID.',
        ]);

        $this->actingAs($admin, 'admin');

        $this->delete($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->adminBaseUrl.'/virtual-machines')
            ->assertSessionHas('status');

        $vm->refresh();

        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertNull($vm->delete_error);
        $this->assertNotNull($vm->deleted_at);
        Bus::assertNotDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_admin_node_move_request_queues_background_job(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), ['node' => 'pve1']);

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/move-node', [
            'vm_ids' => [$vm->id],
            'target_node' => 'pve2',
            'mode' => 'reconcile_only',
        ])->assertRedirect()->assertSessionHas('status');

        Bus::assertDispatched(MoveVirtualMachinesToNodeJob::class);
        $this->assertSame('pve1', $vm->fresh()->node);
    }

    public function test_admin_vm_edit_page_exposes_individual_queued_node_move_form(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), ['node' => 'pve1']);

        $this->actingAs($admin, 'admin');

        $this->get($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/edit')
            ->assertOk()
            ->assertSee('انتقال Node')
            ->assertSee('virtual-machines/move-node')
            ->assertSee('name="vm_ids[]"', false)
            ->assertSee('pve2 - THR Proxmox');
    }

    public function test_node_move_job_can_reconcile_vm_node_when_remote_vm_already_exists_on_target(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), ['node' => 'pve1']);
        Notification::fake();

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmStatus')
                ->once()
                ->withArgs(fn ($server, string $node, int $vmid): bool => $node === 'pve1' && $vmid === 101)
                ->andReturn(null);
            $mock->shouldReceive('vmStatus')
                ->once()
                ->withArgs(fn ($server, string $node, int $vmid): bool => $node === 'pve2' && $vmid === 101)
                ->andReturn(['status' => 'running']);
            $mock->shouldReceive('vmConfigOrNull')
                ->once()
                ->andReturn(['name' => 'customer-vps-101']);
            $mock->shouldNotReceive('migrateVm');
        });

        $job = new MoveVirtualMachinesToNodeJob([$vm->id], 'pve2', 'reconcile_only', false, $admin->id);
        $job->handle(app(VirtualMachineNodeMoveService::class));

        $vm->refresh();

        $this->assertSame('pve2', $vm->node);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->status);
        $this->assertSame('reconciled', $vm->remote_state['node_move']['action']);
        Notification::assertSentTo($admin, VmNodeMoveNotification::class);
    }

    public function test_node_move_job_can_migrate_vm_to_target_node_before_updating_panel_record(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), ['node' => 'pve1']);
        Notification::fake();

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmStatus')
                ->once()
                ->withArgs(fn ($server, string $node, int $vmid): bool => $node === 'pve1' && $vmid === 101)
                ->andReturn(['status' => 'stopped']);
            $mock->shouldReceive('vmStatus')
                ->once()
                ->withArgs(fn ($server, string $node, int $vmid): bool => $node === 'pve2' && $vmid === 101)
                ->andReturn(null);
            $mock->shouldReceive('migrateVm')
                ->once()
                ->withArgs(fn ($server, string $source, string $target, int $vmid): bool => $source === 'pve1' && $target === 'pve2' && $vmid === 101)
                ->andReturn(['task_id' => 'UPID:pve1:move']);
            $mock->shouldReceive('waitForTask')
                ->once()
                ->withArgs(fn ($server, string $node, string $task): bool => $node === 'pve1' && $task === 'UPID:pve1:move')
                ->andReturn(['status' => 'stopped', 'exitstatus' => 'OK']);
            $mock->shouldReceive('vmStatus')
                ->once()
                ->withArgs(fn ($server, string $node, int $vmid): bool => $node === 'pve2' && $vmid === 101)
                ->andReturn(['status' => 'stopped']);
            $mock->shouldReceive('vmConfigOrNull')
                ->once()
                ->andReturn(['name' => 'customer-vps-101']);
        });

        $job = new MoveVirtualMachinesToNodeJob([$vm->id], 'pve2', 'migrate', false, $admin->id);
        $job->handle(app(VirtualMachineNodeMoveService::class));

        $vm->refresh();

        $this->assertSame('pve2', $vm->node);
        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->status);
        $this->assertSame('migrated', $vm->remote_state['node_move']['action']);
        $this->assertSame('UPID:pve1:move', $vm->remote_state['node_move']['task_id']);
        Notification::assertSentTo($admin, VmNodeMoveNotification::class);
    }

    public function test_node_move_job_does_not_update_panel_when_vm_is_missing_on_both_nodes(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create(), ['node' => 'pve1']);
        Notification::fake();

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmStatus')->twice()->andReturn(null);
            $mock->shouldNotReceive('migrateVm');
            $mock->shouldNotReceive('vmConfigOrNull');
        });

        $job = new MoveVirtualMachinesToNodeJob([$vm->id], 'pve2', 'reconcile_only', false, $admin->id);
        $job->handle(app(VirtualMachineNodeMoveService::class));

        $this->assertSame('pve1', $vm->fresh()->node);
        Notification::assertSentTo($admin, VmNodeMoveNotification::class);
    }

    public function test_admin_can_transfer_vm_to_specific_target_customer_workspace(): void
    {
        $admin = User::factory()->create();
        $sourceCustomer = Customer::factory()->create(['name' => 'Source Customer']);
        $targetCustomer = Customer::factory()->create(['name' => 'Target Customer']);
        $sourceProject = $sourceCustomer->ensureDefaultProject();
        $targetCustomer->ensureDefaultProject();
        $targetProject = $targetCustomer->ownedProjects()->create([
            'name' => 'Production Workspace',
            'slug' => 'production-workspace',
            'is_default' => false,
        ]);
        $targetProject->members()->create([
            'customer_id' => $targetCustomer->id,
            'role' => ProjectMember::ROLE_OWNER,
        ]);
        $vm = $this->readyVm($sourceCustomer, [
            'project_id' => $sourceProject->id,
            'unbilled_amount' => 0,
        ]);

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/transfer', [
            'to_customer_id' => $targetCustomer->id,
            'to_project_id' => $targetProject->id,
            'notes' => 'Move to production workspace.',
            'confirm_transfer' => '1',
        ])
            ->assertRedirect($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid)
            ->assertSessionHas('status');

        $vm->refresh();

        $this->assertSame($targetCustomer->id, $vm->customer_id);
        $this->assertSame($targetProject->id, $vm->project_id);
        $this->assertDatabaseHas('vm_transfers', [
            'virtual_machine_id' => $vm->id,
            'from_customer_id' => $sourceCustomer->id,
            'to_customer_id' => $targetCustomer->id,
            'from_project_id' => $sourceProject->id,
            'to_project_id' => $targetProject->id,
            'initiated_by_user_id' => $admin->id,
        ]);
    }

    public function test_admin_transfer_rejects_workspace_not_owned_by_target_customer(): void
    {
        $admin = User::factory()->create();
        $sourceCustomer = Customer::factory()->create();
        $targetCustomer = Customer::factory()->create();
        $otherCustomer = Customer::factory()->create();
        $targetCustomer->ensureDefaultProject();
        $otherProject = $otherCustomer->ensureDefaultProject();
        $vm = $this->readyVm($sourceCustomer);

        $this->actingAs($admin, 'admin');

        $this->post($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'/transfer', [
            'to_customer_id' => $targetCustomer->id,
            'to_project_id' => $otherProject->id,
            'confirm_transfer' => '1',
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('to_project_id');

        $this->assertSame($sourceCustomer->id, $vm->fresh()->customer_id);
        $this->assertDatabaseMissing('vm_transfers', [
            'virtual_machine_id' => $vm->id,
            'to_project_id' => $otherProject->id,
        ]);
    }

    public function test_vm_detail_paginates_history_and_polls_without_rendering_forms(): void
    {
        $admin = User::factory()->create();
        $vm = $this->readyVm(Customer::factory()->create());
        for ($i = 0; $i < 12; $i++) {
            $vm->operations()->create(['action' => 'shutdown', 'status' => 'succeeded', 'actor_type' => 'admin', 'actor_id' => $admin->id]);
            $vm->upgradeOrders()->createQuietly(['customer_id' => $vm->customer_id, 'type' => 'hardware', 'status' => 'succeeded', 'before_snapshot' => [], 'after_snapshot' => []]);
            $vm->configurationChanges()->create(['actor_id' => $admin->id, 'request_key' => (string) Str::uuid(), 'kind' => 'pricing', 'reason' => 'Reviewed price', 'before' => [], 'after' => [], 'effective_at' => now()]);
        }
        $url = $this->adminBaseUrl.'/virtual-machines/'.$vm->uuid;
        $response = $this->actingAs($admin, 'admin')->get($url);
        $response->assertOk()->assertViewHas('operations', fn ($items) => $items->count() === 10 && $items->total() === 12)
            ->assertSee('adminVmDetail')->assertDontSee('window.location.reload()', false);
        $this->get($url.'?operations_page=2')->assertOk()
            ->assertViewHas('operations', fn ($items) => $items->count() === 2);
        $this->get($url.'?upgrades_page=2&changes_page=2')->assertOk()
            ->assertViewHas('upgradeHistory', fn ($items) => $items->count() === 2)
            ->assertViewHas('configurationHistory', fn ($items) => $items->count() === 2);
        $this->get($url.'?operation_status=failed')->assertOk()->assertViewHas('operations', fn ($items) => $items->total() === 0);
        $this->getJson($url.'?status_only=1')->assertOk()->assertJsonPath('status', 'running')
            ->assertJsonPath('locked', false)->assertJsonStructure(['generation', 'provisioning', 'operation']);
        $vm->operations()->create(['action' => 'shutdown', 'status' => 'queued', 'active_vm_id' => $vm->id, 'actor_type' => 'admin']);
        $this->getJson($url.'?status_only=1')->assertOk()->assertJsonPath('locked', true);
    }

    public function test_vm_status_requires_admin_authentication(): void
    {
        $vm = $this->readyVm(Customer::factory()->create());
        $this->getJson($this->adminBaseUrl.'/virtual-machines/'.$vm->uuid.'?status_only=1')->assertRedirect();
    }

    public function test_vm_status_and_history_respect_admin_read_permissions(): void
    {
        $vm = $this->readyVm(Customer::factory()->create());
        $admin = User::factory()->create(['role' => AdminRole::Custom, 'permissions' => []]);
        $url = $this->adminBaseUrl.'/virtual-machines/'.$vm->uuid;
        $this->actingAs($admin, 'admin')->getJson($url.'?status_only=1')->assertForbidden();
        $admin->update(['permissions' => ['virtual-machines.read']]);
        $this->getJson($url.'?status_only=1')->assertOk();
        $this->get($url)->assertOk()->assertViewHas('configurationHistory', null)
            ->assertDontSee("id:'billing'", false)->assertDontSee('form-delete', false);
    }

    private function readyVm(Customer $customer, array $overrides = []): VirtualMachine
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
            'verify_tls' => false,
            'is_active' => true,
            'maintenance_mode' => false,
            'remote_inventory' => [
                'nodes' => [
                    ['node' => 'pve1', 'status' => 'online'],
                    ['node' => 'pve2', 'status' => 'online'],
                ],
            ],
        ]);

        return VirtualMachine::create(array_merge([
            'customer_id' => $customer->id,
            'proxmox_server_id' => $server->id,
            'vmid' => 101,
            'name' => 'customer-vps-101',
            'hostname' => 'customer-vps-101',
            'node' => 'pve1',
            'storage' => 'local-lvm',
            'network_bridge' => 'vmbr1',
            'ip_address' => '192.168.10.50',
            'login_username' => 'ubuntu',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ], $overrides));
    }
}

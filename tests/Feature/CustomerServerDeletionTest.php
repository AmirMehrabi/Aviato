<?php

namespace Tests\Feature;

use App\Jobs\DeleteVirtualMachineJob;
use App\Models\Customer;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\ProxmoxServer;
use App\Models\UsageAccrual;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\ProxmoxService;
use App\Services\StaleVirtualMachineCleanupService;
use App\Services\VirtualMachineDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\FundsCustomerWallet;
use Tests\TestCase;

class CustomerServerDeletionTest extends TestCase
{
    use RefreshDatabase, FundsCustomerWallet;

    private string $customerBaseUrl = 'https://cp.localhost';

    public function test_customer_delete_queues_vm_deletion_without_waiting_for_proxmox(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $vm = $this->vm($customer);

        $this->actingAs($customer, 'customer');
        $this->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->customerBaseUrl.'/servers')
            ->assertSessionHas('status');

        $this->assertDatabaseHas('virtual_machines', [
            'id' => $vm->id,
            'status' => VirtualMachine::STATUS_DELETING,
            'delete_error' => null,
        ]);
        $this->assertNotNull($vm->fresh()->delete_requested_at);
        Bus::assertDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_customer_cannot_queue_duplicate_delete_for_locked_vm(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING, 'delete_requested_at' => now()]);

        $this->actingAs($customer, 'customer');
        $this->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->customerBaseUrl.'/servers')
            ->assertSessionHas('status');

        Bus::assertNotDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_customer_can_requeue_stale_delete_without_failure_marker(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, [
            'status' => VirtualMachine::STATUS_DELETING,
            'delete_requested_at' => now()->subMinutes(20),
            'delete_started_at' => now()->subMinutes(20),
            'delete_failed_at' => null,
        ]);

        $this->actingAs($customer, 'customer');
        $this->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->customerBaseUrl.'/servers')
            ->assertSessionHas('status');

        Bus::assertDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_customer_can_retry_failed_delete(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, [
            'status' => VirtualMachine::STATUS_DELETING,
            'delete_requested_at' => now()->subMinutes(10),
            'delete_failed_at' => now()->subMinute(),
            'delete_error' => 'Proxmox unavailable',
        ]);

        $this->actingAs($customer, 'customer');
        $this->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => $vm->name,
        ])
            ->assertRedirect($this->customerBaseUrl.'/servers')
            ->assertSessionHas('status');

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETING, $vm->status);
        $this->assertNull($vm->delete_failed_at);
        $this->assertNull($vm->delete_error);
        Bus::assertDispatched(DeleteVirtualMachineJob::class);
    }

    public function test_deleting_status_keeps_customer_polling_active(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING]);

        $this->actingAs($customer, 'customer');
        $this->getJson($this->customerBaseUrl.'/servers/statuses?ids[]='.$vm->uuid)
            ->assertOk()
            ->assertJsonPath('servers.0.status_label', 'در حال حذف')
            ->assertJsonPath('servers.0.action_pending', true)
            ->assertJsonPath('servers.0.is_deleting', true);
    }

    public function test_customer_delete_requires_typed_confirmation(): void
    {
        Bus::fake();

        $customer = Customer::factory()->create();
        $vm = $this->vm($customer);

        $this->actingAs($customer, 'customer');
        $this->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => 'wrong-name',
        ])->assertSessionHasErrors('delete_confirmation');

        Bus::assertNotDispatched(DeleteVirtualMachineJob::class);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
    }

    public function test_failed_delete_status_does_not_keep_customer_polling_locked(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, [
            'status' => VirtualMachine::STATUS_DELETING,
            'delete_failed_at' => now(),
            'delete_error' => 'Proxmox unavailable',
        ]);

        $this->actingAs($customer, 'customer');
        $this->getJson($this->customerBaseUrl.'/servers/statuses?ids[]='.$vm->uuid)
            ->assertOk()
            ->assertJsonPath('servers.0.action_pending', false)
            ->assertJsonPath('servers.0.is_deleting', true)
            ->assertJsonPath('servers.0.delete_failed', true);
    }

    public function test_delete_job_shuts_down_deletes_and_releases_ip(): void
    {
        Bus::fake();
        $customer = Customer::factory()->create(['name' => 'VM Deletion Requester']);
        $admin = User::factory()->create();
        $unauthorized = User::factory()->create(['role' => 'custom', 'permissions' => ['billing.read']]);
        $inactive = User::factory()->create(['is_active' => false]);
        $vm = $this->vm($customer);
        $address = $this->assignedAddress($vm);
        $this->actingAs($customer, 'customer')->delete($this->customerBaseUrl.'/servers/'.$vm->uuid, [
            'delete_confirmation' => $vm->display_name,
        ])->assertRedirect();
        $this->assertSame(0, $admin->notifications()->where('data->event', 'vm_deleted_admin')->count());

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturn(['name' => 'customer-vps-101']);
            $mock->shouldReceive('vmStatus')->once()->andReturn(['status' => 'running']);
            $mock->shouldReceive('shutdownVm')->once()->andReturn(['task_id' => 'UPID:shutdown']);
            $mock->shouldReceive('waitForTask')->once()->with(Mockery::any(), 'pve1', 'UPID:shutdown', 180)->andReturn(['exitstatus' => 'OK']);
            $mock->shouldReceive('waitForVmStopped')->once()->with(Mockery::any(), 'pve1', 101, 60)->andReturn(['status' => 'stopped']);
            $mock->shouldReceive('deleteVm')->once()->andReturn(['task_id' => 'UPID:delete']);
            $mock->shouldReceive('waitForTask')->once()->with(Mockery::any(), 'pve1', 'UPID:delete', 300)->andReturn(['exitstatus' => 'OK']);
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertNull($vm->vmid);
        $this->assertNotNull($vm->deleted_at);
        $this->assertSame(101, data_get($vm->remote_state, 'deleted_vmid'));
        $notice = $admin->notifications()->where('data->event', 'vm_deleted_admin')->sole()->data;
        $this->assertSame('vm_deleted_admin', $notice['event']);
        $this->assertSame('VM Deletion Requester', $notice['actor_name']);
        $this->assertStringContainsString('ماشین از زیرساخت حذف شد.', $notice['body']);
        $this->assertSame(0, $unauthorized->notifications()->where('data->event', 'vm_deleted_admin')->count());
        $this->assertSame(0, $inactive->notifications()->where('data->event', 'vm_deleted_admin')->count());

        app(VirtualMachineDeletionService::class)->finalizeLocalDelete($vm, 'remote_deleted');
        $this->assertSame(1, $admin->notifications()->where('data->event', 'vm_deleted_admin')->count());
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $address->id,
            'virtual_machine_id' => null,
            'status' => IpAddress::STATUS_RELEASED,
        ]);
    }

    public function test_stale_delete_job_cannot_shutdown_a_vm_after_delete_intent_was_cancelled(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, [
            'status' => VirtualMachine::STATUS_RUNNING,
            'delete_requested_at' => now()->subMinute(),
        ]);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldNotReceive('vmConfigOrNull');
            $mock->shouldNotReceive('vmStatus');
            $mock->shouldNotReceive('shutdownVm');
            $mock->shouldNotReceive('deleteVm');
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
    }

    public function test_delete_job_completes_when_remote_vm_is_already_missing(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING]);
        $this->assignedAddress($vm);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturn(null);
            $mock->shouldReceive('vmStatus')->never();
            $mock->shouldReceive('shutdownVm')->never();
            $mock->shouldReceive('deleteVm')->never();
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->fresh()->status);
    }

    public function test_delete_job_completes_when_remote_vm_disappears_before_delete_call(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING]);
        $this->assignedAddress($vm);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturn(['name' => 'customer-vps-101']);
            $mock->shouldReceive('vmStatus')->once()->andReturn(['status' => 'stopped']);
            $mock->shouldReceive('shutdownVm')->never();
            $mock->shouldReceive('deleteVm')->once()->andThrow(new \RuntimeException('Configuration file does not exist'));
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertSame('local_finalize', collect(data_get($vm->remote_state, 'delete_steps'))->last()['step']);
        $this->assertSame('remote_deleted', data_get($vm->remote_state, 'delete_finalized_by'));
    }

    public function test_delete_job_locally_deletes_without_remote_delete_when_vmid_identity_mismatches(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING]);
        $this->assignedAddress($vm);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andReturn(['name' => 'another-customer-vps']);
            $mock->shouldReceive('vmStatus')->never();
            $mock->shouldReceive('shutdownVm')->never();
            $mock->shouldReceive('deleteVm')->never();
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertSame('remote_identity_mismatch', data_get($vm->remote_state, 'delete_finalized_by'));
    }

    public function test_delete_job_records_failure_and_keeps_vm_locked(): void
    {
        Bus::fake();
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer);
        app(VirtualMachineDeletionService::class)->requestDelete($vm, 'api', $customer);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('vmConfigOrNull')->once()->andThrow(new \RuntimeException('Proxmox unavailable'));
        });

        (new DeleteVirtualMachineJob($vm->id))->handle(
            app(ProxmoxService::class),
            app(VirtualMachineDeletionService::class),
        );

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETING, $vm->status);
        $this->assertNotNull($vm->delete_failed_at);
        $this->assertSame('Proxmox unavailable', $vm->delete_error);
        $this->assertSame(0, $admin->notifications()->where('data->event', 'vm_deleted_admin')->count());
    }

    public function test_stale_cleanup_charges_usage_releases_ip_and_marks_vm_deleted(): void
    {
        $admin = User::factory()->create(['name' => 'Stale Cleanup Admin']);
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, [
            'unbilled_amount' => 750,
            'last_billed_at' => now(),
        ]);
        $address = $this->assignedAddress($vm);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('assignedGuestVmids')->once()->andReturn([]);
        });

        $result = app(StaleVirtualMachineCleanupService::class)->cleanup($vm, 'admin-single', $admin);

        $vm->refresh();
        $this->assertSame(VirtualMachine::STATUS_DELETED, $vm->status);
        $this->assertNull($vm->vmid);
        $this->assertNotNull($vm->deleted_at);
        $this->assertSame(101, data_get($vm->remote_state, 'stale_cleanup.deleted_vmid'));
        $this->assertSame($address->address, $result['released_ip']);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $address->id,
            'virtual_machine_id' => null,
            'status' => IpAddress::STATUS_RELEASED,
        ]);
        $this->assertDatabaseHas('usage_accruals', [
            'customer_id' => $customer->id,
            'category' => UsageAccrual::CATEGORY_VM,
            'amount' => 750,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $notice = $admin->notifications()->where('data->event', 'vm_deleted_admin')->sole()->data;
        $this->assertSame('Stale Cleanup Admin', $notice['actor_name']);
        $this->assertStringContainsString('رکورد ماشین فقط از پنل آویاتو حذف شد.', $notice['body']);
    }

    public function test_rolled_back_local_delete_does_not_notify_admins(): void
    {
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['node' => null]);

        DB::beginTransaction();
        try {
            app(VirtualMachineDeletionService::class)->requestDelete($vm, 'api', $customer);
            $this->assertTrue($vm->fresh()->isDeleted());
            $this->assertSame(0, $admin->notifications()->where('data->event', 'vm_deleted_admin')->count());
        } finally {
            DB::rollBack();
        }

        $this->assertFalse($vm->fresh()->isDeleted());
        $this->assertSame(0, $admin->notifications()->where('data->event', 'vm_deleted_admin')->count());
    }

    public function test_stale_cleanup_blocks_when_remote_vmid_still_exists(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer);
        $this->assignedAddress($vm);

        $this->mock(ProxmoxService::class, function ($mock): void {
            $mock->shouldReceive('assignedGuestVmids')->once()->andReturn([101]);
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('VM still exists on Proxmox');

        app(StaleVirtualMachineCleanupService::class)->cleanup($vm, 'test');
    }

    public function test_stale_scan_can_include_deleting_records_for_manual_recovery(): void
    {
        $customer = Customer::factory()->create();
        $vm = $this->vm($customer, ['status' => VirtualMachine::STATUS_DELETING]);

        $withoutDeleting = app(StaleVirtualMachineCleanupService::class)
            ->staleFromRemoteVmids($vm->proxmoxServer, [], false);
        $withDeleting = app(StaleVirtualMachineCleanupService::class)
            ->staleFromRemoteVmids($vm->proxmoxServer, [], true);

        $this->assertFalse($withoutDeleting->contains('id', $vm->id));
        $this->assertTrue($withDeleting->contains('id', $vm->id));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function vm(Customer $customer, array $overrides = []): VirtualMachine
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
            'last_billed_at' => now(),
        ], $overrides));
    }

    private function assignedAddress(VirtualMachine $vm): IpAddress
    {
        $pool = IpPool::create([
            'proxmox_server_id' => $vm->proxmox_server_id,
            'name' => 'THR public',
            'node' => $vm->node,
            'network_bridge' => 'vmbr1',
            'gateway' => '192.168.10.1',
            'prefix_length' => 24,
            'start_ip' => '192.168.10.50',
            'end_ip' => '192.168.10.50',
            'is_active' => true,
        ]);

        $address = IpAddress::create([
            'ip_pool_id' => $pool->id,
            'virtual_machine_id' => $vm->id,
            'address' => '192.168.10.50',
            'status' => IpAddress::STATUS_ASSIGNED,
            'assigned_at' => now(),
        ]);

        $vm->forceFill([
            'ip_address_id' => $address->id,
            'ip_address' => $address->address,
        ])->save();

        return $address;
    }
}

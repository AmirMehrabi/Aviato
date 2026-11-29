<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Customer;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmHistoryEvent;
use App\Services\VmActivityRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminVmHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://admin.localhost/virtual-machines/history';

    public function test_admin_can_find_a_purged_vm_by_its_historical_identity(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create();
        $this->actingAs($admin, 'admin');
        $firstOwner = Customer::factory()->create(['name' => 'First owner']);
        $newOwner = Customer::factory()->create(['name' => 'New owner']);
        $vm = $this->createVm($firstOwner);

        $vm->update(['name' => 'new-name', 'display_name' => 'New label', 'login_password' => 'test-secret-value']);
        $vm->update(['customer_id' => $newOwner->id, 'project_id' => $newOwner->ensureDefaultProject()->id]);
        $vm->update(['status' => VirtualMachine::STATUS_DELETING, 'delete_requested_at' => now()]);
        $vm->update(['status' => VirtualMachine::STATUS_DELETED, 'deleted_at' => now(), 'vmid' => null]);
        $vm->delete();

        $replacement = $this->createVm($newOwner);
        $this->assertNotSame($vm->uuid, $replacement->uuid);
        $this->assertDatabaseMissing('virtual_machines', ['id' => $vm->id]);
        $this->assertDatabaseHas('vm_history_events', [
            'vm_uuid' => $vm->uuid, 'event' => 'deleted', 'vmid' => 1234,
            'customer_id' => $newOwner->id, 'actor_id' => $admin->id, 'actor_type' => 'admin',
        ]);

        $this->get(self::URL.'?name=old-name&event=renamed')->assertOk()->assertSee('new-name')->assertDontSee('test-secret-value');
        $this->get(self::URL.'?name=Old+label&event=renamed')->assertOk()->assertSee('New label');
        $this->get(self::URL.'?customer=First+owner&event=transferred')->assertOk()->assertSee('New owner');
        $this->get(self::URL.'?customer='.$newOwner->id.'&event=transferred')->assertOk()->assertSee('New owner');
        $this->get(self::URL.'?vmid=1234&event=deleted')->assertOk()->assertSee($vm->uuid)->assertDontSee($replacement->uuid);
        $this->get(self::URL.'?vm='.$vm->uuid)->assertOk()->assertSee('درخواست حذف')->assertDontSee($replacement->uuid);
    }

    public function test_history_follows_actual_committed_changes_and_deduplicates_operation_receipts(): void
    {
        $vm = $this->createVm(Customer::factory()->create());
        $stale = $vm->fresh();
        $vm->update(['name' => 'intermediate']);
        $stale->update(['name' => 'current']);
        $rename = VmHistoryEvent::where('event', 'renamed')->latest('id')->firstOrFail();
        $this->assertSame(['before' => 'intermediate', 'after' => 'current'], $rename->changes['name']);

        DB::beginTransaction();
        try {
            $vm->update(['cpu_cores' => 4]);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(1, $vm->fresh()->cpu_cores);
        $this->assertDatabaseMissing('vm_history_events', ['event' => 'changed']);

        $operation = $vm->operations()->create(['action' => 'start', 'actor_type' => 'customer', 'actor_id' => $vm->customer_id]);
        foreach (range(1, 2) as $attempt) {
            app(VmActivityRecorder::class)->record($vm->fresh(), 'power', 'succeeded', 'Started', metadata: ['operation_id' => $operation->id]);
        }
        $this->assertSame(1, VmHistoryEvent::where('event', 'power')->count());
        $this->assertDatabaseHas('vm_history_events', [
            'event' => 'power', 'actor_id' => $vm->customer_id, 'actor_type' => 'customer',
            'source' => 'operation:'.$operation->id.':succeeded',
        ]);
    }

    public function test_migration_backfills_known_values_without_assigning_the_current_owner_to_old_events(): void
    {
        $owner = Customer::factory()->create();
        $vm = $this->createVm($owner);
        $vm->activities()->create([
            'event' => 'rename',
            'outcome' => 'success',
            'title' => 'Renamed',
            'actor_customer_id' => $owner->id,
            'metadata' => ['previous_name' => 'legacy-name', 'display_name' => 'legacy-new-name'],
        ]);
        DB::table('virtual_machines')->where('id', $vm->id)->update([
            'deleted_at' => now(),
            'vmid' => null,
            'remote_state' => json_encode(['deleted_vmid' => 1234], JSON_THROW_ON_ERROR),
        ]);

        $migration = require database_path('migrations/2026_11_29_000001_create_vm_history_events_table.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('vm_history_events', [
            'vm_uuid' => $vm->uuid, 'event' => 'created', 'customer_id' => null, 'name' => null,
        ]);
        $this->assertDatabaseHas('vm_history_events', [
            'vm_uuid' => $vm->uuid, 'event' => 'deleted', 'customer_id' => null, 'vmid' => 1234,
        ]);
        $this->assertDatabaseHas('vm_history_events', [
            'vm_uuid' => $vm->uuid, 'event' => 'renamed', 'actor_id' => $owner->id,
            'previous_display_name' => 'legacy-name', 'display_name' => 'legacy-new-name',
        ]);
    }

    public function test_history_requires_vm_read_access(): void
    {
        $this->actingAs(User::factory()->create(['role' => AdminRole::Accountant]), 'admin')
            ->get(self::URL)->assertForbidden();
    }

    private function createVm(Customer $customer): VirtualMachine
    {
        return VirtualMachine::create([
            'customer_id' => $customer->id,
            'name' => 'old-name',
            'display_name' => 'Old label',
            'vmid' => 1234,
            'cpu_cores' => 1,
            'ram_gb' => 1,
            'disk_gb' => 10,
        ]);
    }
}

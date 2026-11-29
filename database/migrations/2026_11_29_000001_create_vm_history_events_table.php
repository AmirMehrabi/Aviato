<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vm_history_events', function (Blueprint $table): void {
            $table->id();
            // Keep the historical identifiers after the live records are removed.
            $table->uuid('vm_uuid');
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('previous_customer_id')->nullable()->index();
            $table->string('customer_name')->nullable();
            $table->string('previous_customer_name')->nullable();
            $table->unsignedBigInteger('vmid')->nullable()->index();
            $table->unsignedBigInteger('previous_vmid')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('previous_name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('previous_display_name')->nullable();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('proxmox_server_id')->nullable();
            $table->string('provider')->nullable();
            $table->string('node')->nullable();
            $table->string('event', 48);
            $table->string('outcome', 24);
            $table->string('operation', 48)->nullable();
            $table->string('actor_type', 24)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->json('changes')->nullable();
            $table->string('source', 96)->nullable()->unique();
            $table->timestamp('occurred_at');
            $table->index(['occurred_at', 'id']);
            $table->index(['vm_uuid', 'occurred_at', 'id']);
            $table->index(['event', 'occurred_at']);
        });

        DB::table('virtual_machines')->whereNull('uuid')->select('id')->chunkById(200, function ($vms): void {
            foreach ($vms as $vm) {
                DB::table('virtual_machines')->where('id', $vm->id)->whereNull('uuid')->update(['uuid' => (string) Str::uuid()]);
            }
        });

        DB::table('virtual_machines')->select('id', 'uuid', 'created_at', 'deleted_at', 'remote_state')
            ->whereNotNull('uuid')->chunkById(200, function ($vms): void {
                $events = [];
                foreach ($vms as $vm) {
                    if ($vm->created_at) {
                        $events[] = [
                            'vm_uuid' => $vm->uuid, 'event' => 'created', 'outcome' => 'succeeded',
                            'occurred_at' => $vm->created_at, 'vmid' => null, 'source' => 'legacy:created:'.$vm->id,
                        ];
                    }
                    if ($vm->deleted_at) {
                        $vmid = data_get(json_decode($vm->remote_state ?? '{}', true), 'deleted_vmid');
                        $events[] = [
                            'vm_uuid' => $vm->uuid, 'event' => 'deleted', 'outcome' => 'succeeded',
                            'occurred_at' => $vm->deleted_at, 'vmid' => is_numeric($vmid) ? (int) $vmid : null,
                            'source' => 'legacy:deleted:'.$vm->id,
                        ];
                    }
                }

                DB::table('vm_history_events')->insert($events);
            });

        DB::table('vm_transfers as transfer')->join('virtual_machines as vm', 'vm.id', '=', 'transfer.virtual_machine_id')
            ->whereNotNull('transfer.completed_at')->whereNotNull('vm.uuid')
            ->select('transfer.*', 'vm.uuid')->chunkById(200, function ($transfers): void {
                $events = $transfers->map(function ($transfer): array {
                    $before = json_decode($transfer->snapshot_before ?? '{}', true);
                    $after = json_decode($transfer->snapshot_after ?? '{}', true);

                    return [
                        'vm_uuid' => $transfer->uuid, 'event' => 'transferred', 'outcome' => 'succeeded',
                        'occurred_at' => $transfer->completed_at, 'source' => 'legacy:transfer:'.$transfer->id,
                        'actor_type' => 'admin', 'actor_id' => $transfer->initiated_by_user_id,
                        'customer_id' => $transfer->to_customer_id, 'previous_customer_id' => $transfer->from_customer_id,
                        'project_id' => $transfer->to_project_id,
                        'customer_name' => data_get($after, 'customer_name'), 'previous_customer_name' => data_get($before, 'customer_name'),
                        'name' => data_get($after, 'vm_name'), 'previous_name' => data_get($before, 'vm_name'),
                        'changes' => json_encode([
                            'customer_id' => ['before' => $transfer->from_customer_id, 'after' => $transfer->to_customer_id],
                            'project_id' => ['before' => $transfer->from_project_id, 'after' => $transfer->to_project_id],
                        ], JSON_THROW_ON_ERROR),
                    ];
                });

                DB::table('vm_history_events')->insert($events->all());
            }, 'transfer.id', 'id');

        DB::table('vm_activities as activity')->join('virtual_machines as vm', 'vm.id', '=', 'activity.virtual_machine_id')
            ->whereNotNull('vm.uuid')->whereNotNull('activity.created_at')
            ->whereIn('activity.event', ['power', 'upgrade', 'rebuild', 'rename'])
            ->select('activity.*', 'vm.uuid')->chunkById(200, function ($activities): void {
                DB::table('vm_history_events')->insert($activities->map(function ($activity): array {
                    $rename = $activity->event === 'rename';
                    $metadata = $rename ? json_decode($activity->metadata ?? '{}', true) : [];
                    $previousName = data_get($metadata, 'previous_name');
                    $name = data_get($metadata, 'display_name');

                    return [
                        'vm_uuid' => $activity->uuid, 'event' => $rename ? 'renamed' : $activity->event,
                        'outcome' => $activity->outcome === 'success' ? 'succeeded' : $activity->outcome,
                        'occurred_at' => $activity->created_at, 'source' => 'activity:'.$activity->id,
                        'actor_id' => $activity->actor_customer_id,
                        'actor_type' => $activity->actor_customer_id ? 'customer' : null,
                        'display_name' => $name, 'previous_display_name' => $previousName,
                        'changes' => $rename ? json_encode([
                            'display_name' => ['before' => $previousName, 'after' => $name],
                        ], JSON_THROW_ON_ERROR) : null,
                    ];
                })->all());
            }, 'activity.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('vm_history_events');
    }
};

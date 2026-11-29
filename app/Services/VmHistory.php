<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmActivity;
use App\Models\VmHistoryEvent;
use App\Models\VmUpgradeOrder;

class VmHistory
{
    public const TRACKED_FIELDS = [
        'customer_id', 'project_id', 'name', 'display_name', 'hostname',
        'provider', 'proxmox_server_id', 'infrastructure_location_id', 'vmid', 'remote_id', 'node', 'storage',
        'cloud_image_id', 'os_template', 'cpu_cores', 'ram_gb', 'disk_gb', 'vm_bundle_id',
        'ip_address', 'ip_count', 'network_bridge', 'vlan_tag', 'provisioning_status',
        'delete_requested_at', 'delete_failed_at', 'deleted_at',
    ];

    public function changed(VirtualMachine $vm, array $before, array $after): void
    {
        $changes = [];
        foreach (self::TRACKED_FIELDS as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old !== $new) {
                $changes[$field] = ['before' => $old, 'after' => $new];
            }
        }

        if (! $before) {
            $this->record($vm, 'created', 'succeeded', $after, changes: $changes);

            return;
        }

        $event = match (true) {
            isset($changes['deleted_at']) && $vm->isDeleted() => 'deleted',
            isset($changes['delete_failed_at']) && $vm->delete_failed_at !== null => 'deleted',
            isset($changes['delete_requested_at']) && $vm->isDeleting() => 'delete_requested',
            isset($changes['provisioning_status']) => 'provisioning',
            isset($changes['customer_id']), isset($changes['project_id']) => 'transferred',
            isset($changes['name']), isset($changes['display_name']), isset($changes['hostname']) => 'renamed',
            isset($changes['node']), isset($changes['proxmox_server_id']), isset($changes['infrastructure_location_id']) => 'moved',
            default => 'changed',
        };

        if ($changes) {
            $outcome = match ($event) {
                'deleted' => $vm->isDeleted() ? 'succeeded' : 'failed',
                'delete_requested' => 'requested',
                'provisioning' => match ($vm->provisioning_status) {
                    VirtualMachine::PROVISION_FAILED => 'failed',
                    VirtualMachine::PROVISION_READY => 'succeeded',
                    default => 'pending',
                },
                default => 'succeeded',
            };

            $this->record($vm, $event, $outcome, $after, $before, $changes);
        }
    }

    public function purged(VirtualMachine $vm): void
    {
        $this->record($vm, 'purged', 'succeeded', $vm->getAttributes());
    }

    public function activity(VirtualMachine $vm, VmActivity $activity, ?Customer $actor): void
    {
        if (in_array($activity->event, ['power', 'upgrade', 'rebuild'], true)) {
            $metadata = $activity->metadata ?? [];
            $source = match (true) {
                isset($metadata['operation_id']) => 'operation:'.$metadata['operation_id'].':'.$activity->outcome,
                isset($metadata['order_id']) => 'upgrade:'.$metadata['order_id'].':'.$activity->outcome,
                default => 'activity:'.$activity->id,
            };
            $order = isset($metadata['order_id']) ? $vm->upgradeOrders()->find($metadata['order_id']) : null;
            $operation = match (true) {
                isset($metadata['operation_id']) => $vm->operations()->find($metadata['operation_id']),
                $order !== null => $vm->operations()->where('action', 'upgrade')->where('details->upgrade_order_id', $order->id)->first(),
                default => null,
            };
            $disk = $order?->type === VmUpgradeOrder::TYPE_EXTRA_DISK && $activity->outcome === 'succeeded'
                ? $order->disk
                : null;
            $this->record(
                $vm,
                $activity->event,
                $activity->outcome,
                $vm->getAttributes(),
                changes: $disk ? [
                    'disk_device' => ['before' => null, 'after' => $disk->disk_device],
                    'size_gb' => ['before' => null, 'after' => $disk->size_gb],
                ] : [],
                source: $source,
                operation: $order?->type ?? $operation?->action,
                actor: $actor,
                actorType: $operation?->actor_type,
                actorId: $operation?->actor_id,
            );
        }
    }

    private function record(
        VirtualMachine $vm,
        string $event,
        string $outcome,
        array $after,
        array $before = [],
        array $changes = [],
        ?string $source = null,
        ?string $operation = null,
        User|Customer|null $actor = null,
        ?string $actorType = null,
        ?int $actorId = null,
    ): void {
        $actor ??= match ($actorType) {
            'admin' => $actorId === null ? null : User::find($actorId),
            'customer' => $actorId === null ? null : Customer::find($actorId),
            null => auth()->user(),
            default => null,
        };
        $customerId = $after['customer_id'] ?? $before['customer_id'] ?? null;
        $previousCustomerId = $changes['customer_id']['before'] ?? null;
        $customers = Customer::on($vm->getConnectionName())->whereKey(array_filter([$customerId, $previousCustomerId]))
            ->pluck('name', 'id');

        $attributes = [
            'vm_uuid' => $vm->uuid,
            'customer_id' => $customerId,
            'previous_customer_id' => $previousCustomerId,
            'customer_name' => $customers[$customerId] ?? null,
            'previous_customer_name' => $customers[$previousCustomerId] ?? null,
            'vmid' => $after['vmid'] ?? $before['vmid'] ?? null,
            'previous_vmid' => $changes['vmid']['before'] ?? null,
            'name' => $after['name'] ?? null,
            'previous_name' => $changes['name']['before'] ?? null,
            'display_name' => $after['display_name'] ?? null,
            'previous_display_name' => $changes['display_name']['before'] ?? null,
            'project_id' => $after['project_id'] ?? null,
            'proxmox_server_id' => $after['proxmox_server_id'] ?? null,
            'provider' => $after['provider'] ?? null,
            'node' => $after['node'] ?? null,
            'event' => $event,
            'outcome' => $outcome,
            'operation' => $operation,
            'actor_type' => $actorType ?? match (true) {
                $actor instanceof User => 'admin',
                $actor instanceof Customer => 'customer',
                default => 'system',
            },
            'actor_id' => $actorId ?? $actor?->getAuthIdentifier(),
            'actor_name' => $actor?->name,
            'changes' => $changes ?: null,
            'occurred_at' => now(),
        ];

        $history = VmHistoryEvent::on($vm->getConnectionName());
        if ($source !== null) {
            $history->firstOrCreate(['source' => $source], $attributes);
        } else {
            $history->create($attributes);
        }
    }
}

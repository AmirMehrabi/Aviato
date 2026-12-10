<?php

namespace App\Services;

use App\Models\ColocationService;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\MeteringInventoryAssignment;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ColocationIpService
{
    public function __construct(private readonly MeteringInventoryService $inventory) {}

    public function attach(ColocationService $service, array $ids, int $adminId): void
    {
        DB::transaction(function () use ($service, $ids, $adminId): void {
            $service = ColocationService::lockForUpdate()->findOrFail($service->id);
            abort_unless(config('colocation.jalali_enrollment_enabled') || $service->jalali_monthly_rent !== null, 409);
            abort_if($service->status === 'cancelled' || $service->ends_at?->isPast(), 409);
            $pools = IpPool::whereIn('id', IpAddress::whereIn('id', $ids)->select('ip_pool_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $addresses = IpAddress::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($addresses->count() !== count($ids)) {
                throw ValidationException::withMessages(['ip_address_ids' => 'یک یا چند آدرس IP یافت نشد.']);
            }

            foreach ($addresses as $address) {
                if ($address->status === IpAddress::STATUS_COLOCATION && $service->meteringAssignments()
                    ->where('ip_address_id', $address->id)->where('active', true)->whereNull('valid_until')->exists()) {
                    continue;
                }
                if (! $pools->get($address->ip_pool_id)?->is_active || $address->virtual_machine_id
                    || ! in_array($address->status, [IpAddress::STATUS_AVAILABLE, IpAddress::STATUS_RELEASED], true)) {
                    throw ValidationException::withMessages(['ip_address_ids' => 'آدرس در دسترس نیست: '.$address->address]);
                }

                $now = now();
                $address->update([
                    'status' => IpAddress::STATUS_COLOCATION, 'reserved_at' => $now,
                    'assigned_at' => $now, 'released_at' => null, 'reservation_reason' => null,
                ]);
                $assignment = $service->meteringAssignments()->create([
                    'assignment_id' => (string) Str::ulid(), 'ip_address_id' => $address->id,
                    'ip_address' => $address->address, 'display_name' => $service->name,
                    'valid_from' => $now, 'valid_until' => $service->ends_at,
                ]);
                $assignment->active = true;
                $this->inventory->publish($assignment, 'upsert');
                app(ColocationBillingService::class)->event($service, 'ip_attached', 'آدرس IP متصل شد: '.$address->address, $adminId, ['assignment_id' => $assignment->assignment_id]);
            }
        }, 3);
    }

    public function detach(ColocationService $service, string $assignmentId, int $adminId): void
    {
        DB::transaction(function () use ($service, $assignmentId, $adminId): void {
            $service = ColocationService::lockForUpdate()->findOrFail($service->id);
            $assignment = $service->meteringAssignments()->where('assignment_id', $assignmentId)->firstOrFail();
            if (! $assignment->active) {
                return;
            }

            // Close at a bucket boundary so already collected amounts never need
            // to be apportioned using estimated bytes.
            $nextHour = now('UTC')->startOfHour()->addHour();
            $midnight = now('Asia/Tehran')->addDay()->startOfDay();
            $end = $nextHour->min($midnight)->setTimezone(config('app.timezone'));
            if ($this->scheduleClose($assignment, $end)) {
                app(ColocationBillingService::class)->event($service, 'ip_detached', 'آزادسازی آدرس IP زمان‌بندی شد: '.$assignment->ip_address, $adminId, ['assignment_id' => $assignmentId, 'valid_until' => $end->toIso8601String()]);
            }
        }, 3);
    }

    public function closeAtServiceEnd(ColocationService $service, CarbonInterface $end): void
    {
        if (! Schema::hasColumn('metering_inventory_assignments', 'colocation_service_id')) {
            return;
        }
        $service->meteringAssignments()->where('active', true)->each(
            fn (MeteringInventoryAssignment $assignment) => $this->scheduleClose($assignment, $end)
        );
    }

    private function scheduleClose(MeteringInventoryAssignment $assignment, CarbonInterface $end): bool
    {
        $end = $end->max($assignment->valid_from)->setTimezone(config('app.timezone'));
        if ($assignment->valid_until && $assignment->valid_until->lte($end)) {
            return false;
        }
        $assignment->update(['valid_until' => $end]);
        $this->inventory->publish($assignment, 'upsert');

        return true;
    }

    public function releaseExpired(): void
    {
        if (! Schema::hasColumn('metering_inventory_assignments', 'colocation_service_id')) {
            return;
        }
        MeteringInventoryAssignment::whereNotNull('colocation_service_id')->where('active', true)
            ->where('valid_until', '<=', now())->eachById(function (MeteringInventoryAssignment $row): void {
                DB::transaction(function () use ($row): void {
                    ColocationService::lockForUpdate()->findOrFail($row->colocation_service_id);
                    $assignment = MeteringInventoryAssignment::findOrFail($row->id);
                    if (! $assignment->active || ! $assignment->valid_until || $assignment->valid_until->isFuture()) {
                        return;
                    }

                    $address = IpAddress::lockForUpdate()->find($assignment->ip_address_id);
                    $assignment->update(['active' => false]);
                    if ($address?->status === IpAddress::STATUS_COLOCATION) {
                        $address->update([
                            'status' => IpAddress::STATUS_RELEASED, 'reserved_at' => null,
                            'assigned_at' => null, 'released_at' => now(),
                        ]);
                    }
                    $this->inventory->publish($assignment, 'deactivate');
                }, 3);
            });
    }
}

<?php

namespace App\Services;

use App\Exceptions\VmPriceUnavailableException;
use App\Models\AppSetting;
use App\Models\ResourceRate;
use App\Models\VirtualMachine;
use App\Models\VmBackup;
use App\Models\VmBundleLocationMapping;
use App\Models\VmDisk;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

class BillingService
{
    public function estimateMonthly(VirtualMachine $vm): int
    {
        if ($vm->isLifecycleLocked() || $vm->status === VirtualMachine::STATUS_SUSPENDED) {
            return 0;
        }

        return (int) round($this->hourlyWhenRunning($vm) * ResourceRate::hoursPerMonth());
    }

    public function estimateStoppedMonthly(VirtualMachine $vm): int
    {
        if ($vm->isLifecycleLocked() || $vm->status === VirtualMachine::STATUS_SUSPENDED) {
            return 0;
        }

        return (int) round($this->persistentHourly($vm) * ResourceRate::hoursPerMonth());
    }

    public function currentAccrued(VirtualMachine $vm): int
    {
        if ($vm->isLifecycleLocked() || $vm->status === VirtualMachine::STATUS_SUSPENDED) {
            return 0;
        }

        $from = $vm->last_billed_at ?? $vm->created_at ?? now();
        $hours = max(0, $from->diffInSeconds($vm->usageBillingUntil(now())) / 3600);
        $hourly = $vm->isRunning() ? $this->hourlyWhenRunning($vm) : $this->persistentHourly($vm);

        return (int) ($vm->unbilled_amount ?? 0) + (int) round($hours * $hourly);
    }

    public function hourlyWhenRunning(VirtualMachine $vm): float
    {
        return $this->applyTaxIfApplicable($this->runningHourlyBeforeTax($vm), $vm);
    }

    /** @return array{subtotal: int, tax: int, total: int} */
    public function runningMonthlyEstimate(VirtualMachine $vm): array
    {
        if ($vm->isLifecycleLocked() || $vm->status === VirtualMachine::STATUS_SUSPENDED) {
            return ['subtotal' => 0, 'tax' => 0, 'total' => 0];
        }

        $hourly = $this->runningHourlyBeforeTax($vm);
        $subtotal = (int) round($hourly * ResourceRate::hoursPerMonth());
        $total = (int) round($this->applyTaxIfApplicable($hourly, $vm) * ResourceRate::hoursPerMonth());

        return ['subtotal' => $subtotal, 'tax' => $total - $subtotal, 'total' => $total];
    }

    private function runningHourlyBeforeTax(VirtualMachine $vm): float
    {
        if ($vm->pricing_mode === 'custom') {
            return $vm->custom_monthly_price / ResourceRate::hoursPerMonth();
        }

        if ($vm->isHetzner()) {
            return $this->hetznerHourly($vm);
        }

        if ($vm->bundle && $vm->pricing_mode !== 'resources') {
            return (float) $vm->bundle->hourly_price;
        }

        $rates = $this->rates();

        return ($vm->cpu_cores * $this->rate($rates, ResourceRate::CPU))
            + ($vm->ram_gb * $this->rate($rates, ResourceRate::RAM))
            + ($vm->disk_gb * $this->rate($rates, ResourceRate::DISK))
            + ($vm->ip_count * $this->rate($rates, ResourceRate::IP));
    }

    public function monthlyBeforeTax(VirtualMachine $vm): int
    {
        $multiplier = 1 + app(BillingTax::class)->vmRate($vm) / 100;

        return (int) round($this->hourlyWhenRunning($vm) * ResourceRate::hoursPerMonth() / $multiplier);
    }

    public function hourlyDecimal(VirtualMachine $vm, bool $running, ?float $taxRate = null): string
    {
        if ($vm->pricing_mode === 'custom') {
            $monthly = $running ? $vm->custom_monthly_price : $vm->custom_stopped_monthly_price;
            $value = BigDecimal::of((string) $monthly)->dividedBy(ResourceRate::hoursPerMonth(), 12, RoundingMode::HalfUp);
            $value = $value->multipliedBy((string) (1 + ($taxRate ?? app(BillingTax::class)->vmRate($vm)) / 100));

            return (string) $value;
        }

        return sprintf('%.12F', $running ? $this->applyTaxIfApplicable($this->runningHourlyBeforeTax($vm), $vm, $taxRate) : $this->persistentHourly($vm, $taxRate));
    }

    public function persistentHourly(VirtualMachine $vm, ?float $taxRate = null): float
    {
        if ($vm->pricing_mode === 'custom') {
            return $this->applyTaxIfApplicable($vm->custom_stopped_monthly_price / ResourceRate::hoursPerMonth(), $vm, $taxRate);
        }

        if ($vm->pricing_mode === 'resources' && $vm->isProxmox()) {
            $rates = $this->rates();

            return $this->applyTaxIfApplicable(
                $vm->disk_gb * $this->rate($rates, ResourceRate::DISK) + $vm->ip_count * $this->rate($rates, ResourceRate::IP), $vm,
                $taxRate,
            );
        }

        $override = $vm->vm_bundle_id && $vm->infrastructure_location_id
            ? VmBundleLocationMapping::query()->where('vm_bundle_id', $vm->vm_bundle_id)
                ->where('infrastructure_location_id', $vm->infrastructure_location_id)
                ->where('is_active', true)->value('stopped_monthly_price')
            : null;
        $monthly = $override ?? $vm->bundle?->stopped_monthly_price;
        if ($monthly !== null) {
            return $this->applyTaxIfApplicable((float) $monthly / ResourceRate::hoursPerMonth(), $vm, $taxRate);
        }

        if ($vm->pricing_mode === 'custom') {
            return $this->applyTaxIfApplicable($vm->custom_monthly_price / ResourceRate::hoursPerMonth(), $vm, $taxRate);
        }

        if ($vm->isHetzner()) {
            return $this->applyTaxIfApplicable($this->hetznerHourly($vm), $vm, $taxRate);
        }

        $rates = $this->rates();
        $base = ($vm->disk_gb * $this->rate($rates, ResourceRate::DISK))
            + ($vm->ip_count * $this->rate($rates, ResourceRate::IP));
        if ($vm->bundle) {
            $base = min($base, (float) $vm->bundle->hourly_price);
        }

        return $this->applyTaxIfApplicable($base, $vm, $taxRate);
    }

    public function backupHourly(VmBackup $backup, ?float $taxRate = null): float
    {
        $rates = $this->rates();
        $base = $backup->sizeGb() * $this->rate($rates, ResourceRate::BACKUP);

        return $this->applyTaxIfApplicable($base, $backup->virtualMachine, $taxRate);
    }

    public function diskHourly(int $sizeGb): float
    {
        return $sizeGb * $this->rate($this->rates(), ResourceRate::DISK);
    }

    public function extraDiskHourly(VmDisk $disk, ?float $taxRate = null): float
    {
        $base = $this->diskHourly($disk->size_gb);

        return $this->applyTaxIfApplicable($base, $disk->virtualMachine, $taxRate);
    }

    public function customerSummary(int $customerId): array
    {
        return app(PortalCache::class)->remember('customer', 'customer-summary:'.$customerId, config('performance.customer_ttl'), fn (): array => $this->buildCustomerSummary($customerId));
    }

    private function buildCustomerSummary(int $customerId): array
    {
        $vms = VirtualMachine::query()
            ->notDeleted()
            ->with(['bundle', 'disks.virtualMachine'])
            ->where('customer_id', $customerId)
            ->get();

        return [
            'running' => $vms->where('status', VirtualMachine::STATUS_RUNNING)->count(),
            'stopped' => $vms->where('status', VirtualMachine::STATUS_STOPPED)->count(),
            'monthly_spend' => $vms
                ->reject(fn (VirtualMachine $vm): bool => $vm->isLifecycleLocked())
                ->sum(fn (VirtualMachine $vm): int => ($vm->isRunning() ? $this->estimateMonthly($vm) : $this->estimateStoppedMonthly($vm))
                    + $vm->disks->where('status', VmDisk::STATUS_READY)->sum(fn (VmDisk $disk): int => (int) round($this->extraDiskHourly($disk) * ResourceRate::hoursPerMonth()))),
            'unbilled_accrued' => $vms
                ->reject(fn (VirtualMachine $vm): bool => $vm->isLifecycleLocked())
                ->sum(fn (VirtualMachine $vm): int => $this->currentAccrued($vm)),
        ];
    }

    public function projectSummary(int $projectId): array
    {
        return app(PortalCache::class)->remember('customer', 'project-summary:'.$projectId, config('performance.customer_ttl'), fn (): array => $this->buildProjectSummary($projectId));
    }

    private function buildProjectSummary(int $projectId): array
    {
        $vms = VirtualMachine::query()
            ->notDeleted()
            ->with(['bundle', 'disks.virtualMachine'])
            ->where('project_id', $projectId)
            ->get();

        return [
            'running' => $vms->where('status', VirtualMachine::STATUS_RUNNING)->count(),
            'stopped' => $vms->where('status', VirtualMachine::STATUS_STOPPED)->count(),
            'monthly_spend' => $vms
                ->reject(fn (VirtualMachine $vm): bool => $vm->isLifecycleLocked())
                ->sum(fn (VirtualMachine $vm): int => ($vm->isRunning() ? $this->estimateMonthly($vm) : $this->estimateStoppedMonthly($vm))
                    + $vm->disks->where('status', VmDisk::STATUS_READY)->sum(fn (VmDisk $disk): int => (int) round($this->extraDiskHourly($disk) * ResourceRate::hoursPerMonth()))),
            'unbilled_accrued' => $vms
                ->reject(fn (VirtualMachine $vm): bool => $vm->isLifecycleLocked())
                ->sum(fn (VirtualMachine $vm): int => $this->currentAccrued($vm)),
        ];
    }

    private function applyTaxIfApplicable(float $hourlyRate, ?VirtualMachine $vm, ?float $taxRate = null): float
    {
        return $hourlyRate * (1 + ($taxRate ?? app(BillingTax::class)->vmRate($vm)) / 100);
    }

    private function rates(): Collection
    {
        return ResourceRate::query()->where('is_active', true)->get()->keyBy('resource');
    }

    /** @param Collection<string, ResourceRate> $rates */
    private function rate(Collection $rates, string $resource): float
    {
        return (float) ($rates->get($resource)?->hourly_price ?? 0);
    }

    public function hetznerMonthlyPrice(VirtualMachine $vm): int
    {
        $mapping = $this->hetznerMapping($vm);
        $serverType = $mapping?->hetznerServerType;
        $usd = $serverType?->monthlyUsdForLocation($vm->infrastructureLocation?->remote_name)
            ?? (float) ($mapping?->monthly_price_usd ?? 0);

        if ($usd <= 0) {
            $snapshot = (int) data_get($vm->provider_metadata, 'hetzner_price.monthly_price_irr', 0);

            if ($snapshot > 0) {
                return $snapshot;
            }

            throw new VmPriceUnavailableException('Hetzner price mapping is missing for this VM.');
        }

        $converted = AppSetting::convertHetznerUsdToIrr($usd);

        if ($converted <= 0) {
            throw new VmPriceUnavailableException('USD to IRR rate is not configured for Hetzner billing.');
        }

        return $converted;
    }

    public function hetznerPriceSnapshot(VirtualMachine $vm): array
    {
        $mapping = $this->hetznerMapping($vm);
        $serverType = $mapping?->hetznerServerType;
        $usd = $serverType?->monthlyUsdForLocation($vm->infrastructureLocation?->remote_name)
            ?? (float) ($mapping?->monthly_price_usd ?? 0);

        return [
            'monthly_price_usd' => $usd,
            'monthly_price_irr' => $usd > 0 ? AppSetting::convertHetznerUsdToIrr($usd) : 0,
            'usd_to_irr_rate' => AppSetting::hetznerUsdToIrrRate(),
            'markup_percentage' => AppSetting::hetznerPriceMarkupPercentage(),
            'server_type' => $serverType?->name,
            'location' => $vm->infrastructureLocation?->remote_name,
        ];
    }

    private function hetznerHourly(VirtualMachine $vm): float
    {
        return $this->hetznerMonthlyPrice($vm) / ResourceRate::hoursPerMonth();
    }

    private function hetznerMapping(VirtualMachine $vm): ?VmBundleLocationMapping
    {
        if (! $vm->vm_bundle_id || ! $vm->infrastructure_location_id) {
            return null;
        }

        return VmBundleLocationMapping::query()
            ->with(['hetznerServerType', 'location'])
            ->where('vm_bundle_id', $vm->vm_bundle_id)
            ->where('infrastructure_location_id', $vm->infrastructure_location_id)
            ->where('is_active', true)
            ->first();
    }
}

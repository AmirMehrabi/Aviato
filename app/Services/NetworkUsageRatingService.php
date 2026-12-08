<?php

namespace App\Services;

use App\Models\NetworkUsageBucket;
use App\Models\NetworkUsageRating;
use App\Models\UsageAccrual;
use App\Models\VirtualMachine;
use App\Models\VmNetworkBillingPeriod;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NetworkUsageRatingService
{
    public function __construct(private readonly NetworkBillingPolicyService $policies, private readonly WalletService $wallets) {}

    public function rate(NetworkUsageBucket $bucket): bool
    {
        return DB::transaction(function () use ($bucket): bool {
            $bucket = NetworkUsageBucket::query()->whereKey($bucket->id)->lockForUpdate()->firstOrFail();
            if (! in_array($bucket->status, ['final', 'void'], true) || $bucket->completeness !== 'complete' || ! $bucket->virtual_machine_id) {
                return false;
            }

            $previousRating = NetworkUsageRating::query()->where('network_usage_bucket_id', $bucket->id)
                ->latest('revision')->first();
            if ($previousRating?->revision === $bucket->revision) {
                return false;
            }

            $vm = VirtualMachine::query()->with(['bundle', 'customer', 'project.owner'])->lockForUpdate()->findOrFail($bucket->virtual_machine_id);
            $policy = $this->policies->effective($vm);
            if (! $policy['enabled'] && ! $previousRating) {
                $bucket->forceFill(['processing_status' => 'ignored', 'processing_error' => 'Network accounting is disabled.', 'rated_at' => now()])->save();

                return false;
            }

            $periodId = $previousRating?->vm_network_billing_period_id
                ?? $this->policies->periodFor($vm, $bucket->interval_start)->id;
            $period = VmNetworkBillingPeriod::query()->whereKey($periodId)->lockForUpdate()->firstOrFail();
            if ($bucket->virtual_machine_id !== $period->virtual_machine_id
                || $bucket->interval_start->lt($period->period_start)
                || $bucket->interval_end->gt($period->period_end)) {
                $bucket->forceFill(['processing_status' => 'quarantined', 'processing_error' => 'Bucket crosses a billing month boundary.'])->save();

                return false;
            }

            $adjustments = app(NetworkBillingPolicyAdjustmentService::class);
            if ($adjustments->needsRefresh($period, $policy)) {
                $period = $adjustments->synchronize($period);
            }

            $totals = NetworkUsageBucket::query()
                ->where('virtual_machine_id', $vm->id)
                ->where('status', 'final')
                ->where('completeness', 'complete')
                ->where('interval_start', '>=', $period->period_start)
                ->where('interval_end', '<=', $period->period_end)
                ->selectRaw('COALESCE(SUM(ingress_bytes), 0) as ingress, COALESCE(SUM(egress_bytes), 0) as egress')
                ->first();
            $ingress = (int) $totals->ingress;
            $egress = (int) $totals->egress;
            $ratedBytes = $this->policies->ratedBytes($period->direction, $ingress, $egress);
            $amount = $this->policies->amount($ratedBytes, $period->included_bytes, $period->price_per_unit, $period->price_unit_bytes);
            $delta = $amount - (int) $period->accrued_amount;

            $previousRating = NetworkUsageRating::query()
                ->where('network_usage_bucket_id', $bucket->id)
                ->where('vm_network_billing_period_id', $period->id)
                ->oldest('id')->first();
            $taxRate = $previousRating
                ? (float) ($previousRating->policy_snapshot['tax_rate'] ?? 0)
                : app(BillingTax::class)->rate($period->customer, at: $bucket->interval_start);

            $rating = NetworkUsageRating::query()->create([
                'network_usage_bucket_id' => $bucket->id,
                'vm_network_billing_period_id' => $period->id,
                'revision' => $bucket->revision,
                'ingress_bytes' => $bucket->status === 'void' ? 0 : $bucket->ingress_bytes,
                'egress_bytes' => $bucket->status === 'void' ? 0 : $bucket->egress_bytes,
                'rated_bytes' => $bucket->status === 'void' ? 0 : $this->policies->ratedBytes($period->direction, $bucket->ingress_bytes, $bucket->egress_bytes),
                'amount_delta' => $delta,
                'period_amount_after' => $amount,
                'policy_snapshot' => $period->policy_snapshot + ['tax_rate' => $taxRate],
            ]);

            $this->applyFinancialDelta($vm, $period, $bucket, $rating, $delta);
            $period->forceFill([
                'ingress_bytes' => $ingress, 'egress_bytes' => $egress, 'rated_bytes' => $ratedBytes,
                'billable_bytes' => max(0, $ratedBytes - $period->included_bytes), 'accrued_amount' => $amount,
            ])->save();
            $bucket->forceFill(['processing_status' => 'rated', 'processing_error' => null, 'rated_at' => now()])->save();

            return true;
        });
    }

    private function applyFinancialDelta(VirtualMachine $vm, VmNetworkBillingPeriod $period, NetworkUsageBucket $bucket, NetworkUsageRating $rating, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        $customer = $vm->project?->owner ?? $vm->customer;
        if (! $customer) {
            throw new RuntimeException('VM has no billing customer.');
        }
        $taxPolicy = app(BillingTax::class);
        $rate = $rating->policy_snapshot['tax_rate'];
        $tax = $taxPolicy->total($delta, $rate) - $delta;
        $delta += $tax;
        $snapshot = $period->policy_snapshot + ['tax_rate' => $rate, 'tax_exempt' => $rate <= 0];
        $scopeKey = $vm->project_id ? 'project:'.$vm->project_id : 'customer:'.$customer->id;
        $localDate = $bucket->interval_start->copy()->setTimezone($period->timezone)->toDateString();
        $identity = [
            'customer_id' => $customer->id, 'scope_key' => $scopeKey,
            'category' => UsageAccrual::CATEGORY_NETWORK, 'resource_type' => 'network_usage_bucket',
            'resource_id' => $bucket->id,
        ];
        $accrual = UsageAccrual::query()->where($identity)->whereDate('service_date', $localDate)->first();
        $accrual ??= UsageAccrual::query()->create($identity + ['service_date' => $localDate] + [
            'project_id' => $vm->project_id, 'virtual_machine_id' => $vm->id, 'resource_name' => $vm->name,
            'period_start' => $bucket->interval_start, 'period_end' => $bucket->interval_end,
            'amount' => 0, 'segments' => [], 'snapshot' => $snapshot,
        ]);
        $accrual = UsageAccrual::query()->whereKey($accrual->id)->lockForUpdate()->firstOrFail();

        if (! $accrual->settled_at && (int) $accrual->amount + $delta >= 0) {
            $segments = $accrual->segments ?? [];
            $segments[] = ['bucket_id' => $bucket->bucket_id, 'revision' => $bucket->revision, 'amount' => $delta, 'tax_amount' => $tax, 'snapshot' => $snapshot, 'rated_at' => now()->toIso8601String()];
            $accrual->forceFill(['amount' => (int) $accrual->amount + $delta, 'segments' => $segments, 'snapshot' => $snapshot])->save();
            $rating->forceFill(['usage_accrual_id' => $accrual->id])->save();

            return;
        }

        // Historical settlements are immutable. Corrections become separately auditable wallet adjustments.
        $transaction = $delta > 0
            ? $this->wallets->charge($customer, $delta, 'اصلاح کارکرد شبکه', reference: $rating, metadata: ['category' => 'network_usage', 'correction' => true, 'tax_rate' => $rate, 'tax_amount' => $tax, 'bucket_id' => $bucket->bucket_id, 'revision' => $bucket->revision])
            : $this->wallets->refund($customer, abs($delta), 'بازپرداخت اصلاح کارکرد شبکه', reference: $rating, metadata: ['category' => 'network_usage', 'correction' => true, 'tax_rate' => $rate, 'tax_amount' => $tax, 'bucket_id' => $bucket->bucket_id, 'revision' => $bucket->revision]);
        $rating->forceFill(['wallet_transaction_id' => $transaction->id])->save();
    }
}

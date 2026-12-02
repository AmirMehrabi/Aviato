<?php

namespace App\Http\Resources\Api;

use App\Models\VmNetworkBillingPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NetworkBillingPeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var VmNetworkBillingPeriod $period */
        $period = $this->resource;

        return [
            'starts_at' => $period->period_start->toIso8601String(),
            'ends_at' => $period->period_end->toIso8601String(),
            'timezone' => $period->timezone,
            'calendar' => $period->billingCalendar(),
            'direction' => $period->direction,
            'ingress_bytes' => (int) $period->ingress_bytes,
            'egress_bytes' => (int) $period->egress_bytes,
            'rated_bytes' => (int) $period->rated_bytes,
            'included_bytes' => $period->included_bytes,
            'remaining_bytes' => max(0, $period->included_bytes - (int) $period->rated_bytes),
            'billable_bytes' => (int) $period->billable_bytes,
            'accrued_amount' => (int) $period->accrued_amount,
            'price_per_unit' => $period->price_per_unit,
            'price_unit_bytes' => $period->price_unit_bytes,
            'currency' => $period->currency,
        ];
    }
}

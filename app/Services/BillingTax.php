<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\VirtualMachine;
use App\Services\Corporate\BillingIdentityService;
use Carbon\CarbonInterface;

class BillingTax
{
    public function __construct(private readonly BillingIdentityService $identities) {}

    public function mandatory(?Customer $customer, ?CarbonInterface $at = null): bool
    {
        return $customer && $this->identities->at($customer, $at ?? now())['type'] === 'corporate';
    }

    public function rate(?Customer $customer, float $optionalRate = 0, ?CarbonInterface $at = null): float
    {
        return $this->mandatory($customer, $at) ? AppSetting::taxRatePercentage() : $optionalRate;
    }

    public function vmRate(?VirtualMachine $vm, ?CarbonInterface $at = null): float
    {
        if (! $vm) {
            return 0;
        }

        return $this->rate($vm->project?->owner ?? $vm->customer,
            ! $vm->tax_exempt && AppSetting::taxEnabled() ? AppSetting::taxRatePercentage() : 0, $at);
    }

    public function total(int $subtotal, float $rate): int
    {
        return $subtotal + (int) round($subtotal * $rate / 100);
    }
}

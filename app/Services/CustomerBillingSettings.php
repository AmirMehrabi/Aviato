<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Customer;

class CustomerBillingSettings
{
    public function resolve(?Customer $customer = null): VmCreationPricing
    {
        $overrides = $customer?->billingSetting;

        return new VmCreationPricing(
            enabled: $overrides?->vm_creation_charge_enabled ?? AppSetting::vmCreationChargeEnabled(),
            percentage: max(0, min(100, $overrides?->vm_creation_charge_percentage ?? AppSetting::vmCreationChargePercentage())),
            enabledSource: $overrides?->vm_creation_charge_enabled === null ? 'global' : 'customer',
            percentageSource: $overrides?->vm_creation_charge_percentage === null ? 'global' : 'customer',
        );
    }
}

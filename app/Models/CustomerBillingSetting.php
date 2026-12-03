<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['vm_creation_charge_enabled', 'vm_creation_charge_percentage'])]
class CustomerBillingSetting extends Model
{
    protected function casts(): array
    {
        return [
            'vm_creation_charge_enabled' => 'boolean',
            'vm_creation_charge_percentage' => 'float',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}

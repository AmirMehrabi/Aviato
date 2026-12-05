<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerCustomer extends Model
{
    protected $fillable = [
        'reseller_id',
        'customer_id',
        'assigned_via',
        'assigned_by_user_id',
        'commission_pct_override',
        'unassigned_at',
    ];

    protected function casts(): array
    {
        return [
            'commission_pct_override' => 'decimal:2',
            'unassigned_at' => 'datetime',
        ];
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'reseller_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('unassigned_at');
    }
}

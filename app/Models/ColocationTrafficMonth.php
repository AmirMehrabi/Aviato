<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

class ColocationTrafficMonth extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'period_start' => UtcDateTime::class,
            'period_end' => UtcDateTime::class,
            'egress_bytes' => 'integer',
            'rated_amount' => 'integer',
            'invoiced_amount' => 'integer',
            'first_invoiced_at' => 'datetime',
            'pending_addresses' => 'array',
            'rating' => 'array',
        ];
    }
}

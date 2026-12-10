<?php

namespace App\Models;

use App\Models\Concerns\HasBillingIdentity;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'customer_id',
    'initiated_by_customer_id',
    'invoice_id',
    'wallet_id',
    'domain_order_id',
    'promotion_code_id',
    'promotion_redeemer_customer_id',
    'promotion_project_id',
    'provider',
    'type',
    'status',
    'amount',
    'promotion_bonus_amount',
    'currency',
    'authority',
    'provider_reference',
    'description',
    'gateway_payload',
    'paid_at',
    'failed_at',
    'hesabro_status',
    'hesabro_idempotency_key',
    'hesabro_factor_id',
    'hesabro_attempts',
    'hesabro_error',
    'hesabro_submitted_at',
])]
class Payment extends Model
{
    use HasBillingIdentity;

    public const TYPE_TOP_UP = 'top_up';

    public const TYPE_INVOICE = 'invoice';

    public const TYPE_DOMAIN = 'domain';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCESSFUL = 'successful';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function walletTransactions(): MorphMany
    {
        return $this->morphMany(WalletTransaction::class, 'reference');
    }

    public function promotionCode(): BelongsTo
    {
        return $this->belongsTo(PromotionCode::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isSuccessful(): bool
    {
        return $this->status === self::STATUS_SUCCESSFUL;
    }

    public function receiptNumber(): string
    {
        return sprintf('RCP-%08d', $this->id);
    }

    protected function casts(): array
    {
        return [
            'billing_identity' => 'encrypted:array',
            'amount' => 'integer',
            'promotion_bonus_amount' => 'integer',
            'gateway_payload' => 'array',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
            'hesabro_factor_id' => 'integer',
            'hesabro_attempts' => 'integer',
            'hesabro_submitted_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\ColocationService;
use App\Models\Customer;
use App\Models\DomainOrder;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Project;
use App\Models\WalletTransaction;
use App\Services\Domains\DomainOrderService;
use App\Services\Notifications\AdminOperationalNotifications;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentGatewayManager $gateways,
        private readonly PromotionService $promotions,
    ) {}

    public function createTopUp(Customer $customer, int $amount, ?string $description = null, ?string $provider = null, ?string $promotionCode = null, ?Customer $redeemer = null, ?Project $project = null, ?Request $request = null, ?DomainOrder $domainOrder = null, bool $directDomain = false, ?Customer $initiator = null): Payment
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }

        $provider ??= AppSetting::defaultPaymentGateway();
        $availableGateways = $this->gateways->available($redeemer ?? $customer);

        if (! array_key_exists($provider, $availableGateways)) {
            throw ValidationException::withMessages([
                'gateway' => 'درگاه پرداخت انتخاب‌شده در حال حاضر فعال و آماده نیست.',
            ]);
        }

        $wallet = $this->wallets->walletFor($customer);
        $payment = Payment::create([
            'customer_id' => $customer->id,
            'initiated_by_customer_id' => $directDomain ? null : ($initiator ?? $redeemer ?? $customer)->id,
            'wallet_id' => $wallet->id,
            'domain_order_id' => $domainOrder?->id,
            'provider' => $provider,
            'type' => $directDomain ? Payment::TYPE_DOMAIN : Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_PENDING,
            'amount' => $domainOrder?->currency === 'IRT' ? $amount * 10 : $amount,
            'currency' => $domainOrder ? 'IRR' : AppSetting::currency(),
            'authority' => $this->newAuthority(),
            'description' => $description ?: 'شارژ کیف پول مشتری',
        ]);

        if ($promotionCode !== null && $promotionCode !== '') {
            if (! $redeemer || ! $project) {
                $payment->delete();
                throw ValidationException::withMessages(['promotion_code' => 'اطلاعات فضای کاری برای کد هدیه کامل نیست.']);
            }
            try {
                $this->promotions->reserveForPayment($payment, $promotionCode, $redeemer, $project, $request);
            } catch (ValidationException $exception) {
                $payment->delete();
                throw $exception;
            }
        }

        $gateway = $this->gateways->gateway($provider);

        try {
            $payload = $gateway->initiate($payment);
        } catch (PaymentGatewayException|ValidationException $exception) {
            $this->promotions->releasePaymentReservation($payment, 'gateway_initiation_failed');
            $this->failTopUp($payment, [
                'initiation_failed_at' => now()->toIso8601String(),
                'failed_reason' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        if ($domainOrder) {
            $payload['_aviato_domain_return_host'] = request()->getHost();
        }

        $payment->forceFill([
            'gateway_payload' => $payload,
            'authority' => $payload['authority'] ?? $payment->authority,
        ])->save();

        return $payment->refresh();
    }

    public function completeTopUp(Payment $payment, array $payload = []): Payment
    {
        $completed = DB::transaction(function () use ($payment, $payload): Payment {
            if ($payment->invoice_id) {
                ColocationService::lockForUpdate()->findOrFail($payment->invoice->colocation_service_id);
                Invoice::lockForUpdate()->findOrFail($payment->invoice_id);
            }
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->isSuccessful()) {
                return $payment;
            }

            if (! $payment->isPending()) {
                throw ValidationException::withMessages(['payment' => 'Payment can no longer be completed.']);
            }

            $gateway = $this->gateways->gateway($payment->provider);
            $verifiedResult = data_get($payment->gateway_payload, '_aviato_verified_wallet_credit');
            $result = $verifiedResult ?? $gateway->complete($payment, $payload);

            if (! $payment->invoice_id && $payment->type === Payment::TYPE_TOP_UP
                && $payment->customer->wallet()->lockForUpdate()->first()?->is_locked) {
                if ($verifiedResult === null) {
                    $payment->forceFill([
                        'gateway_payload' => array_merge($payment->gateway_payload ?? [], [
                            '_aviato_verified_wallet_credit' => $result,
                        ]),
                    ])->save();
                }

                return $payment;
            }

            $payment->forceFill([
                'status' => Payment::STATUS_SUCCESSFUL,
                'provider_reference' => $result['provider_reference'] ?? $payment->provider_reference,
                'gateway_payload' => array_merge(Arr::except($payment->gateway_payload ?? [], ['_aviato_verified_wallet_credit']), $result['payload'] ?? [], ['completed_at' => now()->toIso8601String()]),
                'paid_at' => now(),
                'failed_at' => null,
            ])->save();

            if ($payment->invoice_id) {
                app(ColocationBillingService::class)->paymentCompleted($payment);

                return $payment->refresh();
            }

            if ($payment->type === Payment::TYPE_DOMAIN) {
                app(DomainOrderService::class)->directPaymentCompleted($payment);

                return $payment->refresh();
            }

            if ($payment->domain_order_id) {
                DomainOrder::lockForUpdate()->findOrFail($payment->domain_order_id);
            }
            $creditAmount = $payment->domain_order_id && AppSetting::currency() === 'IRT'
                ? intdiv($payment->amount, 10) : $payment->amount;
            $credit = $this->wallets->credit(
                $payment->customer,
                $creditAmount,
                'شارژ کیف پول از طریق '.$gateway->label(),
                reference: $payment,
                metadata: [
                    'category' => 'wallet_top_up',
                    'provider' => $payment->provider,
                    'payment_id' => $payment->id,
                    'authority' => $payment->authority,
                    'provider_reference' => $payment->provider_reference,
                ],
            );

            $this->promotions->completePaymentBonus($payment);
            $this->creditCustomerTopUpBonus($payment, $creditAmount);
            app(DomainOrderService::class)->paymentCompleted($payment);

            if ($payment->type === Payment::TYPE_TOP_UP) {
                $actorId = $payment->initiated_by_customer_id ?? data_get($payment->gateway_payload, '_aviato_wallet_journey.actor_id');
                $actor = $actorId ? Customer::find($actorId) : null;
                app(AdminOperationalNotifications::class)->smsAfterCommit(
                    'wallet_topup_admin',
                    (string) $payment->id,
                    $this->wallets->format($credit->amount, AppSetting::currency()),
                    ($actor ?? $payment->customer)->name,
                );
            }

            return $payment->refresh();
        });

        try {
            if ($completed->isSuccessful() && ! $completed->invoice_id) {
                app(HesabroAccountingService::class)->enqueue($completed);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $completed;
    }

    private function creditCustomerTopUpBonus(Payment $payment, int $creditAmount): void
    {
        if ($payment->type !== Payment::TYPE_TOP_UP || $payment->domain_order_id || $payment->promotion_code_id) {
            return;
        }

        $percentage = $payment->customer->billingSetting?->top_up_bonus_percentage;
        if ($percentage === null) {
            return;
        }

        $basisPoints = (int) str_replace('.', '', $percentage);
        $bonus = intdiv($creditAmount, 10_000) * $basisPoints
            + intdiv(($creditAmount % 10_000) * $basisPoints, 10_000);
        if ($bonus <= 0) {
            return;
        }

        $this->wallets->credit(
            $payment->customer,
            $bonus,
            'پاداش شارژ کیف پول',
            reference: $payment,
            metadata: [
                'category' => WalletTransaction::CATEGORY_TOP_UP_BONUS,
                'payment_id' => $payment->id,
                'bonus_percentage' => $percentage,
            ],
        );
    }

    public function createDomainPayment(DomainOrder $order, string $provider): Payment
    {
        if (! in_array($provider, ['mellat', 'zibal'], true)) {
            throw ValidationException::withMessages(['gateway' => 'درگاه پرداخت مستقیم انتخاب‌شده در دسترس نیست.']);
        }

        return $this->createTopUp($order->customer, $order->total, 'پرداخت سفارش دامنه '.$order->domain, $provider, domainOrder: $order, directDomain: true);
    }

    public function createInvoicePayment(Invoice $invoice, string $provider): Payment
    {
        // Hesabro's user-charge endpoint specifically funds its external wallet.
        if (! in_array($provider, ['mellat', 'zibal'], true) || ! array_key_exists($provider, $this->gateways->available())) {
            throw ValidationException::withMessages(['gateway' => 'درگاه پرداخت مستقیم انتخاب‌شده در دسترس نیست.']);
        }
        if (! in_array($invoice->currency, ['IRR', 'IRT'], true) || $invoice->total_amount <= 0) {
            throw ValidationException::withMessages(['payment' => 'واحد پول یا مبلغ صورتحساب برای پرداخت مستقیم معتبر نیست.']);
        }
        $payment = Payment::create([
            'customer_id' => $invoice->customer_id, 'wallet_id' => $invoice->customer->wallet->id,
            'invoice_id' => $invoice->id, 'provider' => $provider, 'type' => Payment::TYPE_INVOICE,
            'status' => Payment::STATUS_PENDING, 'amount' => $invoice->total_amount * ($invoice->currency === 'IRT' ? 10 : 1),
            'currency' => 'IRR', 'authority' => $this->newAuthority(), 'description' => 'پرداخت کولوکیشن — '.$invoice->number,
        ]);
        try {
            $payload = $this->gateways->gateway($provider)->initiate($payment);
        } catch (PaymentGatewayException|ValidationException $exception) {
            $this->failTopUp($payment, ['failed_reason' => $exception->getMessage()]);
            throw $exception;
        }
        $payment->update(['gateway_payload' => $payload, 'authority' => $payload['authority'] ?? $payment->authority]);

        return $payment->refresh();
    }

    public function failTopUp(Payment $payment, array $payload = []): Payment
    {
        return DB::transaction(function () use ($payment, $payload): Payment {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if (! $locked->isPending() || data_get($locked->gateway_payload, '_aviato_verified_wallet_credit')) {
                return $payment->refresh();
            }
            $this->promotions->releasePaymentReservation($locked, 'payment_failed');
            $locked->forceFill([
                'status' => Payment::STATUS_FAILED,
                'failed_at' => now(),
                'gateway_payload' => array_merge($locked->gateway_payload ?? [], $payload),
            ])->save();

            return $payment->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordGatewayPayload(Payment $payment, array $payload): Payment
    {
        return DB::transaction(function () use ($payment, $payload): Payment {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->isPending()) {
                $locked->forceFill([
                    'gateway_payload' => array_merge($locked->gateway_payload ?? [], $payload),
                ])->save();
            }

            return $locked;
        });
    }

    private function newAuthority(): string
    {
        do {
            $authority = strtoupper(Str::random(16));
        } while (Payment::query()->where('authority', $authority)->exists());

        return $authority;
    }
}

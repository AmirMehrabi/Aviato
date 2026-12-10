<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainOrder;
use App\Jobs\SendAdminOperationalSms;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\DomainContact;
use App\Models\DomainOperation;
use App\Models\DomainOrder;
use App\Models\DomainProduct;
use App\Models\ManagedDomain;
use App\Models\Payment;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Domains\DomainFulfillmentService;
use App\Services\Domains\DomainLifecycleService;
use App\Services\Domains\DomainManagementService;
use App\Services\Domains\DomainOrderService;
use App\Services\Domains\DomainPricingService;
use App\Services\Domains\DomainProvider;
use App\Services\Domains\DomainProviderBudget;
use App\Services\Domains\DomainProviderBusy;
use App\Services\HesabroAccountingService;
use App\Services\Payments\PaymentGatewayInterface;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\PaymentService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DomainCommerceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 25)->setTime(10, 0));
        Cache::flush();
        // Provider calls are faked and time is frozen; burst behavior has separate coverage.
        config(['domain-search.reseller_world.burst' => 100, 'domain-search.irpower.burst' => 100]);
        Queue::fake();
        Http::preventStrayRequests();
        AppSetting::setValue(AppSetting::DOMAIN_RESELLER_TOKEN, 'test-secret', 'string', 'domains');
        AppSetting::setValue(AppSetting::DOMAIN_MANAGEMENT_ENABLED, true, 'boolean', 'domains');
        AppSetting::setValue('domains.sales_enabled', true, 'boolean', 'domains');
        AppSetting::setValue(AppSetting::BILLING_CURRENCY, 'IRR', 'string', 'billing');
        AppSetting::setValue(AppSetting::TAX_ENABLED, false, 'boolean', 'billing');
        $this->customer = Customer::factory()->create();
        $this->customer->forceFill(['domain_management_enabled' => true])->save();
        foreach (['register', 'renew'] as $operation) {
            DomainProduct::create(['extension' => 'com', 'operation' => $operation, 'period' => 1, 'enabled' => true, 'supplier_price' => 8000000, 'retail_price' => 10000000, 'synced_at' => now()]);
        }
        $this->fakeProvider();
    }

    public function test_paid_order_waits_for_provider_capacity_then_completes_without_another_charge(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        config(['domain-search.reseller_world.per_minute' => 1]);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertSame(0, $order->operations()->count());

        config(['domain-search.reseller_world.per_minute' => 30]);
        $this->travel(61)->seconds();
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(1, $order->operations()->where('kind', 'register')->count());
    }

    public function test_local_gate_before_submission_does_not_leave_an_uncertain_operation(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $calls = 0;
        $budget = \Mockery::mock(DomainProviderBudget::class)->makePartial();
        $budget->shouldReceive('reserve')->andReturnUsing(function () use (&$calls): void {
            if (++$calls === 2) {
                throw new DomainProviderBusy(30);
            }
        });
        $this->app->instance(DomainProviderBudget::class, $budget);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(0, $order->operations()->count());
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/contact/create'));
        $this->app->forgetInstance(DomainProviderBudget::class);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_commerce_defaults_to_enabled_extensions_and_searches_the_full_catalog(): void
    {
        DomainProduct::create(['extension' => 'academy', 'operation' => 'register', 'period' => 1, 'enabled' => false]);
        $this->actingAs(User::factory()->create(), 'admin');

        $this->get('https://admin.localhost/settings/domains/commerce')
            ->assertOk()->assertViewHas('catalogTab', 'mine')
            ->assertViewHas('extensions', fn ($extensions) => $extensions->pluck('extension')->all() === ['com']);
        $this->get('https://admin.localhost/settings/domains/commerce?extension=%20.ACA%20')
            ->assertOk()->assertViewHas('catalogTab', 'all')
            ->assertViewHas('extensions', fn ($extensions) => $extensions->pluck('extension')->all() === ['academy']);
    }

    public function test_commerce_groups_durations_and_prioritizes_enabled_extensions(): void
    {
        DomainProduct::create(['extension' => 'academy', 'operation' => 'register', 'period' => 1, 'enabled' => false]);
        foreach (range(2, 10) as $period) {
            foreach (['register', 'renew'] as $operation) {
                DomainProduct::create(['extension' => 'com', 'operation' => $operation, 'period' => $period, 'enabled' => false]);
            }
        }
        $this->actingAs(User::factory()->create(), 'admin')
            ->get('https://admin.localhost/settings/domains/commerce?catalog=all')
            ->assertOk()->assertViewHas('extensions', fn ($extensions) => $extensions->total() === 2
                && $extensions->first()['extension'] === 'com' && $extensions->first()['products']->count() === 20);
    }

    public function test_commerce_attention_detects_missing_renewal_and_provider_routing_blocks(): void
    {
        $this->actingAs(User::factory()->create(), 'admin');
        $this->get('https://admin.localhost/settings/domains/commerce?catalog=attention')
            ->assertOk()->assertViewHas('extensions', fn ($extensions) => $extensions->isEmpty());
        DomainProduct::where('operation', 'renew')->update(['enabled' => false]);
        $this->get('https://admin.localhost/settings/domains/commerce?catalog=attention')
            ->assertOk()->assertSee('قیمت تمدید یک‌ساله معتبر نیست')
            ->assertViewHas('extensions', fn ($extensions) => $extensions->total() === 1);
        DomainProduct::where('operation', 'renew')->update(['enabled' => true]);
        AppSetting::setValue('domains.provider_routes', ['com' => 'irpower'], 'json', 'domains');
        $this->get('https://admin.localhost/settings/domains/commerce?catalog=attention')
            ->assertOk()->assertSee('مسیر سرویس‌دهنده نیازمند بررسی است');
    }

    public function test_commerce_separates_pricing_from_order_management(): void
    {
        $this->actingAs(User::factory()->create(), 'admin');
        $this->get('https://admin.localhost/settings/domains/commerce')->assertOk()->assertDontSee('id="order-status"', false);
        $this->get('https://admin.localhost/settings/domains/commerce?section=orders')->assertOk()
            ->assertSee('id="order-status"', false)->assertDontSee('id="extension-com"', false);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function fakeProvider(string $state = 'done', bool $registrationTimeout = false, int $cost = 8000000, string $expiry = '2027-10-25', ?string $contactHandle = 'CCOM-123', bool $infoUnavailable = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($state, $registrationTimeout, $cost, $expiry, $contactHandle, $infoUnavailable) {
            $url = $request->url();
            if (str_ends_with($url, '/check')) {
                return Http::response(['domain' => 'example.com', 'available' => true, 'premium' => false, 'price' => $cost]);
            }
            if (str_ends_with($url, '/final/prices')) {
                return Http::response(['com' => ['register' => [1 => ['price' => '9000000.00', 'promotion' => '8500000.00']], 'renew' => [1 => ['price' => 9000000]]], 'ir' => ['register' => [5 => ['price' => 500000]]]]);
            }
            if (str_ends_with($url, '/contact/create')) {
                return Http::response(['trackId' => 10, 'status' => 'pending']);
            }
            if (str_ends_with($url, '/contact/info')) {
                throw new \RuntimeException('Contact lookup must not be called with an email.');
            }
            if (str_ends_with($url, '/domain/register')) {
                return $registrationTimeout ? Http::failedConnection() : Http::response(['trackId' => 20]);
            }
            if (str_ends_with($url, '/renew')) {
                return Http::response(['trackId' => 30]);
            }
            if (str_ends_with($url, '/dns')) {
                return Http::response(['trackId' => 40]);
            }
            if (str_contains($url, '/manage/inquiry/')) {
                $track = basename($url);

                return Http::response(['data' => [['trackId' => (int) $track, 'job' => match ($track) {
                    '10' => 'CreateContactJob', '30' => 'RenewJob', '40' => 'UpdateDnsJob', default => 'RegisterJob'
                }, 'item' => $track === '10' ? 'owner@example.org' : 'example.com', 'status' => $track === '10' ? 'done' : $state, 'data' => $track === '10' ? ['contactId' => $contactHandle] : []]]]);
            }
            if (str_ends_with($url, '/info')) {
                if ($infoUnavailable) {
                    return Http::failedConnection();
                }

                return Http::response(['data' => ['id' => 123, 'domain' => 'example.com', 'expire_at' => $expiry, 'dns' => ['ns1.example.net', 'ns2.example.net']]]);
            }
            throw new \RuntimeException('Unexpected HTTP request: '.$url);
        });
    }

    private function order(bool $fund = false): DomainOrder
    {
        $order = app(DomainOrderService::class)->create($this->customer, 'example.com', 1);
        $order->update(['registrant' => ['name' => 'Owner Name', 'email' => 'owner@example.org', 'country' => 'IR', 'state' => 'Tehran', 'city' => 'Tehran', 'address' => 'Test address', 'postCode' => '1234567890', 'phone' => '+98.9121234567', 'fax' => '+98.9121234567', 'organization' => 'Owner Name'], 'nameservers' => ['ns1.example.net', 'ns2.example.net'], 'consented_at' => now()]);
        if ($fund) {
            app(WalletService::class)->credit($this->customer, 15000000, 'Test deposit');
        }

        return $order->fresh();
    }

    private function owned(): ManagedDomain
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        app(DomainFulfillmentService::class)->process($order->fresh());

        return ManagedDomain::firstOrFail();
    }

    private function fakeDirectGateway(int $initiations = 1, int $completions = 1): void
    {
        $gateway = \Mockery::mock(PaymentGatewayInterface::class);
        $gateway->shouldReceive('label')->andReturn('Test bank');
        $gateway->shouldReceive('initiate')->times($initiations)->andReturnUsing(fn (Payment $payment) => ['authority' => 'domain-'.$payment->id, 'redirect_url' => 'https://gateway.example/pay']);
        $gateway->shouldReceive('complete')->times($completions)->andReturn(['provider_reference' => 'domain-reference']);
        $manager = \Mockery::mock(PaymentGatewayManager::class);
        $manager->shouldReceive('available')->andReturn(['zibal' => 'Test bank', 'hesabro' => 'Wallet funding']);
        $manager->shouldReceive('gateway')->with('zibal')->andReturn($gateway);
        $this->app->instance(PaymentGatewayManager::class, $manager);
    }

    public function test_review_defaults_to_wallet_only_when_sufficient_and_explains_online_payment(): void
    {
        $this->fakeDirectGateway(0, 0);
        $order = $this->order(true);
        $this->actingAs($this->customer, 'customer')->get('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')
            ->assertOk()->assertViewHas('walletUsable', true)->assertSee('موجودی پس از پرداخت:')
            ->assertSee('پرداخت آنلاین')->assertDontSee('Wallet funding');
        app(WalletService::class)->debit($this->customer, 14000000, 'Other purchase');
        $response = $this->get('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')
            ->assertOk()->assertViewHas('walletUsable', false)->assertSee('موجودی کیف پول کافی نیست.');
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//input[@name="payment_method" and @value="wallet" and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="payment_method" and @value="online" and @checked]')->length);
    }

    public function test_wallet_choice_never_silently_creates_a_shortfall_payment(): void
    {
        $order = $this->order();
        $this->actingAs($this->customer, 'customer')->from('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')
            ->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'wallet'])
            ->assertRedirect()->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull($order->fresh()->funded_at);
    }

    public function test_wallet_choice_works_without_an_online_gateway(): void
    {
        $order = $this->order(true);
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'wallet'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_online_payment_charges_full_total_and_completes_without_touching_wallet(): void
    {
        $this->customer->billingSetting()->create(['top_up_bonus_percentage' => 10]);
        $this->fakeDirectGateway();
        $order = $this->order(true);
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'online', 'gateway' => 'zibal'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $payment = $order->fresh()->payment;
        $this->assertSame(Payment::TYPE_DOMAIN, $payment->type);
        $this->assertSame($order->total, $payment->amount);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
        $this->get('https://cp.localhost/wallet/payments/'.$payment->id.'/callback')
            ->assertRedirect('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review');
        app(PaymentService::class)->completeTopUp($payment->fresh());
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertNull($order->fresh()->wallet_transaction_id);
        app(DomainFulfillmentService::class)->process($order->fresh());
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(0, $order->fresh()->invoice->wallet_charged_amount);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertFalse(app(HesabroAccountingService::class)->enqueue($payment->fresh()));
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid.'/invoice')->assertOk()->assertSee('ثبت دامنه example.com');
        $this->get(route('customer.payments.receipt.show', $payment, false))->assertRedirect('https://cp.localhost/domains/orders/'.$order->uuid);
    }

    public function test_online_payment_with_partial_balance_charges_full_total_in_rials_for_toman_order(): void
    {
        AppSetting::setValue(AppSetting::BILLING_CURRENCY, 'IRT', 'string', 'billing');
        $this->fakeDirectGateway();
        $order = $this->order();
        app(WalletService::class)->credit($this->customer, 400000, 'Partial balance');
        $payment = app(DomainOrderService::class)->pay($order, 'zibal', paymentMethod: 'online');
        $this->assertSame(10000000, $payment->amount);
        $this->assertSame('IRR', $payment->currency);
        app(PaymentService::class)->completeTopUp($payment);
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertSame(400000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_domain_linked_wallet_top_up_does_not_receive_a_customer_bonus(): void
    {
        $this->customer->billingSetting()->create(['top_up_bonus_percentage' => 10]);
        $order = $this->order();
        $payment = Payment::create([
            'customer_id' => $this->customer->id,
            'wallet_id' => $this->customer->wallet->id,
            'domain_order_id' => $order->id,
            'provider' => 'dummy',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_PENDING,
            'amount' => 1_000_000,
            'currency' => 'IRR',
        ]);

        app(PaymentService::class)->completeTopUp($payment);

        $this->assertTrue($payment->fresh()->isSuccessful());
        $this->assertSame(1_000_000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_pending_online_payment_is_resumed_even_after_quote_expires_without_another_charge(): void
    {
        $this->fakeDirectGateway(1, 0);
        $order = $this->order(true);
        $service = app(DomainOrderService::class);
        $payment = $service->pay($order, 'zibal', paymentMethod: 'online');
        $this->travel(16)->minutes();
        $this->assertSame($payment->id, $service->pay($order->fresh(), null, paymentMethod: 'wallet')->id);
        $this->actingAs($this->customer, 'customer')->get('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')
            ->assertOk()->assertSee('ادامه پرداخت جاری')->assertSee('بررسی وضعیت پرداخت')->assertDontSee('>ویرایش</a>', false)
            ->assertDontSee('name="payment_method"', false);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
    }

    public function test_failed_online_payment_keeps_details_and_allows_a_new_attempt(): void
    {
        $this->fakeDirectGateway(2, 0);
        $order = $this->order();
        $payment = app(DomainOrderService::class)->pay($order, 'zibal', paymentMethod: 'online');
        app(PaymentService::class)->failTopUp($payment);
        $this->actingAs($this->customer, 'customer')->get('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')
            ->assertOk()->assertSee('پرداخت قبلی تکمیل نشد.')->assertSee('owner@example.org')->assertSee('پرداخت آنلاین');
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'online', 'gateway' => 'zibal'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payments', 2);
        $this->assertNotSame($payment->id, $order->fresh()->payment_id);
    }

    public function test_late_direct_payment_for_cancelled_order_is_returned_once_to_wallet(): void
    {
        User::factory()->create(['phone' => '09121234568']);
        AppSetting::setValue(AppSetting::SMS_GATEWAY, 'kavenegar');
        AppSetting::setValue('notifications.templates', ['wallet_topup_admin' => ['sms_enabled' => true]], 'json');
        $this->fakeDirectGateway();
        $order = $this->order();
        $payment = app(DomainOrderService::class)->pay($order, 'zibal', paymentMethod: 'online');
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/cancel')->assertRedirect();
        app(PaymentService::class)->completeTopUp($payment);
        app(PaymentService::class)->completeTopUp($payment->fresh());
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10000000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('domain_claims', 0);
        Queue::assertNotPushed(SendAdminOperationalSms::class);
        $this->assertSame(1, WalletTransaction::where('type', 'refund')->count());
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertOk()->assertSee('به حساب بانکی واریز نشده است.');
    }

    public function test_direct_payment_after_quote_expiry_returns_funds_and_requires_review(): void
    {
        $this->fakeDirectGateway();
        $order = $this->order();
        $payment = app(DomainOrderService::class)->pay($order, 'zibal', paymentMethod: 'online');
        $this->travel(16)->minutes();
        app(PaymentService::class)->completeTopUp($payment);
        $this->assertSame('draft', $order->fresh()->status);
        $this->assertSame(10000000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('domain_claims', 0);
        $this->assertNull($order->fresh()->funded_at);
    }

    public function test_registration_failure_after_direct_payment_refunds_wallet_once(): void
    {
        $this->fakeDirectGateway();
        $order = $this->order(true);
        $payment = app(DomainOrderService::class)->pay($order, 'zibal', paymentMethod: 'online');
        app(PaymentService::class)->completeTopUp($payment);
        $this->fakeProvider(state: 'failed');
        app(DomainFulfillmentService::class)->process($order->fresh());
        app(DomainOrderService::class)->fail($order->fresh(), 'Failure');
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(25000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::where('type', 'refund')->count());
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_online_checkout_rejects_wallet_funding_gateway_and_requires_explicit_choice(): void
    {
        $this->fakeDirectGateway(0, 0);
        $order = $this->order(true);
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1])
            ->assertSessionHasErrors('payment_method');
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'online', 'gateway' => 'hesabro'])
            ->assertSessionHasErrors('gateway');
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
    }

    public function test_search_shows_retail_and_current_renewal_but_never_supplier_costs(): void
    {
        $this->actingAs($this->customer, 'customer')->postJson('https://cp.localhost/domains/check', ['domain' => 'example.com'])
            ->assertOk()->assertJsonPath('data.retail.periods', [1])->assertJsonMissingPath('data.price')->assertJsonMissingPath('data.supplier_price')->assertJsonStructure(['data' => ['retail' => ['total', 'renewal']]])->assertDontSee('test-secret');
    }

    public function test_search_quotes_the_selected_term_even_when_one_year_is_unavailable(): void
    {
        DomainProduct::where('operation', 'register')->update(['period' => 5, 'retail_price' => 45000000]);
        $wallets = app(WalletService::class);

        $this->actingAs($this->customer, 'customer')->postJson('https://cp.localhost/domains/check', ['domain' => 'example.com'])
            ->assertOk()
            ->assertJsonPath('data.retail.periods', [5])
            ->assertJsonPath('data.retail.prices.5.total', $wallets->format(45000000, 'IRR'))
            ->assertJsonPath('data.retail.prices.5.renewal', $wallets->format(10000000, 'IRR'));
    }

    public function test_checkout_saves_steps_prefills_owner_and_uses_editable_default_nameservers(): void
    {
        AppSetting::setValue('domains.default_nameservers', ['ns1.default.net', 'ns2.default.net'], 'json', 'domains');
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders', ['domain' => 'example.com', 'period' => 1])->assertRedirect();
        $order = DomainOrder::firstOrFail();
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertOk()->assertSee('دامنه به نام چه کسی ثبت شود؟')->assertSee($this->customer->email);
        $this->patch('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'owner', 'name' => 'Owner Name', 'email' => 'owner@example.org', 'country' => 'IR', 'state' => 'Tehran', 'city' => 'Tehran', 'address' => 'Test address', 'postCode' => '12345', 'phone' => '۰۹۱۲۱۲۳۴۵۶۷', 'save_contact' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('domain_contacts', 1);
        $this->assertSame(['ns1.default.net', 'ns2.default.net'], $order->fresh()->nameservers);
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertOk()->assertViewHas('step', 'review')->assertSee('ns1.default.net');
        $this->assertSame('+98.9121234567', $order->fresh()->registrant['phone']);
        $this->assertStringNotContainsString('owner@example.org', DB::table('domain_contacts')->value('details'));
        $this->patch('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'setup', 'nameservers' => ['ns1.example.net', 'ns2.example.net']])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid.'?step=review')->assertOk()->assertSee('همه‌چیز آماده است؟')->assertSee('owner@example.org');
    }

    public function test_saved_contact_profiles_are_scoped_to_customer(): void
    {
        $order = $this->order();
        $foreign = DomainContact::create(['customer_id' => Customer::factory()->create()->id, 'label' => 'Private', 'details' => ['email' => 'private@example.org']]);
        $this->actingAs($this->customer, 'customer')->patch('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'owner', 'contact_id' => $foreign->id])->assertNotFound();
    }

    public function test_purchase_completes_once_with_one_charge_invoice_and_owned_domain(): void
    {
        $order = $this->order(true);
        $service = app(DomainOrderService::class);
        $service->pay($order, null);
        $service->pay($order->fresh(), null);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertDatabaseCount('domain_claims', 1);
        app(DomainFulfillmentService::class)->process($order->fresh());
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('CCOM-123', $order->fresh()->registrant['provider_handle']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/contact/info'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/domain/register')
            && $request['holder'] === 'CCOM-123' && $request['billing'] === 'CCOM-123'
            && $request['admin'] === 'CCOM-123' && $request['tech'] === 'CCOM-123');

        $this->assertDatabaseCount('managed_domains', 1);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('domain_claims', 0);
        $this->assertSame(1, WalletTransaction::where('type', 'charge')->count());
        $this->actingAs($this->customer, 'customer')->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertOk()->assertSee('مدیریت دامنه');
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid.'/invoice')->assertOk()->assertSee('DOM-00000001')->assertSee('ثبت دامنه example.com');
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/domain/register'))->count());
    }

    public function test_completed_contact_without_handle_does_not_submit_registration(): void
    {
        $this->fakeProvider(contactHandle: null);
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        app(DomainFulfillmentService::class)->process($order->fresh());

        $this->assertSame('needs_review', $order->fresh()->status);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/domain/register')
            || str_ends_with($request->url(), '/contact/info'));
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_fulfillment_and_renewal_keep_the_purchase_workspace_after_switching(): void
    {
        $project = $this->customer->ownedProjects()->create(['name' => 'Store']);
        $project->members()->create(['customer_id' => $this->customer->id, 'role' => 'owner']);
        $order = $this->order(true);
        $order->update(['project_id' => $project->id]);
        app(DomainOrderService::class)->pay($order->fresh(), null);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $domain = $order->fresh()->managedDomain;
        $this->assertSame($project->id, $domain->project_id);
        $this->assertSame($this->customer->id, $domain->customer_id);
        $renewal = app(DomainOrderService::class)->create($this->customer, $domain->name, 1, $domain);
        $this->assertSame($project->id, $renewal->project_id);
    }

    public function test_timeout_after_submission_keeps_money_reserved_and_never_registers_twice(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->fakeProvider(registrationTimeout: true);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('needs_review', $order->fresh()->status);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame(0, WalletTransaction::where('type', 'refund')->count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/domain/register'));
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/domain/register'))->count());
    }

    public function test_confirmed_failure_releases_reservation_exactly_once_even_for_locked_wallet(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->customer->wallet->update(['is_locked' => true]);
        $this->fakeProvider(state: 'failed');
        app(DomainFulfillmentService::class)->process($order->fresh());
        app(DomainOrderService::class)->fail($order->fresh(), 'Failure');
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::where('type', 'refund')->count());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('domain_claims', 0);
    }

    public function test_expired_quote_cannot_charge_until_explicitly_refreshed_and_accepted(): void
    {
        $order = $this->order(true);
        $this->travel(16)->minutes();
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1, 'payment_method' => 'wallet'])->assertSessionHasErrors('payment');
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/refresh')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->consented_at);
    }

    public function test_premium_or_increased_supplier_cost_does_not_charge_customer(): void
    {
        $order = $this->order(true);
        $this->fakeProvider(cost: 11000000);
        try {
            app(DomainOrderService::class)->pay($order, null);
            $this->fail('Expected changed-price validation');
        } catch (ValidationException) {
        }
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['domain' => 'example.com', 'available' => true, 'premium' => true, 'price' => 8000000])]);
        $this->expectException(ValidationException::class);
        app(DomainOrderService::class)->pay($order, null);
    }

    public function test_two_orders_cannot_reserve_for_the_same_domain(): void
    {
        $order = $this->order(true);
        $second = $order->replicate();
        $second->uuid = (string) Str::uuid();
        $second->save();
        app(DomainOrderService::class)->pay($order, null);
        app(DomainOrderService::class)->pay($second, null);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertNull($second->fresh()->wallet_transaction_id);
        $this->assertDatabaseCount('domain_claims', 1);
    }

    public function test_owner_keeps_management_and_renewal_when_new_sales_access_is_revoked(): void
    {
        $domain = $this->owned();
        $this->customer->forceFill(['domain_management_enabled' => false])->save();
        AppSetting::setValue(AppSetting::DOMAIN_MANAGEMENT_ENABLED, false, 'boolean', 'domains');
        AppSetting::setValue('domains.sales_enabled', false, 'boolean', 'domains');
        $this->actingAs($this->customer, 'customer')->get('https://cp.localhost/domains')->assertOk()->assertSee('دامنه‌های فضای کاری');
        $this->get('https://cp.localhost/domains/'.$domain->uuid)->assertOk();
        $this->post('https://cp.localhost/domains/'.$domain->uuid.'/renew', ['period' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('https://cp.localhost/domains/orders', ['domain' => 'other.com', 'period' => 1])->assertForbidden();
        $this->postJson('https://cp.localhost/domains/check', ['domain' => 'other.com'])->assertForbidden();
    }

    public function test_other_customers_cannot_view_or_modify_orders_domains_or_invoices(): void
    {
        $domain = $this->owned();
        $order = DomainOrder::firstOrFail();
        $other = Customer::factory()->create();
        $other->forceFill(['domain_management_enabled' => true])->save();
        $this->actingAs($other, 'customer')->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertNotFound();
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/pay', ['terms' => 1])->assertNotFound();
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid.'/invoice')->assertNotFound();
        $this->get('https://cp.localhost/invoices/'.$order->invoice_id)->assertNotFound();
        $this->get('https://cp.localhost/domains/'.$domain->uuid)->assertNotFound();
        $this->patch('https://cp.localhost/domains/'.$domain->uuid.'/nameservers', ['nameservers' => ['ns1.other.net', 'ns2.other.net']])->assertNotFound();
    }

    public function test_price_sync_leaves_new_extensions_disabled_and_supports_ir_handle_mode(): void
    {
        $count = app(DomainPricingService::class)->sync();
        $this->assertSame(3, $count);
        $ir = DomainProduct::where('extension', 'ir')->firstOrFail();
        $this->assertFalse($ir->enabled);
        $this->assertSame('registry_handle', $ir->contact_mode);
        $this->assertSame(8500000, DomainProduct::where('extension', 'com')->where('operation', 'register')->value('supplier_price'));
        $this->actingAs(User::factory()->create(['role' => 'support']), 'admin')->get('https://admin.localhost/settings/domains/commerce')->assertForbidden();
        $this->actingAs(User::factory()->create(), 'admin')->get('https://admin.localhost/settings/domains/commerce')->assertOk()->assertSee('قیمت‌گذاری پسوندها');
    }

    public function test_stale_costs_or_missing_renewal_price_prevent_checkout(): void
    {
        DomainProduct::where('operation', 'register')->update(['synced_at' => now()->subDays(2)]);
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders', ['domain' => 'example.com', 'period' => 1])->assertSessionHasErrors('domain');
        DomainProduct::where('operation', 'register')->update(['synced_at' => now()]);
        DomainProduct::where('operation', 'renew')->update(['enabled' => false]);
        $this->post('https://cp.localhost/domains/orders', ['domain' => 'example.com', 'period' => 1])->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('domain_orders', 0);
    }

    public function test_nameserver_changes_are_tracked_and_only_display_after_confirmation(): void
    {
        $domain = $this->owned();
        app(DomainManagementService::class)->nameservers($domain, ['ns1.new.net', 'ns2.new.net']);
        $this->assertSame(['ns1.example.net', 'ns2.example.net'], $domain->fresh()->nameservers);
        $operation = DomainOperation::where('kind', 'nameservers')->firstOrFail();
        app(DomainManagementService::class)->reconcile($operation);
        $this->assertSame(['ns1.new.net', 'ns2.new.net'], $domain->fresh()->nameservers);
        $this->assertSame('done', $operation->fresh()->status);
    }

    public function test_automatic_renewal_requires_consent_and_price_limit_and_disable_keeps_domain(): void
    {
        $domain = $this->owned();
        $this->actingAs($this->customer, 'customer')->patch('https://cp.localhost/domains/'.$domain->uuid.'/auto-renew', ['enabled' => 1, 'limit_toman' => 1500000])->assertSessionHasErrors('consent');
        $this->patch('https://cp.localhost/domains/'.$domain->uuid.'/auto-renew', ['enabled' => 1, 'limit_toman' => 1500000, 'consent' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($domain->fresh()->auto_renew);
        $this->assertSame(15000000, $domain->fresh()->auto_renew_limit);
        $this->patch('https://cp.localhost/domains/'.$domain->uuid.'/auto-renew', ['enabled' => 0])->assertRedirect();
        $this->assertFalse($domain->fresh()->auto_renew);
        $this->assertSame('active', $domain->fresh()->status);
    }

    public function test_renewal_needs_confirmed_extended_expiry_and_has_a_separate_invoice(): void
    {
        $domain = $this->owned();
        $domain->update(['expires_at' => now()->addDays(5)]);
        app(WalletService::class)->credit($this->customer, 15000000, 'Renewal funds');
        $this->fakeProvider(expiry: '2027-10-30');
        $order = app(DomainOrderService::class)->create($this->customer, $domain->name, 1, $domain);
        $order->update(['consented_at' => now()]);
        app(DomainOrderService::class)->pay($order->fresh(), null);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseCount('managed_domains', 1);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertSame('2027-10-30', $domain->fresh()->expires_at->toDateString());
    }

    public function test_gateway_payment_is_attached_to_order_before_initiation_and_callback_reserves_once(): void
    {
        $gateway = \Mockery::mock(PaymentGatewayInterface::class);
        $gateway->shouldReceive('label')->andReturn('Test gateway');
        $gateway->shouldReceive('initiate')->once()->withArgs(fn (Payment $payment) => $payment->domain_order_id !== null)->andReturn(['authority' => 'test-authority']);
        $gateway->shouldReceive('complete')->once()->andReturn(['provider_reference' => 'test-ref']);
        $manager = \Mockery::mock(PaymentGatewayManager::class);
        $manager->shouldReceive('available')->andReturn(['test' => 'Test gateway']);
        $manager->shouldReceive('gateway')->with('test')->andReturn($gateway);
        $this->app->instance(PaymentGatewayManager::class, $manager);
        $order = $this->order();
        app(WalletService::class)->credit($this->customer, 4000000, 'Partial funds');
        $payment = app(DomainOrderService::class)->pay($order, 'test');
        $this->assertSame(6000000, $payment->amount);
        $this->assertSame($order->id, $payment->domain_order_id);
        $payment->update(['gateway_payload' => $payment->gateway_payload + ['_aviato_domain_return_host' => 'my.aviato.ir']]);
        $payload = $payment->gateway_payload;
        $payload['_aviato_domain_return_host'] = 'my.aviato.ir';
        $payment->update(['gateway_payload' => $payload]);
        $this->get('https://cp.localhost/wallet/payments/'.$payment->id.'/callback')->assertRedirect('https://my.aviato.ir/domains/orders/'.$order->uuid.'?step=review');
        app(PaymentService::class)->completeTopUp($payment->fresh());
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertSame(0, $this->customer->wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::where('metadata->category', 'wallet_top_up')->count());
        $this->assertSame(1, WalletTransaction::where('metadata->category', 'domain_reservation')->count());
    }

    public function test_ir_checkout_uses_registry_handles_without_creating_international_contact(): void
    {
        foreach (['register', 'renew'] as $op) {
            DomainProduct::create(['extension' => 'ir', 'operation' => $op, 'period' => 1, 'enabled' => true, 'supplier_price' => 100000, 'retail_price' => 150000, 'synced_at' => now(), 'contact_mode' => 'registry_handle']);
        }
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders', ['domain' => 'example.ir', 'period' => 1])->assertRedirect();
        $order = DomainOrder::firstOrFail();
        $this->get('https://cp.localhost/domains/orders/'.$order->uuid)->assertOk()->assertSee('شناسه صاحب امتیاز')->assertDontSee('نام و نام خانوادگی مالک');
        $this->patch('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'owner', 'holder' => 'ab123-irnic', 'admin' => 'ab123-irnic', 'tech' => 'ab123-irnic', 'billing' => 'ab123-irnic'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('ab123-irnic', $order->fresh()->registrant['holder']);
        Http::assertNothingSent();
    }

    public function test_pending_registration_can_be_reconciled_without_resubmission(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->fakeProvider(state: 'pending');
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('confirming', $order->fresh()->status);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/domain/register'))->count());
        $this->fakeProvider();
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/domain/register') || str_ends_with($r->url(), '/contact/create'));
    }

    public function test_tax_is_snapshotted_and_invoice_does_not_add_it_twice(): void
    {
        AppSetting::setValue(AppSetting::TAX_ENABLED, true, 'boolean', 'billing');
        AppSetting::setValue(AppSetting::TAX_RATE_PERCENTAGE, 10, 'number', 'billing');
        $order = $this->order(true);
        $this->assertSame(11000000, $order->total);
        app(DomainOrderService::class)->pay($order, null);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $invoice = $order->fresh()->invoice;
        $this->assertSame(10000000, $invoice->subtotal_amount);
        $this->assertSame(1000000, $invoice->tax_amount);
        $this->assertSame(11000000, $invoice->items()->sum('subtotal'));
        $this->assertSame(4000000, $this->customer->wallet->fresh()->balance);
    }

    public function test_automatic_renewal_reserves_once_within_limit_and_uses_no_gateway(): void
    {
        $domain = $this->owned();
        $domain->update(['expires_at' => now()->addDays(5), 'auto_renew' => true, 'auto_renew_limit' => 12000000, 'auto_renew_consented_at' => now()]);
        app(WalletService::class)->credit($this->customer, 10000000, 'Renewal funding');
        $this->fakeProvider(expiry: '2026-10-30');
        app(DomainLifecycleService::class)->daily();
        app(DomainLifecycleService::class)->daily();
        $this->assertSame(1, DomainOrder::where('operation', 'renew')->where('status', 'funded')->count());
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame(1, $this->customer->notifications()->where('data->event', 'domain_expiry')->count());
    }

    public function test_automatic_renewal_respects_price_cap_and_low_funds_without_charging_bank(): void
    {
        $domain = $this->owned();
        $domain->update(['expires_at' => now()->addDays(5), 'auto_renew' => true, 'auto_renew_limit' => 9000000, 'auto_renew_consented_at' => now()]);
        $this->fakeProvider(expiry: '2026-10-30');
        app(DomainLifecycleService::class)->daily();
        $this->assertSame(0, DomainOrder::where('operation', 'renew')->where('status', 'funded')->count());
        $domain->update(['auto_renew_limit' => 12000000]);
        app(DomainLifecycleService::class)->daily();
        app(DomainLifecycleService::class)->daily();
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->assertSame(3, $this->customer->notifications()->where('data->event', 'domain_expiry')->count());
    }

    public function test_fixed_retail_survives_cost_sync_while_automatic_prices_respect_margin(): void
    {
        $product = DomainProduct::where('operation', 'register')->firstOrFail();
        $product->update(['minimum_margin' => 3000000]);
        app(DomainPricingService::class)->sync();
        $this->assertSame(10000000, $product->fresh()->retail_price);
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders', ['domain' => 'example.com', 'period' => 1])->assertSessionHasErrors('domain');
        $product->update(['automatic_pricing' => true, 'markup_percent' => 25]);
        app(DomainPricingService::class)->sync();
        $this->assertSame(11500000, $product->fresh()->retail_price);
    }

    public function test_funded_order_details_cannot_change_after_payment(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->actingAs($this->customer, 'customer')->patch('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'setup', 'nameservers' => ['ns1.other.net', 'ns2.other.net']])->assertStatus(409);
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/cancel')->assertStatus(409);
        $this->post('https://cp.localhost/domains/orders/'.$order->uuid.'/refresh')->assertStatus(409);
    }

    public function test_admin_cannot_attach_tracking_for_another_domain_and_must_record_refund_evidence(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->fakeProvider(registrationTimeout: true);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->actingAs(User::factory()->create(), 'admin');
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['data' => [['trackId' => 999, 'item' => 'another.com', 'job' => 'RegisterJob', 'status' => 'done']]])]);
        $operation = $order->operations()->where('kind', 'register')->firstOrFail();
        $this->post('https://admin.localhost/settings/domains/orders/'.$order->uuid.'/reconcile', ['operation_id' => $operation->id, 'track_id' => '999'])->assertSessionHasErrors('track_id');
        $this->post('https://admin.localhost/settings/domains/orders/'.$order->uuid.'/not-submitted', ['confirmed_not_executed' => 1])->assertSessionHasErrors('provider_reference');
        $this->assertSame('needs_review', $order->fresh()->status);
        $this->post('https://admin.localhost/settings/domains/orders/'.$order->uuid.'/not-submitted', ['confirmed_not_executed' => 1, 'provider_reference' => 'Provider support ticket ABC123 confirmed not executed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(15000000, $this->customer->wallet->fresh()->balance);
    }

    public function test_irt_checkout_sends_rials_to_gateway_and_credits_wallet_in_tomans(): void
    {
        $admin = User::factory()->create(['phone' => '09121234568']);
        $payer = Customer::factory()->create(['name' => 'Domain Checkout Payer']);
        AppSetting::setValue(AppSetting::SMS_GATEWAY, 'kavenegar');
        AppSetting::setValue('notifications.templates', ['wallet_topup_admin' => ['sms_enabled' => true]], 'json');
        AppSetting::setValue(AppSetting::BILLING_CURRENCY, 'IRT', 'string', 'billing');
        $gateway = \Mockery::mock(PaymentGatewayInterface::class);
        $gateway->shouldReceive('label')->andReturn('Test gateway');
        $gateway->shouldReceive('initiate')->once()->withArgs(fn (Payment $payment) => $payment->amount === 10000000 && $payment->currency === 'IRR')->andReturn(['authority' => 'irt-authority']);
        $gateway->shouldReceive('complete')->once()->andReturn(['provider_reference' => 'irt-ref']);
        $manager = \Mockery::mock(PaymentGatewayManager::class);
        $manager->shouldReceive('available')->andReturn(['test' => 'Test gateway']);
        $manager->shouldReceive('gateway')->with('test')->andReturn($gateway);
        $this->app->instance(PaymentGatewayManager::class, $manager);
        $order = $this->order();
        $this->assertSame(1000000, $order->total);
        $payment = app(DomainOrderService::class)->pay($order, 'test', initiator: $payer);
        app(PaymentService::class)->completeTopUp($payment);
        $this->assertSame('funded', $order->fresh()->status);
        $this->assertSame(0, $this->customer->wallet->fresh()->balance);
        $this->assertSame(1000000, (int) WalletTransaction::where('metadata->category', 'wallet_top_up')->value('amount'));
        Queue::assertPushed(SendAdminOperationalSms::class, fn ($job) => $job->recipientId === $admin->id
            && $job->reference === (string) $payment->id && $job->actorName === $payer->name && $job->detail === '۱,۰۰۰,۰۰۰ تومان');
    }

    public function test_late_payment_for_cancelled_order_only_credits_wallet(): void
    {
        $gateway = \Mockery::mock(PaymentGatewayInterface::class);
        $gateway->shouldReceive('label')->andReturn('Test gateway');
        $gateway->shouldReceive('initiate')->once()->andReturn(['authority' => 'cancelled-authority']);
        $gateway->shouldReceive('complete')->once()->andReturn(['provider_reference' => 'cancelled-ref']);
        $manager = \Mockery::mock(PaymentGatewayManager::class);
        $manager->shouldReceive('available')->andReturn(['test' => 'Test gateway']);
        $manager->shouldReceive('gateway')->with('test')->andReturn($gateway);
        $this->app->instance(PaymentGatewayManager::class, $manager);
        $order = $this->order();
        $payment = app(DomainOrderService::class)->pay($order, 'test');
        $this->actingAs($this->customer, 'customer')->post('https://cp.localhost/domains/orders/'.$order->uuid.'/cancel')->assertRedirect();
        app(PaymentService::class)->completeTopUp($payment);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10000000, $this->customer->wallet->fresh()->balance);
        $this->assertDatabaseCount('domain_claims', 0);
    }

    public function test_checkout_redirect_stays_on_customer_portal_alias(): void
    {
        $this->actingAs($this->customer, 'customer')->post('https://my.aviato.ir/domains/orders', ['domain' => 'example.com', 'period' => 1])->assertRedirect('https://my.aviato.ir/domains/orders/'.DomainOrder::firstOrFail()->uuid);
    }

    public function test_successful_job_without_full_purchased_term_does_not_settle_funds(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->fakeProvider(expiry: '2027-04-25');
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('confirming', $order->fresh()->status);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('managed_domains', 0);
        $this->assertSame(5000000, $this->customer->wallet->fresh()->balance);
        $this->fakeProvider();
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/domain/register'));
    }

    public function test_scheduler_recovers_completed_registration_after_info_outage_without_duplicate_billing(): void
    {
        $order = $this->order(true);
        app(DomainOrderService::class)->pay($order, null);
        $this->fakeProvider(infoUnavailable: true);
        app(DomainFulfillmentService::class)->process($order->fresh());
        $this->assertSame('done', $order->operations()->where('kind', 'register')->firstOrFail()->status);
        $this->assertSame('confirming', $order->fresh()->status);
        $this->assertDatabaseCount('invoices', 0);

        $this->fakeProvider();
        $this->artisan('domains:reconcile')->assertSuccessful();
        Queue::assertPushed(ProcessDomainOrder::class, fn ($job) => $job->orderId === $order->id);
        $job = new ProcessDomainOrder($order->id);
        $job->handle(app(DomainFulfillmentService::class));
        $job->handle(app(DomainFulfillmentService::class));

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('2027-10-25', $order->fresh()->managedDomain->expires_at->toDateString());
        $this->assertDatabaseCount('managed_domains', 1);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame(1, WalletTransaction::where('type', 'charge')->count());
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/domain/register')
            || str_ends_with($request->url(), '/contact/create'));
    }

    public function test_domain_info_rejects_mismatched_domain_and_invalid_expiry(): void
    {
        foreach ([
            ['id' => 123, 'domain' => 'other.com', 'expire_at' => '2027-10-25'],
            ['id' => 123, 'domain' => 'example.com', 'expire_at' => '2027-02-30'],
            ['domain' => 'example.com', 'expire_at' => '2027-10-25'],
        ] as $data) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['data' => $data])]);
            try {
                app(DomainProvider::class)->info('example.com');
                $this->fail('Invalid domain information was accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertContains($exception->getMessage(), [
                    'Domain ownership or expiry could not be confirmed.', 'Invalid domain expiry date.',
                ]);
            }
        }
    }

    public function test_malformed_owner_fields_return_validation_errors(): void
    {
        $order = $this->order();
        $this->actingAs($this->customer, 'customer')->patchJson('https://cp.localhost/domains/orders/'.$order->uuid, ['stage' => 'owner', 'country' => ['IR'], 'phone' => ['09121234567']])->assertUnprocessable()->assertJsonValidationErrors(['country', 'phone']);
    }
}

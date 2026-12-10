<?php

namespace Tests\Feature;

use App\Jobs\SendAdminOperationalSms;
use App\Models\AppSetting;
use App\Models\BillingIdentity;
use App\Models\CorporateProfile;
use App\Models\CorporateRequest;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProjectMember;
use App\Models\ProxmoxServer;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmBundle;
use App\Models\WalletTransaction;
use App\Services\InvoiceService;
use App\Services\Payments\HesabroPaymentException;
use App\Services\Payments\MellatClientInterface;
use App\Services\PaymentService;
use App\Services\ProjectAccessService;
use App\Services\ProxmoxService;
use App\Services\UsageBillingService;
use App\Services\WalletNetworkRestrictionService;
use App\Services\WalletRestrictionService;
use App\Services\WalletService;
use App\Support\Jalali;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerWalletBillingTest extends TestCase
{
    use RefreshDatabase;

    private string $customerBaseUrl = 'https://cp.localhost';

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.wallet_test_email' => null, 'payments.public_gateways' => null]);
    }

    public function test_customer_can_complete_mellat_top_up_flow_once(): void
    {
        $admin = $this->enableAdminTopUpSms();
        User::factory()->create(['phone' => '09121234569', 'role' => 'custom', 'permissions' => ['virtual-machines.read']]);
        $customer = Customer::factory()->create();
        $payer = Customer::factory()->create(['name' => 'Workspace Payment Member']);
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $payment = app(PaymentService::class)->createTopUp($customer, 200000, 'شارژ کیف پول توسط مشتری', redeemer: $payer);
        $this->assertSame($payer->id, $payment->initiated_by_customer_id);
        Queue::assertNotPushed(SendAdminOperationalSms::class);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/gateway')
            ->assertOk()
            ->assertSee('Mellat')
            ->assertSee($payment->authority);

        $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
            'RefId' => $payment->authority,
            'ResCode' => '0',
            'SaleOrderId' => $payment->id,
            'SaleReferenceId' => '127926981246',
        ])
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertCookieMissing(config('session.cookie'));

        $this->get($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertOk()
            ->assertSee('پرداخت با موفقیت تایید شد و کیف پول شما شارژ شد.')
            ->assertSee('مشاهده رسید پرداخت')
            ->assertSee('/payments/'.$payment->id.'/receipt', false);

        $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
            'RefId' => $payment->authority,
            'ResCode' => '0',
            'SaleOrderId' => $payment->id,
            'SaleReferenceId' => '127926981246',
        ])
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'amount' => 200000,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('wallet_transactions', [
            'customer_id' => $customer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => 200000,
            'reference_type' => 'App\\Models\\Payment',
            'reference_id' => $payment->id,
        ]);

        $this->assertSame(200000, $customer->wallet()->firstOrFail()->balance);
        Queue::assertPushed(SendAdminOperationalSms::class, 1);
        $job = Queue::pushed(SendAdminOperationalSms::class)->sole();
        $this->assertSame($admin->id, $job->recipientId);

        AppSetting::setValue(AppSetting::KAVENEGAR_API_KEY, 'test-key');
        Http::fake(['api.kavenegar.com/*' => Http::response(['return' => ['status' => 200]])]);
        app()->call([$job, 'handle']);
        Http::assertSent(fn ($request) => $request['template'] === 'aviato-wallet-topup-admin'
            && $request['token'] === (string) $payment->id
            && $request['token10'] === '۲۰,۰۰۰ تومان'
            && $request['token20'] === 'Workspace Payment Member');
    }

    public function test_mellat_partial_debt_repayment_completes_and_credits_wallet_only_once(): void
    {
        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => -8520367]);
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $payment = app(PaymentService::class)->createTopUp($customer, 1089000)->refresh();
        $callback = [
            'RefId' => $payment->authority,
            'ResCode' => '0',
            'SaleOrderId' => $payment->id,
            'SaleReferenceId' => '127926981246',
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', $callback)
                ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);
        }

        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame(-7431367, $customer->wallet()->firstOrFail()->balance);
        $this->assertSame(1, $payment->walletTransactions()->count());
        $this->assertDatabaseHas('wallet_transactions', [
            'customer_id' => $customer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => 1089000,
            'balance_before' => -8520367,
            'balance_after' => -7431367,
            'reference_id' => $payment->id,
        ]);
    }

    public function test_wallet_debit_cannot_increase_debt_without_allow_negative(): void
    {
        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => -200000]);

        try {
            app(WalletService::class)->debit($customer, 100000, 'Purchase');
            $this->fail('A debit must not increase debt without explicit permission.');
        } catch (ValidationException $exception) {
            $this->assertSame(['amount' => ['Insufficient wallet balance.']], $exception->errors());
        }

        $this->assertSame(-200000, $customer->wallet()->firstOrFail()->balance);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_mellat_callback_mismatch_fails_without_crediting_wallet(): void
    {
        $this->enableAdminTopUpSms();
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, 'شارژ کیف پول توسط مشتری')->refresh();

        $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
            'RefId' => 'WRONG-'.$payment->authority,
            'ResCode' => '0',
            'SaleOrderId' => $payment->id,
            'SaleReferenceId' => '127926981246',
        ])->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => Payment::STATUS_FAILED,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        Queue::assertNotPushed(SendAdminOperationalSms::class);
        $this->assertSame(0, $customer->wallet()->firstOrFail()->balance);
    }

    public function test_wallet_top_up_converts_toman_amount_to_rials(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => 300000,
                'gateway' => 'mellat',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');

        $this->assertDatabaseHas('payments', [
            'customer_id' => $customer->id,
            'provider' => 'mellat',
            'status' => Payment::STATUS_PENDING,
            'amount' => 3000000,
            'currency' => 'IRR',
        ]);
    }

    public function test_customer_can_view_successful_payment_receipt_from_wallet_and_receipts_tab(): void
    {
        $customer = Customer::factory()->create();
        AppSetting::setValue(AppSetting::COMPANY_NAME, 'شرکت زیرساخت ابری آویاتو', 'string', 'company');
        AppSetting::setValue(AppSetting::COMPANY_NATIONAL_ID, '14001234567', 'string', 'company');
        AppSetting::setValue(AppSetting::COMPANY_PHONE, '02112345678', 'string', 'company');
        AppSetting::setValue(AppSetting::COMPANY_ADDRESS, 'تهران، خیابان نمونه، پلاک ۱', 'string', 'company');
        $wallet = $customer->wallet()->firstOrFail();
        $paidAt = CarbonImmutable::parse('2026-08-08 10:30:00', 'Asia/Tehran');
        $payment = Payment::create([
            'customer_id' => $customer->id,
            'wallet_id' => $wallet->id,
            'provider' => 'mellat',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_SUCCESSFUL,
            'amount' => 3000000,
            'currency' => 'IRR',
            'authority' => 'RECEIPT-AUTH-1',
            'provider_reference' => 'RECEIPT-REF-1',
            'description' => 'شارژ کیف پول',
            'paid_at' => $paidAt,
        ]);
        WalletTransaction::create([
            'customer_id' => $customer->id,
            'wallet_id' => $wallet->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => $payment->amount,
            'balance_before' => 0,
            'balance_after' => $payment->amount,
            'description' => 'شارژ کیف پول از طریق بانک ملت',
            'reference_type' => $payment->getMorphClass(),
            'reference_id' => $payment->id,
            'metadata' => ['category' => 'wallet_top_up'],
        ]);

        $pendingPayment = Payment::create([
            'customer_id' => $customer->id,
            'wallet_id' => $wallet->id,
            'provider' => 'mellat',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_PENDING,
            'amount' => 1000000,
            'currency' => 'IRR',
            'authority' => 'PENDING-AUTH-1',
        ]);
        $nonTopUpPayment = Payment::create([
            'customer_id' => $customer->id,
            'wallet_id' => $wallet->id,
            'provider' => 'mellat',
            'type' => 'refund',
            'status' => Payment::STATUS_SUCCESSFUL,
            'amount' => 1000000,
            'currency' => 'IRR',
            'authority' => 'REFUND-AUTH-1',
            'paid_at' => $paidAt,
        ]);

        $this->actingAs($customer, 'customer');

        $this->get($this->customerBaseUrl.'/invoices?tab=receipts')
            ->assertOk()
            ->assertSee('رسیدهای پرداخت')
            ->assertSee($payment->receiptNumber())
            ->assertSee('۳۰۰,۰۰۰ تومان')
            ->assertSee('بانک ملت')
            ->assertDontSee($pendingPayment->receiptNumber())
            ->assertDontSee($nonTopUpPayment->receiptNumber());

        $this->get($this->customerBaseUrl.'/payments/'.$payment->id.'/receipt')
            ->assertOk()
            ->assertSee($payment->receiptNumber())
            ->assertSee('۳۰۰,۰۰۰ تومان')
            ->assertSee('RECEIPT-REF-1')
            ->assertSee('RECEIPT-AUTH-1')
            ->assertSee('چاپ یا ذخیره PDF')
            ->assertSee('شرکت زیرساخت ابری آویاتو')
            ->assertSee('14001234567')
            ->assertSee('مشخصات دارنده کیف پول')
            ->assertSee('جمع مبلغ پرداخت‌شده')
            ->assertSee(Jalali::format($paidAt));

        $this->get($this->customerBaseUrl.'/wallet?tab=transactions')
            ->assertOk()
            ->assertSee('مشاهده رسید پرداخت')
            ->assertSee('/payments/'.$payment->id.'/receipt', false);

        $this->get($this->customerBaseUrl.'/payments/'.$pendingPayment->id.'/receipt')->assertNotFound();
        $this->get($this->customerBaseUrl.'/payments/'.$nonTopUpPayment->id.'/receipt')->assertNotFound();
    }

    public function test_financial_member_can_view_owner_receipt_but_unrelated_customer_cannot(): void
    {
        $owner = Customer::factory()->create();
        $billingMember = Customer::factory()->create();
        $unrelatedCustomer = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $billingMember->id,
            'role' => ProjectMember::ROLE_BILLING,
        ]);
        $payment = Payment::create([
            'customer_id' => $owner->id,
            'wallet_id' => $owner->wallet()->firstOrFail()->id,
            'provider' => 'zibal',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_SUCCESSFUL,
            'amount' => 2500000,
            'currency' => 'IRT',
            'authority' => 'ZIBAL-TRACK-1',
            'provider_reference' => 'ZIBAL-REF-1',
            'paid_at' => now(),
        ]);

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/payments/'.$payment->id.'/receipt')
            ->assertOk()
            ->assertSee('۲,۵۰۰,۰۰۰ تومان')
            ->assertSee('ZIBAL-REF-1');

        $this->actingAs($unrelatedCustomer, 'customer')
            ->get($this->customerBaseUrl.'/payments/'.$payment->id.'/receipt')
            ->assertNotFound();
    }

    public function test_billing_workspace_member_can_top_up_owner_wallet(): void
    {
        $owner = Customer::factory()->create();
        $billingMember = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $billingMember->id,
            'role' => ProjectMember::ROLE_BILLING,
        ]);
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertSee('پرداخت و افزایش موجودی')
            ->assertDontSee('فقط مالک فضای کاری می‌تواند موجودی این کیف پول را افزایش دهد.');

        $this->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => 300000,
                'gateway' => 'mellat',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');

        $this->assertDatabaseHas('payments', [
            'id' => 1,
            'customer_id' => $owner->id,
            'amount' => 3000000,
            'status' => Payment::STATUS_PENDING,
        ]);

        $this->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/wallet/payments/1/gateway')
            ->assertOk()
            ->assertSee('Mellat');

        $this->post($this->customerBaseUrl.'/wallet/payments/1/callback', [
            'RefId' => 'REF-1',
            'ResCode' => '0',
            'SaleOrderId' => 1,
            'SaleReferenceId' => '127926981246',
        ])->assertRedirect($this->customerBaseUrl.'/wallet?payment_id=1');

        $this->assertSame(3000000, $owner->wallet()->firstOrFail()->balance);
        $this->assertSame(0, $billingMember->wallet()->firstOrFail()->balance);
    }

    public function test_workspace_admin_can_see_owner_finances_and_full_workspace_cost_with_limited_vm_scope(): void
    {
        $owner = Customer::factory()->create();
        $admin = Customer::factory()->create();
        $member = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $admin->id,
            'role' => ProjectMember::ROLE_ADMIN,
            'vm_access_scope' => ProjectMember::VM_ACCESS_SPECIFIC,
        ]);
        $project->members()->create([
            'customer_id' => $member->id,
            'role' => ProjectMember::ROLE_MEMBER,
        ]);
        $bundle = VmBundle::create([
            'name' => 'Workspace billing',
            'slug' => 'workspace-billing',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'is_active' => true,
        ]);
        VirtualMachine::create([
            'customer_id' => $owner->id,
            'project_id' => $project->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'restricted-vm',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now(),
        ]);
        $owner->wallet()->update(['balance' => 2500000]);
        $ownerBalance = app(WalletService::class)->format(2500000);

        $this->actingAs($admin, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/dashboard')
            ->assertOk()
            ->assertSee('هزینه و صورتحساب')
            ->assertSee('موجودی قابل استفاده')
            ->assertSee($ownerBalance)
            ->assertSee('/wallet', false)
            ->assertViewHas('dashboardStats', fn (array $stats): bool => $stats['monthly_spend'] === 730000)
            ->assertDontSee('restricted-vm');

        $this->get($this->customerBaseUrl.'/wallet')
            ->assertOk()
            ->assertSee($ownerBalance)
            ->assertViewHas('canTopUp', true);
        $this->get($this->customerBaseUrl.'/invoices')->assertOk();

        $this->actingAs($member, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/wallet')->assertNotFound();
        $this->get($this->customerBaseUrl.'/dashboard')
            ->assertOk()
            ->assertDontSee('هزینه و صورتحساب');
    }

    public function test_workspace_admin_can_top_up_owner_wallet(): void
    {
        $owner = Customer::factory()->create();
        $admin = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $admin->id,
            'role' => ProjectMember::ROLE_ADMIN,
        ]);
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($admin, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => 300000,
                'gateway' => 'mellat',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');

        $this->assertDatabaseHas('payments', [
            'id' => 1,
            'customer_id' => $owner->id,
            'amount' => 3000000,
            'status' => Payment::STATUS_PENDING,
        ]);
        $this->assertSame(0, $admin->wallet()->firstOrFail()->balance);
    }

    public function test_billing_workspace_member_can_open_dashboard_without_vm_access(): void
    {
        $owner = Customer::factory()->create();
        $billingMember = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $billingMember->id,
            'role' => ProjectMember::ROLE_BILLING,
        ]);
        $owner->wallet()->update(['balance' => 2500000]);

        VirtualMachine::create([
            'customer_id' => $owner->id,
            'project_id' => $project->id,
            'name' => 'owner-financial-vm',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        WalletTransaction::create([
            'customer_id' => $owner->id,
            'wallet_id' => $owner->wallet->id,
            'amount' => 1000000,
            'balance_before' => 1500000,
            'balance_after' => 2500000,
            'type' => WalletTransaction::TYPE_CREDIT,
            'description' => 'Owner wallet credit',
            'metadata' => ['project_id' => $project->id],
        ]);

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/dashboard')
            ->assertOk()
            ->assertSee('نمای مالی فضای کاری')
            ->assertDontSee('مصرف ثبت‌نشده')
            ->assertDontSee('Owner wallet credit')
            ->assertDontSee('owner-financial-vm')
            ->assertDontSee(route('customer.servers.index', [], false))
            ->assertDontSee(route('customer.backups.index', [], false))
            ->assertDontSee(route('customer.monitoring.index', [], false));
    }

    public function test_billing_member_sees_shared_monthly_estimate_without_vm_details(): void
    {
        $owner = Customer::factory()->create();
        $billingMember = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $otherProject = $owner->ownedProjects()->create(['name' => 'Second workspace']);
        $project->members()->create([
            'customer_id' => $billingMember->id,
            'role' => ProjectMember::ROLE_BILLING,
        ]);
        $bundle = VmBundle::create([
            'name' => 'Wallet estimate',
            'slug' => 'wallet-estimate',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'is_active' => true,
        ]);

        foreach ([$project, $otherProject] as $workspace) {
            VirtualMachine::create([
                'customer_id' => $owner->id,
                'project_id' => $workspace->id,
                'vm_bundle_id' => $bundle->id,
                'name' => 'private-server-'.$workspace->id,
                'cpu_cores' => 2,
                'ram_gb' => 4,
                'disk_gb' => 40,
                'ip_count' => 1,
                'status' => VirtualMachine::STATUS_RUNNING,
                'provisioning_status' => VirtualMachine::PROVISION_READY,
                'last_billed_at' => now(),
            ]);
        }

        $owner->wallet()->update(['balance' => 500000]);

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/wallet')
            ->assertOk()
            ->assertViewHas('projectMonthlyEstimate', 800000)
            ->assertViewHas('monthlyEstimate', 1500000)
            ->assertViewHas('suggestedTopUp', 1000000)
            ->assertViewHas('suggestedTopUpToman', 100000)
            ->assertDontSee('private-server-'.$project->id)
            ->assertDontSee('private-server-'.$otherProject->id);

        $this->get($this->customerBaseUrl.'/dashboard')
            ->assertOk()
            ->assertViewHas('dashboardStats', fn (array $stats): bool => $stats['monthly_spend'] === 730000)
            ->assertDontSee('private-server-'.$project->id)
            ->assertDontSee('private-server-'.$otherProject->id);
    }

    public function test_billing_workspace_member_is_redirected_from_vm_sections(): void
    {
        $owner = Customer::factory()->create();
        $billingMember = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        $project->members()->create([
            'customer_id' => $billingMember->id,
            'role' => ProjectMember::ROLE_BILLING,
        ]);
        $owner->wallet()->update(['balance' => 1000000]);

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/servers')
            ->assertRedirect($this->customerBaseUrl.'/dashboard')
            ->assertSessionHas('error', 'این بخش برای نقش مالی در دسترس نیست. شما به داشبورد و کیف پول دسترسی دارید.');

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/backups')
            ->assertRedirect($this->customerBaseUrl.'/dashboard');

        $this->actingAs($billingMember, 'customer')
            ->withSession([ProjectAccessService::SESSION_KEY => $project->id])
            ->get($this->customerBaseUrl.'/monitoring')
            ->assertRedirect($this->customerBaseUrl.'/dashboard');
    }

    public function test_wallet_top_up_normalizes_persian_digits_and_separators(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => '۱٬۲۵۰٬۰۰۰',
                'gateway' => 'mellat',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');

        $this->assertDatabaseHas('payments', [
            'customer_id' => $customer->id,
            'amount' => 12500000,
        ]);
    }

    public function test_private_wallet_account_gets_small_preset_and_hesabro_only(): void
    {
        config(['payments.wallet_test_email' => 'aut0run2011@gmail.com', 'payments.public_gateways' => 'mellat']);
        $customer = Customer::factory()->create(['email' => 'aut0run2011@gmail.com']);
        $this->enableMellatGateway();
        $this->enableHesabroGateway();
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response([
            'amount' => $request['amount'],
            'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/private-test',
        ]));

        $this->actingAs($customer, 'customer')->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('minimumTopUpToman', 1000)
            ->assertViewHas('topUpPresets', fn ($presets) => in_array(1000, $presets, true) && in_array(250000, $presets, true))
            ->assertViewHas('availablePaymentGateways', fn ($gateways) => array_keys($gateways) === ['hesabro']);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 1000, 'gateway' => 'mellat',
        ])->assertSessionHasErrors('gateway');
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 999, 'gateway' => 'hesabro',
        ])->assertSessionHasErrors('amount_toman');
        $this->assertDatabaseCount('payments', 0);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 1000, 'gateway' => 'hesabro',
        ])->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');
        $this->assertDatabaseHas('payments', ['customer_id' => $customer->id, 'amount' => 10000, 'provider' => 'hesabro']);
    }

    public function test_other_customers_keep_normal_minimum_and_cannot_use_private_gateway(): void
    {
        config(['payments.wallet_test_email' => 'aut0run2011@gmail.com', 'payments.public_gateways' => 'mellat']);
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->enableHesabroGateway();
        $this->actingAs($customer, 'customer')->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('minimumTopUpToman', 250000)
            ->assertViewHas('topUpPresets', fn ($presets) => ! in_array(1000, $presets, true))
            ->assertViewHas('availablePaymentGateways', fn ($gateways) => array_keys($gateways) === ['mellat']);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 1000, 'gateway' => 'mellat',
        ])->assertSessionHasErrors('amount_toman');
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 250000, 'gateway' => 'hesabro',
        ])->assertSessionHasErrors('gateway');
        $this->assertDatabaseCount('payments', 0);

        $this->expectException(ValidationException::class);
        app(PaymentService::class)->createTopUp($customer, 2500000, provider: 'hesabro');
    }

    public function test_wallet_uses_configured_minimum_for_display_and_payment_validation(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        AppSetting::setValue(AppSetting::WALLET_MINIMUM_TOP_UP_TOMAN, 500000, 'integer', 'billing');

        $this->actingAs($customer, 'customer')->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()->assertViewHas('minimumTopUpToman', 500000)
            ->assertSee('حداقل ۵۰۰,۰۰۰')
            ->assertViewHas('topUpPresets', fn ($presets) => in_array(500000, $presets, true));
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 499999, 'gateway' => 'mellat',
        ])->assertSessionHasErrors('amount_toman');
        $this->assertDatabaseCount('payments', 0);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 500000, 'gateway' => 'mellat',
        ])->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');
        $this->assertDatabaseHas('payments', ['customer_id' => $customer->id, 'amount' => 5000000]);
    }

    public function test_legacy_low_minimum_cannot_allow_top_ups_below_250000_toman(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        AppSetting::setValue(AppSetting::WALLET_MINIMUM_TOP_UP_TOMAN, 10000, 'integer', 'billing');

        $this->actingAs($customer, 'customer')->get($this->customerBaseUrl.'/wallet?topup=1')
            ->assertOk()
            ->assertViewHas('selectedTab', 'top-up')
            ->assertViewHas('minimumTopUpToman', 250000)
            ->assertSee('حداقل ۲۵۰,۰۰۰')
            ->assertViewHas('topUpPresets', fn ($presets) => min($presets) === 250000);

        foreach ([10000, 249999, '۲۴۹٬۹۹۹'] as $amount) {
            $this->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => $amount, 'gateway' => 'mellat',
            ])->assertSessionHasErrors('amount_toman');
        }
        $this->assertDatabaseCount('payments', 0);

        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => '۲۵۰٬۰۰۰', 'gateway' => 'mellat',
        ])->assertRedirect($this->customerBaseUrl.'/wallet/payments/1/gateway');
        $this->assertDatabaseHas('payments', ['customer_id' => $customer->id, 'amount' => 2500000]);
    }

    public function test_wallet_top_up_rejects_amount_below_minimum(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($customer, 'customer')
            ->from($this->customerBaseUrl.'/wallet')
            ->post($this->customerBaseUrl.'/wallet/top-ups', [
                'amount_toman' => 249999,
                'gateway' => 'mellat',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet')
            ->assertSessionHasErrors('amount_toman');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_wallet_page_shows_requested_mellat_top_up_presets(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();

        $this->actingAs($customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertSee('۲۵۰,۰۰۰')
            ->assertSee('۵۰۰,۰۰۰')
            ->assertSee('۱,۰۰۰,۰۰۰')
            ->assertSee('۲,۵۰۰,۰۰۰')
            // ->assertSee('تمام مبلغ‌ها به تومان است')
            ->assertSee('مبلغ دلخواه خود را وارد کنید')
            ->assertSee('پرداخت و افزایش موجودی')
            ->assertSee('type="hidden" name="gateway" value="mellat"', false);
    }

    public function test_last_top_up_preset_matches_active_workspace_monthly_usage_only_when_it_has_servers(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $this->enableMellatGateway();

        $this->actingAs($customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('recommendedTopUpToman', null)
            ->assertDontSee('>برآورد ماهانه</span>', false);

        $bundle = VmBundle::create([
            'name' => 'Monthly recommendation',
            'slug' => 'monthly-recommendation',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 3000000,
            'is_active' => true,
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'project_id' => $project->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'monthly-recommendation-server',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now(),
        ]);

        $this->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('recommendedTopUpToman', 300000)
            ->assertViewHas('topUpPresets', [250000, 500000, 1000000, 300000])
            ->assertSee('برآورد ماهانه')
            ->assertSee('۳۰۰,۰۰۰');

        AppSetting::setValue(AppSetting::TAX_RATE_PERCENTAGE, 10.5, 'float', 'billing');
        AppSetting::setValue(AppSetting::TAX_ENABLED, true, 'boolean', 'billing');

        $this->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('recommendedTopUpToman', 300000);

        $vm->update(['tax_exempt' => false]);

        $this->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertViewHas('projectMonthlyEstimate', 3400000)
            ->assertViewHas('recommendedTopUpToman', 340000)
            ->assertViewHas('topUpPresets', [250000, 500000, 1000000, 340000])
            ->assertSee('برآورد ماهانه')
            ->assertSee('۳۴۰,۰۰۰');
    }

    public function test_wallet_page_shows_gateway_selector_when_multiple_gateways_are_available(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->enableHesabroGateway();

        $this->actingAs($customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?tab=top-up')
            ->assertOk()
            ->assertSee('درگاه پرداخت را انتخاب کنید')
            ->assertSee('بانک ملت')
            ->assertSee('حسابرو');
    }

    public function test_hesabro_uses_verified_company_national_id_before_billing_effective_date(): void
    {
        $customer = Customer::factory()->create(['phone' => null]);
        $this->enableHesabroGateway();
        $request = CorporateRequest::create([
            'customer_id' => $customer->id, 'national_id' => '00123456789',
            'status' => 'approved', 'company' => [], 'registry_result' => [], 'looked_up_at' => now(),
        ]);
        CorporateProfile::create([
            'customer_id' => $customer->id, 'corporate_request_id' => $request->id,
            'national_id' => '00123456789', 'company' => [], 'approved_at' => now(),
            'billing_effective_at' => now()->addMonth(),
        ]);
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response([
            'amount' => $request['amount'], 'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/company',
        ]));
        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'hesabro');
        $this->assertSame('00123456789', $payment->gateway_payload['username']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '?username=00123456789'));
    }

    public function test_hesabro_uses_phone_for_unapproved_corporate_application(): void
    {
        $customer = Customer::factory()->create(['phone' => '09123456789']);
        $this->enableHesabroGateway();
        CorporateRequest::create([
            'customer_id' => $customer->id, 'national_id' => '00123456789',
            'status' => 'pending', 'company' => [], 'registry_result' => [], 'looked_up_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response([
            'amount' => $request['amount'], 'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/personal',
        ]));
        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'hesabro');
        $this->assertSame('09123456789', $payment->gateway_payload['username']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '?username=09123456789'));
    }

    public function test_multiple_private_wallet_accounts_have_identical_access(): void
    {
        config(['payments.wallet_test_email' => 'aut0run2011@gmail.com, ali.zahedi.7953@gmail.com', 'payments.public_gateways' => 'mellat']);
        $this->enableMellatGateway();
        $this->enableHesabroGateway();
        foreach (['aut0run2011@gmail.com', 'ali.zahedi.7953@gmail.com'] as $email) {
            $customer = Customer::factory()->create(['email' => $email]);
            $this->actingAs($customer, 'customer')->get($this->customerBaseUrl.'/wallet?tab=top-up')
                ->assertOk()->assertViewHas('minimumTopUpToman', 1000)
                ->assertViewHas('topUpPresets', fn ($presets) => in_array(1000, $presets, true))
                ->assertViewHas('availablePaymentGateways', fn ($gateways) => array_keys($gateways) === ['hesabro']);
        }
        $this->assertFalse((new Customer(['email' => 'someone@example.com']))->isWalletTestCustomer());
    }

    public function test_customer_can_choose_hesabro_and_receive_payment_link(): void
    {
        $customer = Customer::factory()->create(['phone' => '09123456789']);
        $this->enableHesabroGateway();

        Http::fake(fn ($request) => Http::response([
            'amount' => 1000000,
            'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/token/123456',
        ]));

        $payment = app(PaymentService::class)->createTopUp(
            $customer,
            1000000,
            'شارژ کیف پول توسط مشتری',
            'hesabro',
        );

        $this->assertSame('hesabro', $payment->provider);
        $this->assertSame('09123456789', $payment->gateway_payload['username']);
        $this->assertSame('https://payments.example/pay/token/123456', $payment->gateway_payload['redirect_url']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.hesabro.ir/@sabz-co/payment-service/wallet/user-charge?username=09123456789'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:client-secret'))
            && $request->hasHeader('Idempotency-Key', 'hesabro-charge-'.$payment->authority)
            && $request['amount'] === 1000000
            && str_contains($request['callback_url'], '/wallet/payments/1/callback?')
            && str_contains($request['callback_url'], 'signature='));
    }

    public function test_customer_can_complete_zibal_top_up_flow_once(): void
    {
        $customer = Customer::factory()->create();
        $this->enableZibalGateway();

        Http::fake(function ($request) {
            if ($request->url() === 'https://gateway.zibal.ir/v1/request') {
                return Http::response([
                    'result' => 100,
                    'trackId' => 987654,
                    'message' => 'success',
                ]);
            }

            return Http::response([
                'result' => 100,
                'status' => 1,
                'amount' => 1000000,
                'orderId' => '1',
                'refNumber' => 'ZIBAL-REF-1',
                'cardNumber' => '6037********1234',
            ]);
        });

        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, 'شارژ کیف پول توسط مشتری', 'zibal')->refresh();

        $this->assertSame('987654', $payment->authority);
        $this->assertSame('https://gateway.zibal.ir/start/987654', $payment->gateway_payload['redirect_url']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://gateway.zibal.ir/v1/request'
            && $request['merchant'] === 'zibal-test-merchant'
            && $request['amount'] === 1000000
            && str_ends_with($request['callbackUrl'], '/wallet/payments/1/callback')
            && $request['orderId'] === '1');

        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
                'trackId' => '987654',
                'success' => '1',
                'status' => '2',
                'orderId' => '1',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        $payment->refresh();
        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->status);
        $this->assertSame('ZIBAL-REF-1', $payment->provider_reference);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(1000000, $customer->wallet()->firstOrFail()->balance);
        Http::assertSentCount(2);

        $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
            'trackId' => '987654',
            'success' => '1',
            'status' => '2',
            'orderId' => '1',
        ])->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        Http::assertSentCount(2);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_zibal_callback_mismatch_fails_without_crediting_wallet(): void
    {
        $customer = Customer::factory()->create();
        $this->enableZibalGateway();

        Http::fake([
            'https://gateway.zibal.ir/v1/request' => Http::response([
                'result' => 100,
                'trackId' => 987654,
            ]),
            'https://gateway.zibal.ir/v1/verify' => Http::response([
                'result' => 100,
                'amount' => 1000000,
                'refNumber' => 'ZIBAL-REF-1',
            ]),
        ]);

        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'zibal')->refresh();

        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
                'trackId' => 'wrong-track-id',
                'success' => '1',
                'status' => '2',
                'orderId' => (string) $payment->id,
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => Payment::STATUS_FAILED,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        Http::assertSentCount(1);
    }

    public function test_zibal_verify_rejects_amount_mismatch(): void
    {
        $customer = Customer::factory()->create();
        $this->enableZibalGateway();

        Http::fake([
            'https://gateway.zibal.ir/v1/request' => Http::response([
                'result' => 100,
                'trackId' => 987654,
            ]),
            'https://gateway.zibal.ir/v1/verify' => Http::response([
                'result' => 100,
                'amount' => 900000,
                'orderId' => '1',
                'refNumber' => 'ZIBAL-REF-1',
            ]),
        ]);

        $payment = app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'zibal')->refresh();

        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
                'trackId' => '987654',
                'success' => '1',
                'status' => '2',
                'orderId' => '1',
            ])
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => Payment::STATUS_FAILED,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_hesabro_charge_rejects_mismatched_response(): void
    {
        $customer = Customer::factory()->create(['phone' => '09123456789']);
        $this->enableHesabroGateway();

        Http::fake(fn ($request) => Http::response([
            'amount' => 900000,
            'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/token/123456',
        ]));

        try {
            app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'hesabro');
            $this->fail('The mismatched Hesabro charge response should be rejected.');
        } catch (HesabroPaymentException $exception) {
            $this->assertStringContainsString('همخوانی ندارد', $exception->getMessage());
        }

        $this->assertDatabaseHas('payments', [
            'customer_id' => $customer->id,
            'provider' => 'hesabro',
            'status' => Payment::STATUS_FAILED,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_hesabro_rejects_http_error_even_with_a_valid_looking_charge_body(): void
    {
        $customer = Customer::factory()->create(['phone' => '09123456789']);
        $this->enableHesabroGateway();
        Http::fake(fn ($request) => Http::response([
            'amount' => 1000000,
            'callback_url' => $request['callback_url'],
            'go_to_ipg_url' => 'https://payments.example/pay/token/123456',
        ], 500));
        $this->expectException(HesabroPaymentException::class);
        app(PaymentService::class)->createTopUp($customer, 1000000, provider: 'hesabro');
    }

    private function pendingHesabroPayment(): Payment
    {
        $customer = Customer::factory()->create();
        $this->enableHesabroGateway();

        return Payment::create([
            'customer_id' => $customer->id,
            'wallet_id' => app(WalletService::class)->walletFor($customer)->id,
            'provider' => 'hesabro',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_PENDING,
            'amount' => 1000000,
            'currency' => 'IRR',
            'authority' => '987',
            'gateway_payload' => ['order_id' => '987'],
        ]);
    }

    private function signedHesabroCallback(Payment $payment): string
    {
        return $this->customerBaseUrl.URL::temporarySignedRoute(
            'customer.wallet.payments.callback', now()->addDay(), ['payment' => $payment->id], absolute: false,
        );
    }

    public function test_hesabro_signed_success_callback_credits_wallet_once_and_shows_success(): void
    {
        $payment = $this->pendingHesabroPayment();
        $url = $this->signedHesabroCallback($payment).'&order_id=1573&model_id=1573&success=1';
        $this->get($url)->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);
        $payment->refresh();
        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->status);
        $this->assertSame('1573', $payment->gateway_payload['callback']['order_id']);
        $this->assertCount(1, $payment->gateway_payload['callbacks']);
        $this->get($url)->assertRedirect();
        $this->assertCount(2, $payment->fresh()->gateway_payload['callbacks']);
        $this->get(str_replace('success=1', 'success=0', $url))->assertRedirect();
        app(PaymentService::class)->failTopUp($payment, ['late_failure' => true]);
        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(1000000, $payment->customer->wallet()->firstOrFail()->balance);
        $this->actingAs($payment->customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertOk()->assertSee('پرداخت با موفقیت تایید شد و کیف پول شما شارژ شد.');
    }

    public function test_hesabro_rejects_unsigned_tampered_expired_and_malformed_callbacks(): void
    {
        $payment = $this->pendingHesabroPayment();
        $path = $this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback';
        $this->get($path.'?order_id=1573&model_id=1573&success=1')->assertForbidden();
        $url = $this->signedHesabroCallback($payment);
        $this->get(str_replace('/'.$payment->id.'/callback', '/999/callback', $url))->assertNotFound();
        $this->get($url.'&unexpected=1&order_id=1573&model_id=1573&success=1')->assertForbidden();
        $this->getJson($url.'&order_id[]=1573&model_id=1573&success=1')->assertForbidden();
        $this->getJson($url)->assertUnprocessable();
        $this->travel(25)->hours();
        $this->get($url.'&order_id=1573&model_id=1573&success=1')->assertForbidden();
        $this->assertSame(['order_id' => '987'], $payment->fresh()->gateway_payload);
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_hesabro_binds_signature_to_payment_and_checks_stored_provider_identifiers(): void
    {
        $payment = $this->pendingHesabroPayment();
        $other = $payment->replicate();
        $other->authority = 'OTHER';
        $other->save();
        $url = $this->signedHesabroCallback($payment);
        $this->get(str_replace('/'.$payment->id.'/callback', '/'.$other->id.'/callback', $url).'&order_id=1573&model_id=1573&success=1')
            ->assertForbidden();
        $payment->forceFill(['gateway_payload' => ['provider_order_id' => '1573', 'provider_model_id' => '1573']])->save();
        $this->postJson($url, ['order_id' => '999', 'model_id' => '1573', 'success' => '1'])->assertForbidden();
        $this->postJson($url, ['order_id' => '1573', 'model_id' => '1573', 'success' => '1'])->assertRedirect();
        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_hesabro_unsuccessful_return_redirects_to_portal_with_error(): void
    {
        $payment = $this->pendingHesabroPayment();
        $this->get($this->signedHesabroCallback($payment).'&order_id=1573&model_id=1573&success=0')
            ->assertRedirect($this->customerBaseUrl.'/wallet?payment_id='.$payment->id);
        $this->assertSame(Payment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->actingAs($payment->customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertOk()->assertSee('پرداخت تایید نشد و مبلغی به کیف پول اضافه نشد.');
    }

    public function test_wallet_page_shows_transactions_and_filters(): void
    {
        $customer = Customer::factory()->create();
        $wallets = app(WalletService::class);

        $wallets->credit($customer, 150000, 'شارژ اولیه');
        $wallets->charge($customer, 45000, 'کسر PAYG', metadata: [
            'category' => 'payg_usage',
            'vm_name' => 'vm-alpha',
            'period_start' => now()->subHour()->toIso8601String(),
            'period_end' => now()->toIso8601String(),
            'hours' => 1,
            'hourly_rate' => 45000,
        ]);

        $this->actingAs($customer, 'customer');

        $this->get($this->customerBaseUrl.'/wallet?tab=transactions')
            ->assertOk()
            ->assertSee('شارژ اولیه')
            ->assertSee('کسر PAYG');

        $this->get($this->customerBaseUrl.'/wallet?type=charge')
            ->assertOk()
            ->assertSee('کسر PAYG')
            ->assertDontSee('شارژ اولیه');
    }

    public function test_existing_exempt_vm_is_taxed_only_after_its_owners_corporate_billing_cutover(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'Asia/Tehran'));
        AppSetting::setValue(AppSetting::TAX_RATE_PERCENTAGE, 10, 'float', 'billing');
        $owner = Customer::factory()->create();
        $project = $owner->ensureDefaultProject();
        BillingIdentity::create([
            'customer_id' => $owner->id,
            'effective_at' => now()->subHour(),
            'identity' => ['type' => 'corporate', 'name' => 'Company'],
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $owner->id,
            'project_id' => $project->id,
            'name' => 'existing-vm',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'pricing_mode' => 'custom',
            'custom_monthly_price' => 730000,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'tax_exempt' => true,
            'last_billed_at' => now()->subHours(2),
        ]);

        $accrual = app(UsageBillingService::class)->accrueVm($vm);

        $this->assertSame(2100, $accrual->amount);
        $this->assertEquals([0, 10], array_column(array_column($accrual->segments, 'snapshot'), 'tax_rate'));
        $this->assertTrue($vm->fresh()->tax_exempt);
    }

    public function test_usage_charge_command_accrues_hourly_and_daily_settlement_charges_once(): void
    {
        CarbonImmutable::setTestNow('2026-06-15 12:00:00');

        $customer = Customer::factory()->create();
        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => 1000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'vm-billable',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now()->subHours(3),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        Artisan::call('billing:charge-usage');

        $vm->refresh();
        $this->assertDatabaseHas('usage_accruals', [
            'customer_id' => $customer->id,
            'resource_type' => 'virtual_machine',
            'resource_id' => $vm->id,
            'amount' => 3000,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(0, $customer->wallet()->firstOrFail()->balance);
        $this->assertSame(3000, app(UsageBillingService::class)->customerPendingUsage($customer));
        $this->assertTrue(app(WalletService::class)->isBelowNegativeThreshold($customer));
        $this->assertTrue($vm->last_billed_at->equalTo(now()));

        Artisan::call('billing:settle-usage', ['--date' => now()->toDateString()]);
        Artisan::call('billing:settle-usage', ['--date' => now()->toDateString()]);

        $transaction = $customer->walletTransactions()->firstOrFail();
        $this->assertSame(WalletTransaction::TYPE_CHARGE, $transaction->type);
        $this->assertSame(-3000, $transaction->amount);
        $this->assertSame(-3000, $customer->wallet()->firstOrFail()->balance);
        $this->assertSame('usage_settlement', $transaction->metadata['category']);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(0, app(UsageBillingService::class)->customerPendingUsage($customer));

        CarbonImmutable::setTestNow();
    }

    public function test_daily_settlement_batches_multiple_vms_in_one_project(): void
    {
        CarbonImmutable::setTestNow('2026-06-15 12:00:00');
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $bundle = VmBundle::create([
            'name' => 'Batch',
            'slug' => 'batch',
            'cpu_cores' => 1,
            'ram_gb' => 1,
            'disk_gb' => 20,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => 1000,
            'is_active' => true,
        ]);

        foreach (['batch-a', 'batch-b'] as $name) {
            VirtualMachine::create([
                'customer_id' => $customer->id,
                'project_id' => $project->id,
                'vm_bundle_id' => $bundle->id,
                'name' => $name,
                'cpu_cores' => 1,
                'ram_gb' => 1,
                'disk_gb' => 20,
                'ip_count' => 1,
                'status' => VirtualMachine::STATUS_RUNNING,
                'provisioning_status' => VirtualMachine::PROVISION_READY,
                'last_billed_at' => now()->subHour(),
            ]);
        }

        app(UsageBillingService::class)->accrueAllDueUsage();
        app(UsageBillingService::class)->settleDate(now());

        $this->assertDatabaseCount('usage_accruals', 2);
        $this->assertDatabaseCount('usage_settlements', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(-2000, $customer->wallet()->firstOrFail()->balance);

        CarbonImmutable::setTestNow();
    }

    public function test_monthly_invoice_uses_accrual_service_date_and_purges_invoiced_detail(): void
    {
        CarbonImmutable::setTestNow('2026-07-22 23:00:00');
        $customer = Customer::factory()->create();
        $bundle = VmBundle::create([
            'name' => 'Month End',
            'slug' => 'month-end',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => 1000,
            'is_active' => true,
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'project_id' => $customer->ensureDefaultProject()->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'month-end-vm',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now()->subHour(),
        ]);

        app(UsageBillingService::class)->accrueVm($vm);

        CarbonImmutable::setTestNow('2026-07-23 00:05:00');
        app(UsageBillingService::class)->settleDate('2026-07-22');
        $this->assertDatabaseHas('usage_accruals', [
            'customer_id' => $customer->id,
            'service_date' => '2026-07-22 00:00:00',
            'amount' => 1000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'customer_id' => $customer->id,
            'amount' => -1000,
        ]);

        CarbonImmutable::setTestNow('2026-07-25 10:00:00');
        [$periodStart, $periodEnd] = app(InvoiceService::class)->previousMonthPeriod();
        $this->assertSame('2026-06-22', $periodStart->toDateString());
        $this->assertSame('2026-07-22', $periodEnd->toDateString());
        $this->assertNotNull(DB::table('usage_accruals')->value('settled_at'));
        $invoice = app(InvoiceService::class)->generateForCustomer($customer, $periodStart, $periodEnd);

        $this->assertNotNull($invoice);
        $this->assertSame(1000, $invoice->total_amount);
        $this->assertSame('month-end-vm', $invoice->items()->firstOrFail()->label);
        $this->assertDatabaseCount('usage_accruals', 0);

        CarbonImmutable::setTestNow();
    }

    public function test_deleted_vm_is_not_counted_in_wallet_pending_usage(): void
    {
        CarbonImmutable::setTestNow('2026-06-15 12:00:00');

        $customer = Customer::factory()->create();
        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => 1000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'barooneh',
            'cpu_cores' => 4,
            'ram_gb' => 8,
            'disk_gb' => 75,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_DELETED,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now()->subHours(3),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $this->assertSame(0, app(UsageBillingService::class)->estimateVmUsage($vm)['amount']);
        $this->assertSame(0, app(UsageBillingService::class)->customerPendingUsage($customer));

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/wallet')
            ->assertOk()
            ->assertSee('۰ تومان')
            ->assertDontSee('300 تومان');

        CarbonImmutable::setTestNow();
    }

    public function test_usage_charge_command_skips_deleted_vm(): void
    {
        CarbonImmutable::setTestNow('2026-06-15 12:00:00');

        $customer = Customer::factory()->create();
        $bundle = VmBundle::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => 1000,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $lastBilledAt = now()->subHours(3);

        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'vm_bundle_id' => $bundle->id,
            'name' => 'deleted-vm',
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 80,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_DELETED,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => $lastBilledAt,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        Artisan::call('billing:charge-usage');

        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(0, $customer->wallet()->firstOrFail()->balance);
        $this->assertTrue($vm->refresh()->last_billed_at->equalTo($lastBilledAt));

        CarbonImmutable::setTestNow();
    }

    public function test_monthly_invoice_command_generates_per_vm_invoice(): void
    {
        CarbonImmutable::setTestNow('2026-07-03 10:00:00');

        $customer = Customer::factory()->create();
        $wallets = app(WalletService::class);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id,
            'name' => 'vm-invoice',
            'cpu_cores' => 4,
            'ram_gb' => 8,
            'disk_gb' => 120,
            'ip_count' => 1,
            'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);

        [$periodStart, $periodEnd] = app(InvoiceService::class)->previousMonthPeriod();
        $transaction = $wallets->charge($customer, 120000, 'کسر کارکرد PAYG برای VM vm-invoice', metadata: [
            'category' => 'payg_usage',
            'vm_id' => $vm->id,
            'vm_name' => $vm->name,
            'period_start' => $periodStart->copy()->addDay()->toIso8601String(),
            'period_end' => $periodStart->copy()->addDays(2)->toIso8601String(),
            'hours' => 24,
            'hourly_rate' => 5000,
            'resource_snapshot' => [
                'cpu_cores' => 4,
                'ram_gb' => 8,
                'disk_gb' => 120,
                'ip_count' => 1,
            ],
        ]);
        $transaction->forceFill([
            'created_at' => $periodStart->copy()->addDays(2),
            'updated_at' => $periodStart->copy()->addDays(2),
        ])->save();

        Artisan::call('billing:generate-monthly-invoices');
        Artisan::call('billing:generate-monthly-invoices');

        $invoice = Invoice::query()->where('customer_id', $customer->id)->first();

        $this->assertNotNull($invoice);
        $this->assertSame('INV-'.Jalali::format($periodStart, 'Ym').'-'.str_pad((string) $customer->id, 4, '0', STR_PAD_LEFT), $invoice->number);
        $this->assertSame(120000, $invoice->total_amount);
        $this->assertCount(1, $invoice->items);
        $this->assertSame('vm-invoice', $invoice->items->first()->label);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 1);

        $this->actingAs($customer, 'customer');
        $this->get($this->customerBaseUrl.'/invoices')
            ->assertOk()
            ->assertSee($invoice->number);
        $this->get($this->customerBaseUrl.'/invoices/'.$invoice->id)
            ->assertOk()
            ->assertSee('vm-invoice')
            ->assertSee($invoice->number);

        CarbonImmutable::setTestNow();
    }

    public function test_wallet_freezes_network_at_zero_then_stops_at_negative_threshold_and_recovers(): void
    {
        $customer = Customer::factory()->create();
        $server = ProxmoxServer::create([
            'name' => 'THR Proxmox', 'datacenter' => 'THR-1', 'host' => 'pve.local',
            'port' => 8006, 'realm' => 'pam', 'username' => 'root',
            'api_token_id' => 'root@pam!panel', 'api_token_secret' => 'secret',
            'is_active' => true, 'maintenance_mode' => false,
        ]);
        $bundle = VmBundle::create([
            'name' => 'Wallet threshold', 'slug' => 'wallet-threshold',
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40, 'ip_count' => 1,
            'monthly_price' => 730000, 'is_active' => true,
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'proxmox_server_id' => $server->id,
            'vm_bundle_id' => $bundle->id, 'vmid' => 101, 'name' => 'wallet-vm',
            'node' => 'pve1', 'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40,
            'ip_count' => 1, 'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now(),
        ]);
        $networks = $this->mock(WalletNetworkRestrictionService::class);
        $networks->shouldReceive('freeze')->twice();
        $networks->shouldReceive('restore')->once();
        $proxmox = $this->mock(ProxmoxService::class);
        $proxmox->shouldReceive('shutdownVm')->once()->andReturn(['task_id' => 'UPID:stop']);
        $proxmox->shouldReceive('waitForTask')->twice()->andReturn(['status' => 'stopped', 'exitstatus' => 'OK']);
        $proxmox->shouldReceive('waitForVmStopped')->once()->andReturn(['status' => 'stopped']);
        $proxmox->shouldReceive('startVm')->once()->andReturn(['task_id' => 'UPID:start']);
        $proxmox->shouldReceive('vmStatus')->once()->andReturn(['status' => 'running']);
        $restrictions = app(WalletRestrictionService::class);

        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
        $this->assertFalse((bool) data_get($vm->fresh()->wallet_restriction, 'wallet_stopped'));

        $customer->wallet()->update(['balance' => -73000]);
        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->fresh()->status);
        $this->assertTrue((bool) data_get($vm->fresh()->wallet_restriction, 'wallet_stopped'));

        $customer->wallet()->update(['balance' => 100000]);
        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
        $this->assertNull($vm->fresh()->wallet_restriction);
    }

    public function test_workspace_shutdown_override_uses_shared_owner_balance_and_custom_threshold(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $project->forceFill(['protection_overrides' => ['wallet_shutdown_percentage' => 20]])->save();
        $server = ProxmoxServer::create([
            'name' => 'THR Proxmox', 'datacenter' => 'THR-1', 'host' => 'pve.local',
            'port' => 8006, 'realm' => 'pam', 'username' => 'root',
            'api_token_id' => 'root@pam!panel', 'api_token_secret' => 'secret',
            'is_active' => true, 'maintenance_mode' => false,
        ]);
        $bundle = VmBundle::create([
            'name' => 'Wallet threshold', 'slug' => 'wallet-threshold',
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40, 'ip_count' => 1,
            'monthly_price' => 730000, 'is_active' => true,
        ]);
        $vm = VirtualMachine::create([
            'project_id' => $project->id, 'customer_id' => $customer->id, 'proxmox_server_id' => $server->id,
            'vm_bundle_id' => $bundle->id, 'vmid' => 101, 'name' => 'wallet-vm',
            'node' => 'pve1', 'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40,
            'ip_count' => 1, 'status' => VirtualMachine::STATUS_RUNNING,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'last_billed_at' => now(),
        ]);
        $networks = $this->mock(WalletNetworkRestrictionService::class);
        $networks->shouldReceive('freeze')->twice();
        $networks->shouldReceive('restore')->once();
        $proxmox = $this->mock(ProxmoxService::class);
        $proxmox->shouldReceive('shutdownVm')->once()->andReturn(['task_id' => 'UPID:stop']);
        $proxmox->shouldReceive('waitForTask')->twice()->andReturn(['status' => 'stopped', 'exitstatus' => 'OK']);
        $proxmox->shouldReceive('waitForVmStopped')->once()->andReturn(['status' => 'stopped']);
        $proxmox->shouldReceive('startVm')->once()->andReturn(['task_id' => 'UPID:start']);
        $proxmox->shouldReceive('vmStatus')->once()->andReturn(['status' => 'running']);
        $restrictions = app(WalletRestrictionService::class);

        $customer->wallet()->update(['balance' => -73000]);
        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
        $this->assertFalse((bool) data_get($vm->fresh()->wallet_restriction, 'wallet_stopped'));

        $customer->wallet()->update(['balance' => -146000]);
        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->fresh()->status);
        $this->assertTrue((bool) data_get($vm->fresh()->wallet_restriction, 'wallet_stopped'));

        $customer->wallet()->update(['balance' => 100000]);
        $restrictions->reconcile($customer);
        $this->assertSame(VirtualMachine::STATUS_RUNNING, $vm->fresh()->status);
        $this->assertNull($vm->fresh()->wallet_restriction);
    }

    public function test_disabling_wallet_protection_restores_network_without_starting_customer_stopped_vm(): void
    {
        $customer = Customer::factory()->create(['auto_suspend_vms' => false]);
        $server = ProxmoxServer::create([
            'name' => 'THR Proxmox', 'datacenter' => 'THR-1', 'host' => 'pve.local',
            'port' => 8006, 'realm' => 'pam', 'username' => 'root',
            'api_token_id' => 'root@pam!panel', 'api_token_secret' => 'secret',
            'is_active' => true, 'maintenance_mode' => false,
        ]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'proxmox_server_id' => $server->id,
            'vmid' => 102, 'name' => 'manually-stopped-vm', 'node' => 'pve1',
            'cpu_cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40, 'ip_count' => 1,
            'status' => VirtualMachine::STATUS_STOPPED,
            'provisioning_status' => VirtualMachine::PROVISION_READY,
            'wallet_restriction' => ['resume_on_funding' => false, 'wallet_stopped' => false, 'network_interfaces' => ['net0']],
        ]);
        $networks = $this->mock(WalletNetworkRestrictionService::class);
        $networks->shouldReceive('restore')->once();
        $networks->shouldNotReceive('freeze');
        $this->mock(ProxmoxService::class)->shouldNotReceive('startVm');

        app(WalletRestrictionService::class)->reconcile($customer);

        $this->assertSame(VirtualMachine::STATUS_STOPPED, $vm->fresh()->status);
        $this->assertNull($vm->fresh()->wallet_restriction);
    }

    public function test_top_up_failure_restores_selection_and_success_returns_to_the_original_task(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $this->actingAs($customer, 'customer');

        $this->get($this->customerBaseUrl.'/wallet?topup=1&return_to=create-server')
            ->assertOk()
            ->assertViewHas('returnAction', ['url' => '/servers/create', 'label' => 'ادامه ساخت سرور'])
            ->assertViewHas('topUpPresets', [250000, 500000, 1000000, 2500000]);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', [
            'amount_toman' => 500000, 'gateway' => 'mellat', 'project_id' => $project->id,
        ])->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $this->assertSame($project->id, data_get($payment->gateway_payload, '_aviato_wallet_journey.project_id'));
        $payment->update(['status' => Payment::STATUS_FAILED]);
        $this->withSession([
            'wallet.retry_codes.'.$payment->id => 'AVT-RETRY-FIXTURE',
            'wallet.top_up.'.$customer->id.'.'.$project->id.'.return_action' => null,
        ]);

        $this->get($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertOk()->assertSee('تلاش دوباره برای پرداخت');
        $this->get($this->customerBaseUrl.'/wallet?topup=1&retry='.$payment->id)
            ->assertOk()
            ->assertViewHas('selectedTab', 'top-up')
            ->assertViewHas('retryAmountToman', 500000)
            ->assertViewHas('retryGateway', 'mellat')
            ->assertViewHas('retryCode', 'AVT-RETRY-FIXTURE')
            ->assertSessionHas('wallet.top_up.'.$customer->id.'.'.$project->id.'.return_action', ['url' => '/servers/create', 'label' => 'ادامه ساخت سرور']);

        $payment->update(['status' => Payment::STATUS_SUCCESSFUL]);
        $this->get($this->customerBaseUrl.'/wallet?payment_id='.$payment->id)
            ->assertOk()->assertSee('ادامه ساخت سرور')->assertSee('مشاهده رسید پرداخت')
            ->assertDontSee('تلاش دوباره برای پرداخت')
            ->assertSessionMissing('wallet.retry_codes.'.$payment->id);
    }

    public function test_wallet_retry_and_return_actions_cannot_cross_customers_or_workspaces(): void
    {
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $this->actingAs($other, 'customer')
            ->post($this->customerBaseUrl.'/wallet/top-ups', ['amount_toman' => 500000, 'gateway' => 'mellat'])
            ->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $payment->update(['status' => Payment::STATUS_CANCELLED]);

        $this->actingAs($customer, 'customer')
            ->get($this->customerBaseUrl.'/wallet?topup=1&retry='.$payment->id)
            ->assertOk()->assertViewHas('retryAmountToman', null)->assertViewHas('paymentNotice', null);
        $this->get($this->customerBaseUrl.'/wallet?topup=1&return_to=https://example.com')
            ->assertOk()->assertViewHas('returnAction', null);
        $this->withHeaders(['referer' => 'https://example.com/servers/create'])
            ->get($this->customerBaseUrl.'/wallet?topup=1')
            ->assertOk()->assertViewHas('returnAction', null);

        $this->actingAs($other, 'customer');
        $anotherProject = $other->ownedProjects()->create(['name' => 'Separate workspace']);
        $anotherProject->members()->create(['customer_id' => $other->id, 'role' => ProjectMember::ROLE_OWNER]);
        $this->withSession([ProjectAccessService::SESSION_KEY => $anotherProject->id])
            ->get($this->customerBaseUrl.'/wallet?topup=1&retry='.$payment->id)
            ->assertOk()->assertViewHas('retryAmountToman', null)->assertViewHas('paymentNotice', null);
    }

    public function test_top_up_keeps_the_original_server_tab_as_the_return_destination(): void
    {
        $customer = Customer::factory()->create();
        $path = '/servers/'.(string) Str::uuid().'/upgrade';
        $this->actingAs($customer, 'customer')
            ->withHeaders(['referer' => $this->customerBaseUrl.$path])
            ->get($this->customerBaseUrl.'/wallet?topup=1')
            ->assertOk()
            ->assertViewHas('returnAction', ['url' => $path, 'label' => 'بازگشت به مدیریت سرور']);
    }

    public function test_wallet_retry_uses_an_available_gateway_when_the_previous_one_is_disabled(): void
    {
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $this->actingAs($customer, 'customer')
            ->post($this->customerBaseUrl.'/wallet/top-ups', ['amount_toman' => 500000, 'gateway' => 'mellat'])
            ->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $payment->update(['status' => Payment::STATUS_CANCELLED, 'provider' => 'disabled-gateway']);
        $this->get($this->customerBaseUrl.'/wallet?topup=1&retry='.$payment->id)
            ->assertOk()->assertViewHas('retryAmountToman', 500000)->assertViewHas('retryGateway', 'mellat');
    }

    public function test_wallet_alert_recovers_the_affected_workspace_after_login(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ownedProjects()->create(['name' => 'Affected workspace']);
        $project->members()->create(['customer_id' => $customer->id, 'role' => ProjectMember::ROLE_OWNER]);
        $customer->wallet()->update(['balance' => -3124800]);
        $url = $this->customerBaseUrl.'/wallet/recover/'.str_replace('-', '', $project->uuid);

        $this->get($url)->assertRedirect($this->customerBaseUrl.'/login')->assertSessionHas('url.intended', $url);
        $this->actingAs($customer, 'customer')->get($url)
            ->assertRedirect($this->customerBaseUrl.'/wallet?topup=1&restore=1')
            ->assertSessionHas(ProjectAccessService::SESSION_KEY, $project->id);
        $this->get($this->customerBaseUrl.'/wallet?topup=1&restore=1')
            ->assertViewHas('recoveryAmountToman', 312481);
    }

    public function test_verified_payment_survives_wallet_lock_and_can_be_reconciled_once_in_its_original_workspace(): void
    {
        $admin = $this->enableAdminTopUpSms();
        $owner = Customer::factory()->create();
        $default = $owner->ensureDefaultProject();
        $project = $owner->ownedProjects()->create(['name' => 'Payment workspace']);
        $project->members()->create(['customer_id' => $owner->id, 'role' => ProjectMember::ROLE_OWNER]);
        $this->enableMellatGateway();
        $this->fakeMellatClient();

        $this->actingAs($owner, 'customer')->withSession([ProjectAccessService::SESSION_KEY => $project->id]);
        $owner->wallet()->update(['is_locked' => true]);
        $this->from($this->customerBaseUrl.'/wallet?topup=1')
            ->post($this->customerBaseUrl.'/wallet/top-ups', ['amount_toman' => 500000, 'gateway' => 'mellat'])
            ->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('payments', 0);

        $owner->wallet()->update(['is_locked' => false]);
        $this->post($this->customerBaseUrl.'/wallet/top-ups', ['amount_toman' => 500000, 'gateway' => 'mellat']);
        $payment = Payment::firstOrFail();
        $resultUrl = $this->customerBaseUrl.'/wallet?payment_id='.$payment->id;
        $owner->wallet()->update(['is_locked' => true]);
        $this->post($this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/callback', [
            'RefId' => $payment->authority, 'ResCode' => '0', 'SaleOrderId' => $payment->id, 'SaleReferenceId' => '127926981246',
        ])->assertRedirect($resultUrl);
        $this->assertTrue($payment->fresh()->isPending());
        $this->assertDatabaseCount('wallet_transactions', 0);
        Queue::assertNotPushed(SendAdminOperationalSms::class);

        $this->withSession([ProjectAccessService::SESSION_KEY => $default->id])
            ->get($resultUrl)->assertOk()->assertSessionHas(ProjectAccessService::SESSION_KEY, $project->id)
            ->assertViewHas('paymentNotice.verified_credit_pending', true);
        $owner->wallet()->update(['is_locked' => false]);
        $reconcileUrl = $this->customerBaseUrl.'/wallet/payments/'.$payment->id.'/reconcile';
        $owner->billingSetting()->create(['top_up_bonus_percentage' => '10.25']);
        $this->post($reconcileUrl)->assertRedirect($resultUrl);
        $this->post($reconcileUrl)->assertRedirect($resultUrl);
        $this->assertTrue($payment->fresh()->isSuccessful());
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertSame(512_500, WalletTransaction::query()
            ->where('metadata->category', WalletTransaction::CATEGORY_TOP_UP_BONUS)->sole()->amount);
        Queue::assertPushed(SendAdminOperationalSms::class, 1);
        Queue::assertPushed(SendAdminOperationalSms::class, fn ($job) => $job->recipientId === $admin->id
            && $job->reference === (string) $payment->id);
        $this->get($resultUrl)->assertOk()->assertViewHas('paymentNotice.tone', 'success');
    }

    public function test_top_up_bonus_rounds_down_and_applies_only_to_new_successful_top_ups(): void
    {
        $customer = Customer::factory()->create();
        $payments = app(PaymentService::class);
        $newTopUp = fn () => Payment::create([
            'customer_id' => $customer->id,
            'wallet_id' => $customer->wallet->id,
            'provider' => 'dummy',
            'type' => Payment::TYPE_TOP_UP,
            'status' => Payment::STATUS_PENDING,
            'amount' => 999,
            'currency' => 'IRR',
        ]);

        $before = $newTopUp();
        $payments->completeTopUp($before);
        $settings = $customer->billingSetting()->create(['top_up_bonus_percentage' => '12.34']);
        $payments->completeTopUp($before);
        $payments->failTopUp($newTopUp());
        app(WalletService::class)->credit($customer, 999, 'Manual credit');
        $this->assertDatabaseCount('wallet_transactions', 2);

        $payments->completeTopUp($newTopUp());
        $bonus = WalletTransaction::query()->where('metadata->category', WalletTransaction::CATEGORY_TOP_UP_BONUS)->sole();
        $this->assertSame(123, $bonus->amount);

        $pending = $newTopUp();
        $settings->update(['top_up_bonus_percentage' => null]);
        $payments->completeTopUp($pending);
        $this->assertDatabaseCount('wallet_transactions', 5);
        $this->assertSame(4 * 999 + 123, $customer->wallet->fresh()->balance);
    }

    public function test_rolled_back_top_up_does_not_send_admin_sms(): void
    {
        $this->enableAdminTopUpSms();
        $customer = Customer::factory()->create();
        $this->enableMellatGateway();
        $this->fakeMellatClient();
        $payments = app(PaymentService::class);
        $payment = $payments->createTopUp($customer, 2500000);

        DB::beginTransaction();
        try {
            $payments->completeTopUp($payment, [
                'RefId' => $payment->authority, 'ResCode' => '0', 'SaleOrderId' => $payment->id, 'SaleReferenceId' => '127926981246',
            ]);
            $this->assertTrue($payment->fresh()->isSuccessful());
            Queue::assertNotPushed(SendAdminOperationalSms::class);
        } finally {
            DB::rollBack();
        }

        $this->assertTrue($payment->fresh()->isPending());
        Queue::assertNotPushed(SendAdminOperationalSms::class);
    }

    private function enableAdminTopUpSms(): User
    {
        Queue::fake();
        AppSetting::setValue(AppSetting::SMS_GATEWAY, 'kavenegar');
        AppSetting::setValue('notifications.templates', ['wallet_topup_admin' => ['sms_enabled' => true]], 'json');

        return User::factory()->create(['phone' => '09121234568', 'role' => 'custom', 'permissions' => ['billing.read']]);
    }

    private function enableMellatGateway(): void
    {
        AppSetting::setValue(AppSetting::PAYMENTS_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::DEFAULT_PAYMENT_GATEWAY, 'mellat', 'string', 'payment');
        AppSetting::setValue(AppSetting::MELLAT_PAYMENT_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::MELLAT_PAYMENT_MODE, 'test', 'string', 'payment');
        AppSetting::setValue(AppSetting::MELLAT_TERMINAL_ID, '1234', 'string', 'payment');
        AppSetting::setValue(AppSetting::MELLAT_USERNAME, 'merchant', 'string', 'payment');
        AppSetting::setValue(AppSetting::MELLAT_PASSWORD, 'secret', 'string', 'payment');
    }

    private function enableHesabroGateway(): void
    {
        AppSetting::setValue(AppSetting::PAYMENTS_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::DEFAULT_PAYMENT_GATEWAY, 'hesabro', 'string', 'payment');
        AppSetting::setValue(AppSetting::HESABRO_PAYMENT_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::HESABRO_CLIENT, 'sabz-co', 'string', 'payment');
        AppSetting::setValue(AppSetting::HESABRO_CLIENT_ID, 'client-id', 'string', 'payment');
        AppSetting::setValue(AppSetting::HESABRO_CLIENT_SECRET, 'client-secret', 'string', 'payment');
    }

    private function enableZibalGateway(): void
    {
        AppSetting::setValue(AppSetting::PAYMENTS_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::DEFAULT_PAYMENT_GATEWAY, 'zibal', 'string', 'payment');
        AppSetting::setValue(AppSetting::ZIBAL_PAYMENT_ENABLED, true, 'boolean', 'payment');
        AppSetting::setValue(AppSetting::ZIBAL_MERCHANT, 'zibal-test-merchant', 'string', 'payment');
    }

    private function fakeMellatClient(): void
    {
        $this->app->bind(MellatClientInterface::class, fn (): MellatClientInterface => new class implements MellatClientInterface
        {
            public function bpPayRequest(array $parameters): string
            {
                return '0,REF-'.$parameters['orderId'];
            }

            public function bpVerifySettleRequest(array $parameters): string
            {
                return '0';
            }

            public function bpSettleRequest(array $parameters): string
            {
                return '0';
            }
        });
    }
}

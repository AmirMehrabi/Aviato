<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCustomerRequest;
use App\Http\Requests\Admin\UpdateCustomerRequest;
use App\Jobs\ReconcileWalletRestrictions;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\DomainOrder;
use App\Models\ManagedDomain;
use App\Services\BillingService;
use App\Services\CustomerBillingSettings;
use App\Services\WalletService;
use App\Support\AdminTableSort;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly WalletService $wallets,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,suspended'],
            'verification' => ['nullable', 'in:verified,unverified'],
            'sort' => ['nullable', 'string', 'max:80'],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);

        $query = Customer::query()
            ->when($request->user('admin')->allows('billing.read'), fn ($query) => $query->with('wallet'))
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when(($filters['verification'] ?? null) === 'verified', fn ($query) => $query->whereNotNull('email_verified_at'))
            ->when(($filters['verification'] ?? null) === 'unverified', fn ($query) => $query->whereNull('email_verified_at'));

        $query
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->where('created_at', '<', Carbon::parse($date)->addDay()->startOfDay()));

        $sort = AdminTableSort::apply($query, $request, 'customers');
        $customers = $query->paginate(12)
            ->withQueryString();

        return view('admin.customers.index', [
            'customers' => $customers,
            'filters' => $filters,
            'sort' => $sort,
            'stats' => [
                'total' => Customer::count(),
                'active' => Customer::where('status', Customer::STATUS_ACTIVE)->count(),
                'suspended' => Customer::where('status', Customer::STATUS_SUSPENDED)->count(),
                'verified' => Customer::whereNotNull('email_verified_at')->count(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('admin.customers.create', [
            'customer' => new Customer(['status' => Customer::STATUS_ACTIVE, 'sms_notifications_enabled' => true]),
        ]);
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        abort_if($request->input('status') === Customer::STATUS_SUSPENDED && ! $request->user('admin')->allows('customers.suspend'), 403);
        $customer = Customer::create($this->normalizedInput($request->validated()));

        return redirect()->route('admin.customers.show', $customer)
            ->with('status', 'مشتری با موفقیت ایجاد شد.');
    }

    public function show(Request $request, Customer $customer): View
    {
        $filters = $request->validate([
            'transaction_type' => ['nullable', 'in:credit,debit,charge,refund,adjustment'],
            'transaction_from' => ['nullable', 'date_format:Y-m-d'],
            'transaction_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:transaction_from'],
            'transaction_search' => ['nullable', 'string', 'max:255'],
        ]);
        $canReadBilling = auth('admin')->user()->allows('billing.read');
        $wallet = $canReadBilling ? $this->wallets->walletFor($customer) : null;
        $customer->load([
            'virtualMachines' => fn ($query) => $query->notDeleted()->with(['bundle', 'proxmoxServer']),
        ]);
        $transactions = $canReadBilling ? $wallet->transactions()->with('createdBy')
            ->when($filters['transaction_type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['transaction_from'] ?? null, fn ($query, $date) => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['transaction_to'] ?? null, fn ($query, $date) => $query->where('created_at', '<', Carbon::parse($date)->addDay()->startOfDay()))
            ->when($filters['transaction_search'] ?? null, fn ($query, $search) => $query->where('description', 'like', "%{$search}%"))
            ->paginate(10, ['*'], 'transactions_page')->withQueryString() : collect();
        $payments = $canReadBilling ? $wallet->payments()->latest('created_at')->limit(5)->get() : collect();
        $summary = $canReadBilling ? $this->billing->customerSummary($customer->id) : [];

        return view('admin.customers.show', [
            'customer' => $customer,
            'creationPricing' => $canReadBilling ? app(CustomerBillingSettings::class)->resolve($customer) : null,
            'financial' => $canReadBilling ? [
                'balance' => $wallet->balance,
                'monthly_spend' => $summary['monthly_spend'],
                'unpaid_total' => $summary['unbilled_accrued'],
                'status' => $summary['unbilled_accrued'] > 0 ? 'در حال مصرف' : 'بدون مصرف',
            ] : null,
            'virtualMachines' => $customer->virtualMachines,
            'invoices' => $canReadBilling ? $customer->invoices()->latest('period_start')->limit(4)->get() : collect(),
            'billing' => $this->billing,
            'wallet' => $wallet,
            'walletTransactions' => $transactions,
            'payments' => $payments,
            'transactionFilters' => $filters,
            'wallets' => $this->wallets,
        ]);
    }

    public function edit(Customer $customer): View
    {
        return view('admin.customers.edit', ['customer' => $customer]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        abort_if($request->filled('password') && ! $request->user('admin')->allows('customers.credentials'), 403);
        abort_if($request->input('status') !== $customer->status && ! $request->user('admin')->allows('customers.suspend'), 403);

        $customer->fill($this->normalizedInput($request->validated(), true))->save();

        return redirect()->route('admin.customers.show', $customer)
            ->with('status', 'اطلاعات مشتری به‌روزرسانی شد.');
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        if ($customer->colocationPlans()->exists() || $customer->colocationServices()->exists()) {
            return back()->withErrors(['customer' => 'این مشتری پلن یا سوابق کولوکیشن دارد و قابل حذف نیست. در صورت نیاز خرید جدید را غیرفعال کنید.']);
        }
        if (DomainOrder::where('customer_id', $customer->id)->exists() || ManagedDomain::where('customer_id', $customer->id)->exists()) {
            return back()->withErrors(['customer' => 'این مشتری سوابق دامنه دارد و قابل حذف نیست. در صورت نیاز حساب را معلق کنید.']);
        }
        abort_if(DnsZone::whereHas('project', fn ($q) => $q->where('owner_customer_id', $customer->id))->where('status', '!=', 'deleted')->exists(), 409, 'ابتدا دامنه‌های Cloud DNS مشتری را حذف کنید.');
        $customer->delete();

        return redirect()->route('admin.customers.index')
            ->with('status', 'مشتری حذف شد.');
    }

    public function suspend(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate(['suspension_reason' => ['nullable', 'string', 'max:255']]);
        $customer->suspend($data['suspension_reason'] ?? null);

        return back()->with('status', 'مشتری تعلیق شد.');
    }

    public function activate(Customer $customer): RedirectResponse
    {
        $customer->activate();

        return back()->with('status', 'مشتری فعال شد.');
    }

    public function updateSmsNotifications(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate([
            'sms_notifications_enabled' => ['required', 'boolean'],
        ]);

        $customer->forceFill([
            'sms_notifications_enabled' => (bool) $data['sms_notifications_enabled'],
        ])->save();

        return back()->with('status', (bool) $data['sms_notifications_enabled'] ? 'اعلان پیامکی مشتری فعال شد.' : 'اعلان پیامکی مشتری غیرفعال شد.');
    }

    public function updateBillingSettings(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate([
            'vm_creation_charge_enabled' => ['present', 'nullable', 'boolean'],
            'vm_creation_charge_percentage' => ['present', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'top_up_bonus_percentage' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:100', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($request, $customer, $data): void {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $before = $customer->billingSetting()->first()?->only(array_keys($data));
            $settings = $customer->billingSetting()->updateOrCreate([], $data);
            $request->attributes->set('admin_audit_changes', [
                'billing_settings' => ['before' => $before, 'after' => $settings->only(array_keys($data))],
            ]);
        });

        return redirect()->route('admin.customers.show', [$customer, 'tab' => 'settings'])
            ->with('status', 'تنظیمات مالی مشتری به‌روزرسانی شد.');
    }

    public function updateAutoSuspension(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate([
            'auto_suspend_vms' => ['required', 'boolean'],
        ]);

        $customer->forceFill([
            'auto_suspend_vms' => (bool) $data['auto_suspend_vms'],
        ])->save();

        ReconcileWalletRestrictions::dispatch($customer->id);

        return back()->with('status', (bool) $data['auto_suspend_vms']
            ? 'محافظت خودکار کیف پول فعال شد.'
            : 'محافظت خودکار کیف پول غیرفعال شد و رفع محدودیت‌ها در صف قرار گرفت.');
    }

    public function impersonate(Request $request, Customer $customer): RedirectResponse
    {
        $token = Str::random(64);

        Cache::put(
            'customer-impersonation:'.hash('sha256', $token),
            [
                'admin_id' => $request->user('admin')->getAuthIdentifier(),
                'customer_id' => $customer->getKey(),
            ],
            now()->addMinute(),
        );

        return redirect()->route('customer.impersonation.accept', ['token' => $token]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizedInput(array $data, bool $isUpdate = false): array
    {
        if ($isUpdate && blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        $data['email_verified_at'] = ($data['email_verified'] ?? false) ? now() : null;
        unset($data['email_verified']);

        if (($data['status'] ?? Customer::STATUS_ACTIVE) === Customer::STATUS_SUSPENDED) {
            $data['suspended_at'] = now();
        } else {
            $data['suspended_at'] = null;
            $data['suspension_reason'] = null;
        }

        $data['sms_notifications_enabled'] = (bool) ($data['sms_notifications_enabled'] ?? false);

        return $data;
    }

    /** @return array<string, mixed> */
    private function dummyFinancialStatus(Customer $customer): array
    {
        $balance = (($customer->id % 5) - 2) * 375000;

        return [
            'balance' => $balance,
            'monthly_spend' => 1490000 + ($customer->id * 83000),
            'unpaid_total' => max(0, -$balance) + (($customer->id % 3) * 420000),
            'status' => $balance < 0 ? 'بدهکار' : 'تسویه',
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function dummyVirtualMachines(Customer $customer): array
    {
        return collect(['web', 'db', 'cache'])->map(fn (string $role, int $index): array => [
            'name' => "{$customer->id}-{$role}-vm",
            'node' => 'pve-0'.(($customer->id + $index) % 3 + 1),
            'status' => $index === 2 && $customer->isSuspended() ? 'stopped' : 'running',
            'cpu' => [2, 4, 1][$index],
            'ram' => [4, 8, 2][$index].' GB',
            'disk' => [80, 160, 40][$index].' GB NVMe',
            'monthly_price' => [490000, 890000, 290000][$index],
        ])->all();
    }
}

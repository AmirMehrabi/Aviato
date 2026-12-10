<?php

use App\Http\Controllers\Admin\AdminTablePreferenceController;
use App\Http\Controllers\Admin\ApiActivityController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\CloudDnsController;
use App\Http\Controllers\Admin\CloudImageController;
use App\Http\Controllers\Admin\ColocationController as AdminColocationController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DeploymentSmsController;
use App\Http\Controllers\Admin\DomainCommerceController;
use App\Http\Controllers\Admin\DomainSettingsController;
use App\Http\Controllers\Admin\HetznerAccountController;
use App\Http\Controllers\Admin\IncidentController as AdminIncidentController;
use App\Http\Controllers\Admin\IncidentTimelineEventController;
use App\Http\Controllers\Admin\InfrastructureLocationController;
use App\Http\Controllers\Admin\IpPoolController;
use App\Http\Controllers\Admin\NetworkBillingController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\NotificationTemplateController;
use App\Http\Controllers\Admin\ProfileController as AdminProfileController;
use App\Http\Controllers\Admin\ProjectController as AdminProjectController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Admin\ProxmoxServerWebController;
use App\Http\Controllers\Admin\ResellerController;
use App\Http\Controllers\Admin\ResourceRateController;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SupportTeamController;
use App\Http\Controllers\Admin\TicketAttachmentController as AdminTicketAttachmentController;
use App\Http\Controllers\Admin\TicketCategoryController;
use App\Http\Controllers\Admin\TicketController as AdminTicketController;
use App\Http\Controllers\Admin\UnprovisionedVirtualMachineController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\VirtualMachineConsoleController;
use App\Http\Controllers\Admin\VirtualMachineController;
use App\Http\Controllers\Admin\VmBundleController;
use App\Http\Controllers\Admin\VmConfigurationController;
use App\Http\Controllers\Admin\VmHistoryController;
use App\Http\Controllers\Admin\WalletController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\CustomerEmailVerificationController;
use App\Http\Controllers\Auth\CustomerImpersonationController;
use App\Http\Controllers\Auth\CustomerOtpLoginController;
use App\Http\Controllers\Auth\CustomerPasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\Corporate\AdminCorporateController;
use App\Http\Controllers\Corporate\CorporateSettingsController;
use App\Http\Controllers\Corporate\CustomerCorporateController;
use App\Http\Controllers\Customer\ApiTokenController;
use App\Http\Controllers\Customer\BackupController;
use App\Http\Controllers\Customer\ColocationController as CustomerColocationController;
use App\Http\Controllers\Customer\DashboardController;
use App\Http\Controllers\Customer\DomainCheckoutController;
use App\Http\Controllers\Customer\DomainController;
use App\Http\Controllers\Customer\GiftCardController;
use App\Http\Controllers\Customer\InvoiceController;
use App\Http\Controllers\Customer\ManagedDomainController;
use App\Http\Controllers\Customer\MonitoringController;
use App\Http\Controllers\Customer\NetworkUsageController;
use App\Http\Controllers\Customer\NotificationController as CustomerNotificationController;
use App\Http\Controllers\Customer\NotificationPreferenceController;
use App\Http\Controllers\Customer\PaymentController;
use App\Http\Controllers\Customer\PaymentReceiptController;
use App\Http\Controllers\Customer\ProfileController;
use App\Http\Controllers\Customer\ProjectController;
use App\Http\Controllers\Customer\ResellerController as CustomerResellerController;
use App\Http\Controllers\Customer\ServerConsoleController;
use App\Http\Controllers\Customer\ServerController;
use App\Http\Controllers\Customer\StorageController;
use App\Http\Controllers\Customer\TicketAttachmentController;
use App\Http\Controllers\Customer\TicketController;
use App\Http\Controllers\Customer\VmUpgradeController;
use App\Http\Controllers\Customer\WalletController as CustomerWalletController;
use App\Http\Controllers\ElecompController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\Marketing\DomainSearchController;
use App\Http\Controllers\PlanCatalogDocumentationController;
use App\Http\Controllers\S3GatewayController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StatusController;
use App\Http\Middleware\EnsureDomainManagementAccess;
use App\Models\VmBundle;
use App\Services\MarketingPosts;
use App\Services\WalletService;
use App\Support\AdminAccess;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$adminDomain = config('portals.admin.domain');
$customerDomain = config('portals.customer.domain');
$customerAliasDomains = collect(config('portals.customer.aliases', []))
    ->filter()
    ->reject(fn (string $domain): bool => $domain === $customerDomain)
    ->unique()
    ->values();

$adminLogin = config('portals.admin.login_path');
$adminHome = config('portals.admin.home_path');
$customerLogin = config('portals.customer.login_path');
$customerRegister = config('portals.customer.register_path');
$customerHome = config('portals.customer.home_path');

Route::domain(config('storage.s3_domain'))
    ->middleware(['api.audit', 'throttle:120,1'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->group(function (): void {
        Route::any('{bucket?}/{key?}', S3GatewayController::class)
            ->where('key', '.*')
            ->name('s3.gateway');
    });

Route::domain($adminDomain)->middleware('portal.host:admin')->group(function () use ($adminLogin, $adminHome) {
    Route::get('/', fn () => redirect()->route(AdminAccess::landingRoute(Auth::guard('admin')->user())))
        ->middleware('auth:admin')
        ->name('admin.home');

    Route::middleware('guest:admin')->group(function () use ($adminLogin) {
        Route::get($adminLogin, [AuthenticatedSessionController::class, 'create'])
            ->defaults('portal', 'admin')
            ->name('admin.login');
        Route::post($adminLogin, [AuthenticatedSessionController::class, 'store'])
            ->defaults('portal', 'admin')
            ->name('admin.login.store');
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:admin')
        ->name('admin.logout');

    Route::middleware(['auth:admin', 'admin.active', 'admin.audit', 'admin.route-access'])->group(function () use ($adminHome) {
        Route::get($adminHome, AdminDashboardController::class)->name('admin.dashboard');
        Route::prefix('colocation')->name('admin.colocation.')->middleware('no-store')->group(function (): void {
            Route::get('/', [AdminColocationController::class, 'index'])->name('index');
            Route::get('customers/{customer}', [AdminColocationController::class, 'customer'])->name('customer');
            Route::patch('customers/{customer}/access', [AdminColocationController::class, 'access'])->name('access');
            Route::post('customers/{customer}/plans', [AdminColocationController::class, 'plan'])->name('plans.store');
            Route::patch('customers/{customer}/plans/{plan:uuid}', [AdminColocationController::class, 'plan'])->name('plans.update');
            Route::get('services/{service:uuid}', [AdminColocationController::class, 'show'])->name('show');
            Route::patch('services/{service:uuid}/progress', [AdminColocationController::class, 'progress'])->name('progress');
            Route::post('services/{service:uuid}/activate', [AdminColocationController::class, 'activate'])->name('activate');
            Route::post('services/{service:uuid}/traffic', [AdminColocationController::class, 'traffic'])->name('traffic');
            Route::post('services/{service:uuid}/ips', [AdminColocationController::class, 'attachIps'])->name('ips.attach');
            Route::delete('services/{service:uuid}/ips/{assignment}', [AdminColocationController::class, 'detachIp'])->name('ips.detach');
            Route::post('services/{service:uuid}/jalali-billing', [AdminColocationController::class, 'enroll'])->name('jalali.enroll');
            Route::patch('services/{service:uuid}/payment-term', [AdminColocationController::class, 'paymentTerm'])->name('jalali.payment-term');
            Route::post('services/{service:uuid}/traffic-months/{trafficMonth}/settlement', [AdminColocationController::class, 'settleCredit'])
                ->whereNumber('trafficMonth')->name('jalali.settle-credit');
            Route::post('services/{service:uuid}/end', [AdminColocationController::class, 'end'])->name('end');
        });
        Route::get('corporate-requests', [AdminCorporateController::class, 'index'])->name('admin.corporate.index');
        Route::get('corporate-requests/{corporate}', [AdminCorporateController::class, 'show'])->name('admin.corporate.show');
        Route::patch('corporate-requests/{corporate}', [AdminCorporateController::class, 'review'])->name('admin.corporate.review');
        Route::post('corporate-deliveries/{delivery}/retry', [AdminCorporateController::class, 'retry'])->name('admin.corporate.retry');
        Route::get('corporate-documents/{document}', [AdminCorporateController::class, 'document'])->middleware('no-store')->name('admin.corporate.document');
        Route::get('settings/corporate', [CorporateSettingsController::class, 'edit'])->name('admin.settings.corporate.edit');
        Route::patch('settings/corporate', [CorporateSettingsController::class, 'update'])->name('admin.settings.corporate.update');
        Route::get('profile', [AdminProfileController::class, 'edit'])->name('admin.profile.edit');
        Route::patch('profile/password', [AdminProfileController::class, 'updatePassword'])->name('admin.profile.password.update');
        Route::post('users/{user}/reset-password', [AdminUserController::class, 'resetPassword'])->name('admin.users.reset-password');
        Route::delete('users/{user}/sessions', [AdminUserController::class, 'revokeSessions'])->name('admin.users.sessions.destroy');
        Route::resource('users', AdminUserController::class)->names('admin.users');
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('admin.audit.index');
        Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('admin.audit.show');
        Route::post('dashboard/warnings/dismiss', [AdminDashboardController::class, 'dismissWarning'])
            ->name('admin.dashboard.warnings.dismiss');
        Route::delete('dashboard/warnings/dismissals', [AdminDashboardController::class, 'restoreWarnings'])
            ->name('admin.dashboard.warnings.restore');
        Route::patch('dashboard/warnings/preferences', [AdminDashboardController::class, 'updateWarningPreference'])
            ->name('admin.dashboard.warnings.preferences');
        Route::delete('notifications/read', [NotificationController::class, 'clearRead'])->name('admin.notifications.clear-read');
        Route::delete('notifications/{notification}', [NotificationController::class, 'dismiss'])->name('admin.notifications.dismiss');
        Route::post('notifications/mark-all-read', [NotificationController::class, 'markAllRead'])
            ->name('admin.notifications.mark-all-read');
        Route::get('notifications', [NotificationController::class, 'index'])
            ->name('admin.notifications.index');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
            ->name('admin.notifications.read');

        Route::prefix('cloud-dns')->name('admin.cloud-dns.')->middleware('no-store')->group(function (): void {
            $controller = CloudDnsController::class;
            Route::get('/', [$controller, 'index'])->name('index');
            Route::post('rollout', [$controller, 'updateRollout'])->name('rollout.update');
            Route::get('{zone}', [$controller, 'show'])->name('show');
            Route::get('{zone}/management', [$controller, 'management'])->name('management');
            Route::get('{zone}/status', [$controller, 'status'])->middleware('throttle:60,1')->name('status');
            Route::post('{zone}/import/preview', [$controller, 'previewImport'])->middleware('throttle:10,1')->name('import.preview');
            Route::get('{zone}/export', [$controller, 'export'])->name('export');
            Route::post('{zone}/records', [$controller, 'records'])->middleware('throttle:60,1')->name('records');
            Route::delete('{zone}/records/{record}', [$controller, 'deleteRecord'])->name('records.destroy');
            Route::post('{zone}/import', [$controller, 'import'])->middleware('throttle:10,1')->name('import');
            Route::post('{zone}/retry', [$controller, 'retry'])->middleware('throttle:10,1')->name('retry');
            Route::post('{zone}/suspension', [$controller, 'suspension'])->name('suspension');
            Route::delete('{zone}', [$controller, 'destroy'])->name('destroy');
        });

        Route::get('search', [SearchController::class, '__invoke'])->name('admin.search');

        Route::prefix('billing/promotions')->name('admin.promotions.')->middleware(['admin.ability:promotions.manage', 'no-store'])->group(function (): void {
            Route::get('/', [PromotionController::class, 'index'])->name('index');
            Route::get('create', [PromotionController::class, 'create'])->name('create');
            Route::post('/', [PromotionController::class, 'store'])->name('store');
            Route::get('{campaign}', [PromotionController::class, 'show'])->name('show');
            Route::patch('{campaign}/copy', [PromotionController::class, 'updateCopy'])->name('copy.update');
            Route::post('{campaign}/generate', [PromotionController::class, 'generate'])->name('generate');
            Route::post('{campaign}/activate', [PromotionController::class, 'activate'])->name('activate');
            Route::post('{campaign}/pause', [PromotionController::class, 'pause'])->name('pause');
            Route::post('{campaign}/resume', [PromotionController::class, 'resume'])->name('resume');
            Route::post('{campaign}/revoke-unused', [PromotionController::class, 'revokeUnused'])->name('revoke-unused');
            Route::post('{campaign}/allowlist', [PromotionController::class, 'allowlist'])->name('allowlist');
            Route::get('{campaign}/print', [PromotionController::class, 'print'])->name('print');
            Route::get('{campaign}/exceptions', [PromotionController::class, 'exceptions'])->name('exceptions');
            Route::post('exceptions/{exception}/resolve', [PromotionController::class, 'resolveException'])->name('exceptions.resolve');
        });
        Route::put('table-preferences/{tableKey}', [AdminTablePreferenceController::class, 'update'])
            ->name('admin.table-preferences.update');
        Route::delete('table-preferences/{tableKey}', [AdminTablePreferenceController::class, 'destroy'])
            ->name('admin.table-preferences.destroy');

        Route::get('settings', [SettingController::class, 'edit'])->name('admin.settings.edit');
        Route::get('settings/domains', [DomainSettingsController::class, 'edit'])->middleware('no-store')->name('admin.settings.domains.edit');
        Route::patch('settings/domains', [DomainSettingsController::class, 'update'])->name('admin.settings.domains.update');
        Route::patch('settings/domains/customers/{customer}', [DomainSettingsController::class, 'updateAccess'])->name('admin.settings.domains.access');
        Route::prefix('settings/domains')->name('admin.settings.domains.')->middleware('no-store')->group(function (): void {
            Route::post('irpower/import', [DomainCommerceController::class, 'importIrpower'])->name('irpower.import');
            Route::post('routing', [DomainCommerceController::class, 'routing'])->name('routing');
            Route::post('orders/{order:uuid}/irpower-confirm', [DomainCommerceController::class, 'confirmIrpower'])->middleware('admin.ability:wallet.manage')->name('orders.irpower-confirm');
            Route::post('domains/{domain:uuid}/expiry', [DomainCommerceController::class, 'confirmExpiry'])->middleware('admin.ability:wallet.manage')->name('expiry');
            Route::get('commerce', [DomainCommerceController::class, 'index'])->name('commerce');
            Route::post('prices/sync', [DomainCommerceController::class, 'sync'])->middleware('throttle:3,1')->name('prices.sync');
            Route::patch('products/{product}', [DomainCommerceController::class, 'product'])->name('products.update');
            Route::post('orders/{order:uuid}/reconcile', [DomainCommerceController::class, 'reconcile'])->name('orders.reconcile');
            Route::post('operations/{operation}/reconcile', [DomainCommerceController::class, 'reconcileNameservers'])->name('operations.reconcile');
            Route::post('orders/{order:uuid}/recheck', [DomainCommerceController::class, 'recheck'])->name('orders.recheck');
            Route::post('orders/{order:uuid}/not-submitted', [DomainCommerceController::class, 'resolveNotSubmitted'])->middleware('admin.ability:wallet.manage')->name('orders.not-submitted');
            Route::get('accounting/export', [DomainCommerceController::class, 'export'])->middleware('admin.ability:billing.export')->name('accounting.export');
        });

        Route::get('settings/deployment-sms', [DeploymentSmsController::class, 'index'])->name('admin.settings.deployment-sms.index');
        Route::patch('settings/deployment-sms', [DeploymentSmsController::class, 'update'])->name('admin.settings.deployment-sms.update');
        Route::post('settings/deployment-sms/actions', [DeploymentSmsController::class, 'action'])->middleware('throttle:10,1')->name('admin.settings.deployment-sms.action');
        Route::get('settings/notifications', [NotificationTemplateController::class, 'index'])->name('admin.settings.notifications.index');
        Route::patch('settings/notifications/templates', [NotificationTemplateController::class, 'update'])->name('admin.settings.notifications.update');
        Route::patch('settings/notifications/branding', [NotificationTemplateController::class, 'branding'])->name('admin.settings.notifications.branding');
        Route::get('settings/notifications/{event}/preview', [NotificationTemplateController::class, 'preview'])->name('admin.settings.notifications.preview');
        Route::post('settings/notifications/{event}/test', [NotificationTemplateController::class, 'test'])->middleware('throttle:5,1')->name('admin.settings.notifications.test');
        Route::get('settings/{section}', [SettingController::class, 'section'])
            ->whereIn('section', ['general', 'billing', 'payments', 'hesabro-accounting', 'verification', 'sms', 'email', 'tickets', 'protection'])
            ->name('admin.settings.section');
        Route::get('api-activity', [ApiActivityController::class, 'index'])->name('admin.api-activity.index');
        Route::post('settings/email/test', [SettingController::class, 'testEmail'])->middleware('throttle:5,1')->name('admin.settings.email.test');
        Route::patch('settings', [SettingController::class, 'update'])->name('admin.settings.update');
        Route::patch('settings/{section}', [SettingController::class, 'updateSection'])
            ->whereIn('section', ['general', 'billing', 'payments', 'hesabro-accounting', 'verification', 'sms', 'email', 'tickets', 'protection'])
            ->name('admin.settings.section.update');
        Route::post('hetzner-accounts/{hetznerAccount}/test', [HetznerAccountController::class, 'test'])
            ->name('admin.hetzner-accounts.test');
        Route::post('hetzner-accounts/{hetznerAccount}/sync', [HetznerAccountController::class, 'sync'])
            ->name('admin.hetzner-accounts.sync');
        Route::resource('hetzner-accounts', HetznerAccountController::class)
            ->parameters(['hetzner-accounts' => 'hetznerAccount'])
            ->names('admin.hetzner-accounts');
        Route::resource('infrastructure-locations', InfrastructureLocationController::class)
            ->parameters(['infrastructure-locations' => 'location'])
            ->only(['index', 'edit', 'update'])
            ->names('admin.infrastructure-locations');

        Route::get('tickets/virtual-machines', [AdminTicketController::class, 'virtualMachines'])->name('admin.tickets.virtual-machines');
        Route::post('tickets/{ticket}/reply', [AdminTicketController::class, 'reply'])->name('admin.tickets.reply');
        Route::post('tickets/{ticket}/seen', [AdminTicketController::class, 'seen'])->name('admin.tickets.seen');
        Route::patch('tickets/{ticket}/assignment', [AdminTicketController::class, 'assignment'])->name('admin.tickets.assignment');
        Route::patch('tickets/{ticket}/status', [AdminTicketController::class, 'status'])->name('admin.tickets.status');
        Route::get('tickets/{ticket}/attachments/{attachment}', [AdminTicketAttachmentController::class, 'show'])->name('admin.tickets.attachments.show');
        Route::resource('tickets', AdminTicketController::class)->only(['index', 'create', 'store', 'show'])->names('admin.tickets');
        Route::resource('incidents', AdminIncidentController::class)
            ->except(['show'])
            ->names('admin.incidents');
        Route::post('incidents/{incident}/timeline', [IncidentTimelineEventController::class, 'store'])
            ->name('admin.incidents.timeline.store');
        Route::patch('incidents/{incident}/timeline/{timelineEvent}', [IncidentTimelineEventController::class, 'update'])
            ->name('admin.incidents.timeline.update');
        Route::delete('incidents/{incident}/timeline/{timelineEvent}', [IncidentTimelineEventController::class, 'destroy'])
            ->name('admin.incidents.timeline.destroy');
        Route::resource('support-teams', SupportTeamController::class)
            ->parameters(['support-teams' => 'supportTeam'])
            ->only(['index', 'store', 'update'])
            ->names('admin.support-teams');
        Route::resource('ticket-categories', TicketCategoryController::class)
            ->parameters(['ticket-categories' => 'category'])
            ->only(['index', 'store', 'update'])
            ->names('admin.ticket-categories');

        Route::post('customers/{customer}/wallet-transactions', [WalletController::class, 'storeTransaction'])
            ->name('admin.customers.wallet-transactions.store');
        Route::patch('customers/{customer}/wallet-lock', [WalletController::class, 'updateLock'])
            ->name('admin.customers.wallet-lock.update');
        Route::patch('customers/{customer}/sms-notifications', [CustomerController::class, 'updateSmsNotifications'])
            ->name('admin.customers.sms-notifications.update');
        Route::patch('customers/{customer}/billing-settings', [CustomerController::class, 'updateBillingSettings'])
            ->name('admin.customers.billing-settings.update');
        Route::patch('customers/{customer}/auto-suspension', [CustomerController::class, 'updateAutoSuspension'])
            ->name('admin.customers.auto-suspension.update');

        Route::patch('customers/{customer}/suspend', [CustomerController::class, 'suspend'])
            ->name('admin.customers.suspend');
        Route::patch('customers/{customer}/activate', [CustomerController::class, 'activate'])
            ->name('admin.customers.activate');
        Route::post('customers/{customer}/impersonate', [CustomerController::class, 'impersonate'])
            ->name('admin.customers.impersonate');
        Route::resource('customers', CustomerController::class)
            ->names('admin.customers');

        Route::get('workspaces', [AdminProjectController::class, 'index'])->name('admin.projects.index');
        Route::get('workspaces/{project}', [AdminProjectController::class, 'show'])->name('admin.projects.show');
        Route::get('workspaces/{project}/proforma', [AdminProjectController::class, 'proforma'])->name('admin.projects.proforma');
        Route::patch('workspaces/{project}', [AdminProjectController::class, 'update'])->name('admin.projects.update');
        Route::patch('workspaces/{project}/protection', [AdminProjectController::class, 'updateProtection'])->name('admin.projects.protection.update');
        Route::patch('workspaces/{project}/wallet-alerts', [AdminProjectController::class, 'updateWalletAlerts'])->name('admin.projects.wallet-alerts.update');
        Route::post('workspaces/{project}/wallet-alerts/send', [AdminProjectController::class, 'sendWalletAlert'])->name('admin.projects.wallet-alerts.send');
        Route::post('workspaces/{project}/members', [AdminProjectController::class, 'storeMember'])->name('admin.projects.members.store');
        Route::patch('workspaces/{project}/members/{member}', [AdminProjectController::class, 'updateMember'])->name('admin.projects.members.update');
        Route::delete('workspaces/{project}/members/{member}', [AdminProjectController::class, 'destroyMember'])->name('admin.projects.members.destroy');

        Route::post('virtual-machines/{virtualMachine}/configuration/refresh', [VmConfigurationController::class, 'refresh'])->name('admin.virtual-machines.configuration.refresh');
        Route::post('virtual-machines/{virtualMachine}/configuration/preview', [VmConfigurationController::class, 'preview'])->name('admin.virtual-machines.configuration.preview');
        Route::post('virtual-machines/{virtualMachine}/configuration/confirm', [VmConfigurationController::class, 'confirm'])->name('admin.virtual-machines.configuration.confirm');
        Route::get('virtual-machines/proxmox-servers/{proxmoxServer}/options', [VirtualMachineController::class, 'options'])
            ->name('admin.virtual-machines.options');
        Route::post('virtual-machines/move-node', [VirtualMachineController::class, 'moveNode'])
            ->name('admin.virtual-machines.move-node');
        Route::post('virtual-machines/{virtualMachine}/start', [VirtualMachineController::class, 'start'])
            ->name('admin.virtual-machines.start');
        Route::post('virtual-machines/{virtualMachine}/force-stop', [VirtualMachineController::class, 'forceStop'])->name('admin.virtual-machines.force-stop');
        Route::post('virtual-machines/{virtualMachine}/stop', [VirtualMachineController::class, 'stop'])
            ->name('admin.virtual-machines.stop');
        Route::patch('virtual-machines/{virtualMachine}/ip-address', [VirtualMachineController::class, 'updateIpAddress'])
            ->name('admin.virtual-machines.ip-address.update');
        Route::post('virtual-machines/{virtualMachine}/retry-provisioning', [VirtualMachineController::class, 'retryProvisioning'])
            ->name('admin.virtual-machines.retry-provisioning');
        Route::get('virtual-machines/{virtualMachine}/transfer', [VirtualMachineController::class, 'showTransferForm'])
            ->name('admin.virtual-machines.transfer.show');
        Route::post('virtual-machines/{virtualMachine}/transfer', [VirtualMachineController::class, 'transfer'])
            ->name('admin.virtual-machines.transfer');
        Route::get('virtual-machines/{virtualMachine}/console', [VirtualMachineConsoleController::class, 'show'])
            ->name('admin.virtual-machines.console.show');
        Route::post('virtual-machines/{virtualMachine}/console/session', [VirtualMachineConsoleController::class, 'session'])
            ->name('admin.virtual-machines.console.session');
        Route::get('virtual-machines/history', VmHistoryController::class)
            ->name('admin.virtual-machines.history');
        Route::resource('virtual-machines', VirtualMachineController::class)
            ->parameters(['virtual-machines' => 'virtualMachine'])
            ->names('admin.virtual-machines');
        Route::get('unprovisioned-virtual-machines', [UnprovisionedVirtualMachineController::class, 'index'])
            ->name('admin.unprovisioned-virtual-machines.index');
        Route::post('unprovisioned-virtual-machines/claim', [UnprovisionedVirtualMachineController::class, 'claim'])
            ->name('admin.unprovisioned-virtual-machines.claim');
        Route::resource('cloud-images', CloudImageController::class)
            ->parameters(['cloud-images' => 'cloudImage'])
            ->except(['show'])
            ->names('admin.cloud-images');
        Route::post('ip-pools/{ipPool}/addresses/reserve', [IpPoolController::class, 'reserveAddresses'])
            ->name('admin.ip-pools.addresses.reserve');
        Route::post('ip-pools/{ipPool}/addresses/{ipAddress}/reserve', [IpPoolController::class, 'reserveAddress'])
            ->name('admin.ip-pools.addresses.reserve-one');
        Route::patch('ip-pools/{ipPool}/addresses/{ipAddress}/reason', [IpPoolController::class, 'updateReservationReason'])
            ->name('admin.ip-pools.addresses.reason');
        Route::post('ip-pools/{ipPool}/addresses/{ipAddress}/release', [IpPoolController::class, 'releaseAddress'])
            ->name('admin.ip-pools.addresses.release');
        Route::resource('ip-pools', IpPoolController::class)
            ->parameters(['ip-pools' => 'ipPool'])
            ->names('admin.ip-pools');

        Route::prefix('billing')->name('admin.billing.')->group(function (): void {
            Route::get('network', [NetworkBillingController::class, 'index'])->name('network.index');
            Route::get('network/ipdr', [NetworkBillingController::class, 'ipdr'])->name('network.ipdr');
            Route::post('network/ipdr/test', [NetworkBillingController::class, 'testConnection'])->name('network.ipdr.test');
            Route::post('network/ipdr/sync', [NetworkBillingController::class, 'sync'])->name('network.sync');
            Route::get('network/exceptions', [NetworkBillingController::class, 'exceptions'])->name('network.exceptions');
            Route::post('network/exceptions/{bucket}/retry', [NetworkBillingController::class, 'retry'])->name('network.exceptions.retry');
            Route::get('network/reconciliation', [NetworkBillingController::class, 'reconciliation'])->name('network.reconciliation');
            Route::post('network/reconciliation', [NetworkBillingController::class, 'reconcile'])->name('network.reconcile');
            Route::get('network/virtual-machines/{virtualMachine}', [NetworkBillingController::class, 'vm'])->name('network.vm');
            Route::get('/', [BillingController::class, 'overview'])->name('overview');
            Route::get('payments', [BillingController::class, 'payments'])->name('payments.index');
            Route::post('payments/{payment}/hesabro', [BillingController::class, 'submitPaymentToHesabro'])->name('payments.hesabro.submit');
            Route::get('payments/{payment}', [BillingController::class, 'payment'])->name('payments.show');
            Route::get('transactions', [BillingController::class, 'transactions'])->name('transactions.index');
            Route::get('transactions/{transaction}', [BillingController::class, 'transaction'])->name('transactions.show');
            Route::get('invoices', [BillingController::class, 'invoices'])->name('invoices.index');
            Route::get('invoices/{invoice}', [BillingController::class, 'invoice'])->name('invoices.show');
            Route::get('usage', [BillingController::class, 'usage'])->name('usage.index');
            Route::get('usage/{settlement}', [BillingController::class, 'settlement'])->name('usage.show');
            Route::get('wallets', [BillingController::class, 'wallets'])->name('wallets.index');
            Route::get('exports/{ledger}', [BillingController::class, 'export'])->name('exports');
            Route::resource('rates', ResourceRateController::class)->except(['show']);
            Route::resource('bundles', VmBundleController::class)
                ->parameters(['bundles' => 'bundle'])
                ->except(['show']);
        });

        Route::post('proxmox-servers/{proxmoxServer}/sync', [ProxmoxServerWebController::class, 'sync'])
            ->name('admin.proxmox-servers.sync');
        Route::get('proxmox-servers/{proxmoxServer}/metrics', [ProxmoxServerWebController::class, 'metrics'])
            ->name('admin.proxmox-servers.metrics');
        Route::delete('proxmox-servers/{proxmoxServer}/stale-virtual-machines', [ProxmoxServerWebController::class, 'destroyStaleVirtualMachines'])
            ->name('admin.proxmox-servers.stale-virtual-machines.destroy-bulk');
        Route::delete('proxmox-servers/{proxmoxServer}/stale-virtual-machines/{virtualMachine}', [ProxmoxServerWebController::class, 'destroyStaleVirtualMachine'])
            ->name('admin.proxmox-servers.stale-virtual-machines.destroy');
        Route::resource('proxmox-servers', ProxmoxServerWebController::class)
            ->parameters(['proxmox-servers' => 'proxmoxServer'])
            ->names('admin.proxmox-servers');

        Route::prefix('resellers')->name('admin.resellers.')->group(function (): void {
            Route::get('/', [ResellerController::class, 'index'])->name('index');
            Route::get('/create', [ResellerController::class, 'create'])->name('create');
            Route::post('/', [ResellerController::class, 'store'])->name('store');
            Route::get('/withdrawals', [ResellerController::class, 'withdrawals'])->name('withdrawals');
            Route::patch('/withdrawals/{withdrawal}/approve', [ResellerController::class, 'approveWithdrawal'])->name('withdrawals.approve');
            Route::patch('/withdrawals/{withdrawal}/reject', [ResellerController::class, 'rejectWithdrawal'])->name('withdrawals.reject');
            Route::patch('/withdrawals/{withdrawal}/paid', [ResellerController::class, 'markWithdrawalPaid'])->name('withdrawals.paid');
            Route::get('/{customer}/customers/search', [ResellerController::class, 'searchCustomers'])->name('customers.search');
            Route::get('/{customer}', [ResellerController::class, 'show'])->name('show');
            Route::put('/{customer}', [ResellerController::class, 'update'])->name('update');
            Route::delete('/{customer}', [ResellerController::class, 'destroy'])->name('destroy');
            Route::patch('/{customer}/suspend', [ResellerController::class, 'suspend'])->name('suspend');
            Route::patch('/{customer}/activate', [ResellerController::class, 'activate'])->name('activate');
            Route::post('/{customer}/assign', [ResellerController::class, 'assignCustomer'])->name('assign');
            Route::patch('/{customer}/assignments/{assignment}/commission', [ResellerController::class, 'updateCustomerCommission'])
                ->whereNumber('assignment')->name('customers.commission.update');
            Route::delete('/{customer}/assign/{targetCustomer}', [ResellerController::class, 'unassignCustomer'])->name('unassign');
        });
    });
});

$customerRoutes = function () use ($customerLogin, $customerRegister, $customerHome): void {
    Route::get('gift-cards/{campaign}', [GiftCardController::class, 'landing'])->middleware('no-store')->name('customer.gift-cards.landing');
    Route::get('gift-cards/{campaign}/continue/{action}', [GiftCardController::class, 'continue'])->middleware('no-store')->name('customer.gift-cards.continue');
    Route::get('impersonate/{token}', CustomerImpersonationController::class)
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:20,1')
        ->name('customer.impersonation.accept');

    Route::get('/', fn () => redirect('/'.trim($customerHome, '/')))
        ->middleware('auth:customer')
        ->name('customer.home');

    Route::middleware('guest:customer')->group(function () use ($customerLogin, $customerRegister) {
        Route::get($customerLogin, [AuthenticatedSessionController::class, 'create'])
            ->defaults('portal', 'customer')
            ->name('customer.login');
        Route::post($customerLogin, [AuthenticatedSessionController::class, 'store'])
            ->defaults('portal', 'customer')
            ->name('customer.login.store');

        Route::get('login/otp', [CustomerOtpLoginController::class, 'requestForm'])
            ->name('customer.login.otp');
        Route::post('login/otp', [CustomerOtpLoginController::class, 'sendCode'])
            ->name('customer.login.otp.send');
        Route::get('login/otp/verify', [CustomerOtpLoginController::class, 'form'])
            ->name('customer.login.otp.verify');
        Route::post('login/otp/verify', [CustomerOtpLoginController::class, 'verify'])
            ->name('customer.login.otp.verify.store');
        Route::post('login/otp/resend', [CustomerOtpLoginController::class, 'resend'])
            ->name('customer.login.otp.resend');

        Route::get('password/forgot', [CustomerPasswordResetController::class, 'requestForm'])
            ->name('customer.password.request');
        Route::post('password/forgot', [CustomerPasswordResetController::class, 'sendCode'])
            ->name('customer.password.send');
        Route::get('password/otp', [CustomerPasswordResetController::class, 'otpForm'])
            ->name('customer.password.otp');
        Route::post('password/otp', [CustomerPasswordResetController::class, 'verifyCode'])
            ->name('customer.password.verify');
        Route::get('password/reset', [CustomerPasswordResetController::class, 'resetForm'])
            ->name('customer.password.reset');
        Route::post('password/reset', [CustomerPasswordResetController::class, 'resetPassword'])
            ->name('customer.password.update');

        Route::get($customerRegister, [RegisteredUserController::class, 'create'])
            ->defaults('portal', 'customer')
            ->name('customer.register');
        Route::post($customerRegister, [RegisteredUserController::class, 'store'])
            ->defaults('portal', 'customer')
            ->name('customer.register.store');

        Route::get('email/verify', [CustomerEmailVerificationController::class, 'create'])
            ->name('customer.verification.notice');
        Route::post('email/verify', [CustomerEmailVerificationController::class, 'store'])
            ->name('customer.verification.verify');
        Route::post('email/verify/resend', [CustomerEmailVerificationController::class, 'resend'])
            ->name('customer.verification.resend');
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:customer')
        ->name('customer.logout');

    Route::get('suspended', [CustomerWalletController::class, 'suspensionNotice'])
        ->middleware('auth:customer')
        ->name('customer.suspension.notice');

    Route::match(['GET', 'POST'], 'wallet/payments/{payment}/callback', [PaymentController::class, 'callback'])
        ->middleware('throttle:60,1')
        ->withoutMiddleware([
            StartSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
        ])
        ->name('customer.wallet.payments.callback');

    Route::middleware('auth:customer')->group(function () use ($customerHome) {
        Route::prefix('colocation')->name('customer.colocation.')->middleware('no-store')->group(function (): void {
            Route::get('/', [CustomerColocationController::class, 'index'])->name('index');
            Route::get('plans/{plan:uuid}', [CustomerColocationController::class, 'checkout'])->name('checkout');
            Route::post('plans/{plan:uuid}', [CustomerColocationController::class, 'store'])->middleware('throttle:15,1')->name('store');
            Route::get('invoices', [CustomerColocationController::class, 'invoices'])->name('invoices.index');
            Route::get('invoices/{invoice}', [CustomerColocationController::class, 'invoice'])->name('invoices.show');
            Route::post('invoices/{invoice}/pay', [CustomerColocationController::class, 'pay'])->middleware('throttle:10,1')->name('invoices.pay');
            Route::get('services/{service:uuid}', [CustomerColocationController::class, 'show'])->name('show');
            Route::post('services/{service:uuid}/cancel', [CustomerColocationController::class, 'cancel'])->name('cancel');
        });
        Route::middleware([EnsureDomainManagementAccess::class, 'no-store'])->group(function (): void {
            Route::get('domains', [DomainController::class, 'index'])->name('customer.domains.index');
            Route::get('domains/register', [DomainController::class, 'register'])->name('customer.domains.register');
            Route::post('domains/orders', [DomainCheckoutController::class, 'store'])->middleware('throttle:15,1')->name('customer.domains.orders.store');
            Route::get('domains/orders/{order:uuid}', [DomainCheckoutController::class, 'show'])->name('customer.domains.orders.show');
            Route::patch('domains/orders/{order:uuid}', [DomainCheckoutController::class, 'save'])->middleware('throttle:15,1')->name('customer.domains.orders.save');
            Route::post('domains/orders/{order:uuid}/pay', [DomainCheckoutController::class, 'pay'])->middleware('throttle:10,1')->name('customer.domains.orders.pay');
            Route::post('domains/orders/{order:uuid}/refresh', [DomainCheckoutController::class, 'refresh'])->name('customer.domains.orders.refresh');
            Route::post('domains/orders/{order:uuid}/cancel', [DomainCheckoutController::class, 'cancel'])->name('customer.domains.orders.cancel');
            Route::get('domains/orders/{order:uuid}/invoice', [DomainCheckoutController::class, 'invoice'])->name('customer.domains.orders.invoice');
            Route::get('domains/{domain:uuid}', [ManagedDomainController::class, 'show'])->name('customer.domains.show');
            Route::patch('domains/{domain:uuid}/nameservers', [ManagedDomainController::class, 'nameservers'])->middleware('throttle:5,1')->name('customer.domains.nameservers');
            Route::patch('domains/{domain:uuid}/auto-renew', [ManagedDomainController::class, 'autoRenew'])->name('customer.domains.auto-renew');
            Route::post('domains/{domain:uuid}/renew', [DomainCheckoutController::class, 'renew'])->name('customer.domains.renew');

            Route::post('domains/check', [DomainController::class, 'check'])->middleware('throttle:15,1')->name('customer.domains.check');
        });
        Route::get($customerHome, DashboardController::class)->name('dashboard');
        Route::get('profile/corporate/create', [CustomerCorporateController::class, 'create'])->middleware('no-store')->name('customer.corporate.create');
        Route::patch('profile/corporate/{corporate}', [CustomerCorporateController::class, 'save'])->middleware('throttle:corporate-submit')->name('customer.corporate.save');
        Route::delete('profile/corporate/{corporate}', [CustomerCorporateController::class, 'discard'])->name('customer.corporate.discard');
        Route::post('profile/corporate', [CustomerCorporateController::class, 'start'])->middleware('throttle:corporate-start')->name('customer.corporate.start');
        Route::get('profile/corporate/{corporate}', [CustomerCorporateController::class, 'show'])->middleware('no-store')->name('customer.corporate.show');
        Route::post('profile/corporate/{corporate}', [CustomerCorporateController::class, 'submit'])->middleware('throttle:corporate-submit')->name('customer.corporate.submit');
        Route::get('profile/corporate-documents/{document}', [CustomerCorporateController::class, 'document'])->middleware('no-store')->name('customer.corporate.document');
        Route::get('profile', [ProfileController::class, 'show'])->name('customer.profile.show');
        Route::get('profile/notifications', [NotificationPreferenceController::class, 'edit'])->name('customer.notification-preferences.edit');
        Route::patch('profile/notifications', [NotificationPreferenceController::class, 'update'])->name('customer.notification-preferences.update');
        Route::get('notifications', [CustomerNotificationController::class, 'index'])->name('customer.notifications.index');
        Route::post('notifications/mark-all-read', [CustomerNotificationController::class, 'markAllRead'])->name('customer.notifications.mark-all-read');
        Route::post('notifications/{notification}/read', [CustomerNotificationController::class, 'markRead'])->name('customer.notifications.read');
        Route::post('profile/api-tokens', [ApiTokenController::class, 'store'])->name('customer.profile.api-tokens.store');
        Route::delete('profile/api-tokens/{token}', [ApiTokenController::class, 'destroy'])->name('customer.profile.api-tokens.destroy');
        Route::patch('profile/national-code', [ProfileController::class, 'updateNationalCode'])->name('customer.profile.national-code.update');
        Route::prefix('cloud-dns')->name('customer.cloud-dns.')->middleware('no-store')->group(function (): void {
            $controller = App\Http\Controllers\Customer\CloudDnsController::class;
            Route::get('/', [$controller, 'index'])->name('index');
            Route::post('/', [$controller, 'store'])->middleware('throttle:10,1')->name('store');
            Route::get('{zone}', [$controller, 'show'])->name('show');
            Route::get('{zone}/management', [$controller, 'management'])->name('management');
            Route::get('{zone}/status', [$controller, 'status'])->middleware('throttle:60,1')->name('status');
            Route::post('{zone}/import/preview', [$controller, 'previewImport'])->middleware('throttle:10,1')->name('import.preview');
            Route::post('{zone}/verify', [$controller, 'verify'])->middleware('throttle:5,1')->name('verify');
            Route::post('{zone}/check', [$controller, 'check'])->middleware('throttle:5,1')->name('check');
            Route::post('{zone}/records', [$controller, 'records'])->middleware('throttle:60,1')->name('records');
            Route::delete('{zone}/records/{record}', [$controller, 'deleteRecord'])->name('records.destroy');
            Route::post('{zone}/import', [$controller, 'import'])->middleware('throttle:10,1')->name('import');
            Route::get('{zone}/export', [$controller, 'export'])->name('export');
            Route::delete('{zone}', [$controller, 'destroy'])->name('destroy');
        });

        Route::get('storage', [StorageController::class, 'index'])->name('customer.storage.index');
        Route::post('storage/buckets', [StorageController::class, 'storeBucket'])->name('customer.storage.buckets.store');
        Route::delete('storage/buckets/{bucket}', [StorageController::class, 'destroyBucket'])->name('customer.storage.buckets.destroy');
        Route::post('storage/access-keys', [StorageController::class, 'storeAccessKey'])->name('customer.storage.access-keys.store');
        Route::delete('storage/access-keys/{key}', [StorageController::class, 'destroyAccessKey'])->name('customer.storage.access-keys.destroy');
        Route::post('projects/switch', [ProjectController::class, 'switch'])->name('customer.projects.switch');
        Route::get('projects/{project}/enter', [ProjectController::class, 'enter'])->name('customer.projects.enter');
        Route::get('projects', [ProjectController::class, 'index'])->name('customer.projects.index');
        Route::post('projects', [ProjectController::class, 'store'])->name('customer.projects.store');
        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('customer.projects.show');
        Route::get('projects/{project}/proforma', [ProjectController::class, 'proforma'])->middleware('no-store')->name('customer.projects.proforma');
        Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('customer.projects.update');
        Route::patch('projects/{project}/wallet-alerts', [ProjectController::class, 'updateWalletAlerts'])->name('customer.projects.wallet-alerts.update');
        Route::patch('projects/{project}/default', [ProjectController::class, 'setDefault'])->name('customer.projects.default');
        Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('customer.projects.destroy');
        Route::post('projects/{project}/members', [ProjectController::class, 'storeMember'])->name('customer.projects.members.store');
        Route::patch('projects/{project}/members/{member}', [ProjectController::class, 'updateMember'])->name('customer.projects.members.update');
        Route::delete('projects/{project}/members/{member}', [ProjectController::class, 'destroyMember'])->name('customer.projects.members.destroy');

        Route::middleware('customer.vm.access')->group(function (): void {
            Route::get('network', [NetworkUsageController::class, 'index'])->name('customer.network.index');
            Route::get('servers/{virtualMachine}/network', [NetworkUsageController::class, 'show'])->middleware('cache.headers:no_store;private')->name('customer.network.show');
            Route::get('servers', [ServerController::class, 'index'])->middleware('cache.headers:no_store;private')->name('customer.servers.index');
            Route::get('servers/create', [ServerController::class, 'create'])->name('customer.servers.create');
            Route::post('servers', [ServerController::class, 'store'])->name('customer.servers.store');
            Route::get('servers/statuses', [ServerController::class, 'statuses'])->name('customer.servers.statuses');
            Route::get('servers/{virtualMachine}/console', [ServerConsoleController::class, 'show'])->name('customer.servers.console.show');
            Route::get('servers/{virtualMachine}/console/session', [ServerConsoleController::class, 'redirectSession'])->name('customer.servers.console.session.redirect');
            Route::post('servers/{virtualMachine}/console/session', [ServerConsoleController::class, 'session'])->name('customer.servers.console.session');
            Route::post('servers/{virtualMachine}/reset-password', [ServerController::class, 'resetPassword'])->middleware('throttle:3,1')->name('customer.servers.reset-password');
            Route::post('servers/{virtualMachine}/rebuild', [ServerController::class, 'rebuild'])->name('customer.servers.rebuild');
            Route::post('servers/{virtualMachine}/start', [ServerController::class, 'start'])->name('customer.servers.start');
            Route::post('servers/{virtualMachine}/force-stop', [ServerController::class, 'forceStop'])->name('customer.servers.force-stop');
            Route::post('servers/{virtualMachine}/stop', [ServerController::class, 'stop'])->name('customer.servers.stop');
            Route::post('servers/{virtualMachine}/restart', [ServerController::class, 'restart'])->name('customer.servers.restart');
            Route::patch('servers/{virtualMachine}/display-name', [ServerController::class, 'updateDisplayName'])->name('customer.servers.display-name.update');
            Route::get('servers/{virtualMachine}', [ServerController::class, 'show'])->middleware('cache.headers:no_store;private')->name('customer.servers.show');
            Route::get('servers/{virtualMachine}/{tab}', [ServerController::class, 'tab'])
                ->whereIn('tab', ['resources', 'billing', 'upgrade', 'rebuild', 'delete', 'activity'])
                ->middleware('cache.headers:no_store;private')->name('customer.servers.tab');
            Route::post('servers/{virtualMachine}/upgrades/bundle', [VmUpgradeController::class, 'storeBundle'])->name('customer.servers.upgrades.bundle.store');
            Route::post('servers/{virtualMachine}/upgrades/extra-disk', [VmUpgradeController::class, 'storeExtraDisk'])->name('customer.servers.upgrades.extra-disk.store');
            Route::delete('servers/{virtualMachine}', [ServerController::class, 'destroy'])->name('customer.servers.destroy');
            Route::get('backups', [BackupController::class, 'index'])->name('customer.backups.index');
            Route::post('backups/servers/{virtualMachine}', [BackupController::class, 'storeManual'])->name('customer.backups.manual.store');
            Route::patch('backups/servers/{virtualMachine}/policy', [BackupController::class, 'updatePolicy'])->name('customer.backups.policy.update');
            Route::get('monitoring', [MonitoringController::class, 'index'])->name('customer.monitoring.index');
            Route::get('monitoring/servers/{virtualMachine}/metrics', [MonitoringController::class, 'metrics'])->name('customer.monitoring.metrics');
        });
        Route::post('tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('customer.tickets.reply');
        Route::post('tickets/{ticket}/seen', [TicketController::class, 'seen'])->name('customer.tickets.seen');
        Route::patch('tickets/{ticket}/close', [TicketController::class, 'close'])->name('customer.tickets.close');
        Route::get('tickets/{ticket}/attachments/{attachment}', [TicketAttachmentController::class, 'show'])->name('customer.tickets.attachments.show');
        Route::resource('tickets', TicketController::class)->only(['index', 'create', 'store', 'show'])->names('customer.tickets');
        Route::get('wallet/recover/{workspace}', [ProjectController::class, 'recover'])->name('customer.wallet.recover');
        Route::post('wallet/payments/{payment}/reconcile', [PaymentController::class, 'reconcile'])
            ->middleware('throttle:10,1')->name('customer.wallet.payments.reconcile');
        Route::get('wallet', [CustomerWalletController::class, 'show'])->name('customer.wallet.show');
        Route::get('wallet/transactions', [CustomerWalletController::class, 'transactionsJson'])->name('customer.wallet.transactions.json');
        Route::post('wallet/top-ups', [PaymentController::class, 'storeTopUp'])->name('customer.wallet.topups.store');
        Route::post('wallet/gift-cards/preview', [GiftCardController::class, 'preview'])->middleware('no-store')->name('customer.gift-cards.preview');
        Route::post('wallet/gift-cards/redeem', [GiftCardController::class, 'redeem'])->name('customer.gift-cards.redeem');
        Route::get('wallet/payments/{payment}/gateway', [PaymentController::class, 'showGateway'])->name('customer.wallet.payments.gateway.show');
        Route::post('wallet/payments/{payment}/gateway', [PaymentController::class, 'submitGateway'])->name('customer.wallet.payments.gateway.store');

        Route::get('payments/{payment}/receipt', [PaymentReceiptController::class, 'show'])->name('customer.payments.receipt.show');

        Route::get('invoices', [InvoiceController::class, 'index'])->name('customer.invoices.index');
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('customer.invoices.show');

        Route::prefix('reseller')->name('customer.reseller.')->middleware('reseller.active')->group(function (): void {
            Route::get('/', [CustomerResellerController::class, 'index'])->name('dashboard');
            Route::get('/customers', [CustomerResellerController::class, 'customers'])->name('customers');
            Route::get('/commissions', [CustomerResellerController::class, 'commissions'])->name('commissions');
            Route::get('/referral', [CustomerResellerController::class, 'referralLink'])->name('referral');
            Route::get('/withdrawals', [CustomerResellerController::class, 'withdrawals'])->name('withdrawals');
            Route::post('/withdrawals', [CustomerResellerController::class, 'storeWithdrawal'])->name('withdrawals.store');
        });
    });
};

Route::domain($customerDomain)->middleware('portal.host:customer')->group($customerRoutes);

foreach ($customerAliasDomains as $domain) {
    $aliasName = 'customer.alias.'.str_replace(['.', '-'], '_', $domain).'.';

    Route::domain($domain)
        ->name($aliasName)
        ->middleware('portal.host:customer')
        ->group($customerRoutes);
}

Route::get('/', function (WalletService $wallets, MarketingPosts $posts) {
    return view('home', [
        'bundles' => VmBundle::query()
            ->where('is_active', true)
            ->where('show_on_marketing', true)
            ->orderBy('sort_order')
            ->orderBy('monthly_price')
            ->get(),
        'wallets' => $wallets,
        'latestPosts' => $posts->latest(),
    ]);
})->middleware('no-store')->name('home');

Route::post('/domains/check', DomainSearchController::class)
    ->middleware(['no-store', 'throttle:public-domain-search'])
    ->name('marketing.domains.check');

Route::redirect('/preview/home', '/')->name('preview.home');

Route::get('/e', [ElecompController::class, 'index'])->middleware('no-store')->name('elecomp');
Route::post('/e/claim', [ElecompController::class, 'claim'])->middleware('no-store')->name('elecomp.claim');

Route::get('/pricing', function (WalletService $wallets) {
    return view('pricing', [
        'bundles' => VmBundle::query()
            ->where('is_active', true)
            ->where('show_on_marketing', true)
            ->orderBy('sort_order')
            ->orderBy('monthly_price')
            ->get(),
        'wallets' => $wallets,
    ]);
})->name('pricing');

Route::get('/solutions', function (WalletService $wallets) {
    return view('solutions', [
        'bundles' => VmBundle::query()
            ->where('is_active', true)
            ->where('show_on_marketing', true)
            ->orderBy('sort_order')
            ->orderBy('monthly_price')
            ->get(),
        'wallets' => $wallets,
    ]);
})->name('solutions');

foreach (['cloud', 'domains', 'dns'] as $service) {
    Route::get('/solutions/'.$service, fn () => view('solutions-service', [
        'service' => config('solutions.'.$service),
    ]))->name('solutions.'.$service);
}

Route::get('/solutions/co-location', fn () => view('solutions-colocation'))
    ->name('solutions.colocation');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

Route::get('/changelog', function () {
    if (Auth::guard('admin')->check()) {
        return redirect()->route(AdminAccess::landingRoute(Auth::guard('admin')->user()));
    }

    if (Auth::guard('customer')->check()) {
        return redirect()->route('dashboard');
    }

    return view('changelog');
})->name('changelog');
Route::get('/status', StatusController::class)->name('status');

Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
Route::get('/incidents/{slug}', [IncidentController::class, 'show'])->name('incidents.show');
Route::get('/blog', [BlogController::class, 'index'])->name('blog');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

Route::get('/contact', [ContactController::class, 'create'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->name('contact.store');

Route::get('/api-docs', fn () => view('api-docs'))->name('api.documentation');

Route::get('/api-docs/plans', PlanCatalogDocumentationController::class)
    ->middleware(['no-store', 'signed'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('api.plans.documentation');

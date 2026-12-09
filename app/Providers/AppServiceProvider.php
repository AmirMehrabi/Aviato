<?php

namespace App\Providers;

use App\Models\AdminDashboardWarningPreference;
use App\Models\AppSetting;
use App\Models\NetworkUsageBucket;
use App\Models\Payment;
use App\Models\ProxmoxServer;
use App\Models\ResourceRate;
use App\Models\Ticket;
use App\Models\UsageSettlement;
use App\Models\VirtualMachine;
use App\Models\VmBackup;
use App\Models\VmBundle;
use App\Models\VmBundleLocationMapping;
use App\Models\VmDisk;
use App\Models\VmNetworkBillingPeriod;
use App\Models\VmUpgradeOrder;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\MeteringInventoryService;
use App\Services\Notifications\NotificationEventSubscriber;
use App\Services\Payments\DummyPaymentGateway;
use App\Services\Payments\HesabroPaymentGateway;
use App\Services\Payments\MellatClientInterface;
use App\Services\Payments\MellatPaymentGateway;
use App\Services\Payments\MellatSoapClient;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\ZibalPaymentGateway;
use App\Services\PortalCache;
use App\Services\SettingsMailManager;
use App\Support\AdminAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend('mail.manager', fn ($manager, $app) => new SettingsMailManager($app));
        $this->app->bind(MellatClientInterface::class, MellatSoapClient::class);
        $this->app->singleton(PaymentGatewayManager::class, function ($app): PaymentGatewayManager {
            return new PaymentGatewayManager($app, [
                'mellat' => MellatPaymentGateway::class,
                'hesabro' => HesabroPaymentGateway::class,
                'zibal' => ZibalPaymentGateway::class,
                'dummy' => DummyPaymentGateway::class,
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('public-plan-catalog', fn (Request $request) => Limit::perMinute(30)
            ->by($request->ip())
            ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Too Many Attempts.'], 429, $headers + [
                'Access-Control-Expose-Headers' => 'Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset',
                'Cache-Control' => 'no-store',
            ])));

        RateLimiter::for('public-domain-search', fn (Request $request) => [
            Limit::perMinute(10)->by('domain-search-minute:'.$request->ip()),
            Limit::perHour(60)->by('domain-search-hour:'.$request->ip()),
        ]);

        RateLimiter::for('corporate-start', fn (Request $request) => Limit::perHour(5)->by($request->user('customer')->id));
        RateLimiter::for('corporate-submit', fn (Request $request) => Limit::perHour(10)->by($request->user('customer')->id));

        app(NotificationEventSubscriber::class)->register();
        // Rotate immediately for this process and again after commit, so a reader
        // cannot retain a snapshot built before the transaction became visible.
        $invalidate = function (Model $model, array $scopes): void {
            app(PortalCache::class)->invalidate($scopes);
            if ($model->getConnection()->transactionLevel() > 0) {
                $model->getConnection()->afterCommit(fn () => app(PortalCache::class)->invalidate($scopes));
            }
        };
        foreach ([
            Payment::class => ['admin'],
            Wallet::class => ['admin'],
            WalletTransaction::class => ['admin'],
            UsageSettlement::class => ['admin'],
            VirtualMachine::class => ['admin', 'customer'],
            VmDisk::class => ['customer'],
            VmBackup::class => ['admin'],
            VmUpgradeOrder::class => ['admin'],
            ProxmoxServer::class => ['admin'],
            Ticket::class => ['admin'],
            ResourceRate::class => ['customer'],
            VmBundle::class => ['customer'],
            VmBundleLocationMapping::class => ['customer'],
            AppSetting::class => ['admin', 'customer'],
            VmNetworkBillingPeriod::class => ['network'],
            NetworkUsageBucket::class => ['network'],
            AdminDashboardWarningPreference::class => ['admin'],
        ] as $model => $scopes) {
            $model::saved(fn (Model $record) => $invalidate($record, $scopes));
            $model::deleted(fn (Model $record) => $invalidate($record, $scopes));
        }

        Blade::if('adminAbility', fn (string $ability): bool => auth('admin')->user()?->allows($ability) ?? false);
        Blade::if('adminRoute', fn (string $name): bool => auth('admin')->user() && AdminAccess::canVisit(auth('admin')->user(), $name));

        $sync = function (VirtualMachine $vm): void {
            if (Schema::hasTable('metering_inventory_assignments')) {
                app(MeteringInventoryService::class)->syncVm($vm->fresh()->load('reservedIpAddress'));
            }
        };
        VirtualMachine::saved($sync);
        VirtualMachine::deleting(function (VirtualMachine $vm): void {
            if (Schema::hasTable('metering_inventory_assignments')) {
                app(MeteringInventoryService::class)->closeVm($vm);
            }
        });
    }
}

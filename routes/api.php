<?php

use App\Http\Controllers\Admin\ProxmoxServerController;
use App\Http\Controllers\Api\HesabroTestCallbackController;
use App\Http\Controllers\Api\IpdrDeliveryController;
use App\Http\Controllers\Api\MeteringInventoryController;
use App\Http\Controllers\Api\PlanCatalogController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\VirtualMachineController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Middleware\IpdrIntegrationAuth;
use Illuminate\Support\Facades\Route;

Route::get('v1/plans', PlanCatalogController::class)
    ->middleware('throttle:public-plan-catalog')
    ->name('api.v1.plans.index');

Route::match(['GET', 'POST'], 'v1/hesabro/wallet/callback', [HesabroTestCallbackController::class, 'preview'])
    ->middleware('throttle:30,1');

Route::match(['GET', 'POST'], 'v1/hesabro/wallet/callback/{token}', HesabroTestCallbackController::class)
    ->whereUuid('token')
    ->middleware('throttle:30,1');

Route::prefix('internal/v1/metering/inventory')->middleware(['metering.inventory.auth', 'throttle:120,1'])->group(function (): void {
    Route::get('/', [MeteringInventoryController::class, 'changes']);
    Route::get('/snapshot', [MeteringInventoryController::class, 'snapshot']);
});

Route::post('internal/v1/metering/usage', IpdrDeliveryController::class)
    ->middleware([IpdrIntegrationAuth::class, 'throttle:120,1']);

Route::prefix('v1')->middleware(['api.audit', 'auth:sanctum', 'throttle:60,1'])->group(function (): void {
    Route::get('projects', [ProjectController::class, 'index'])->middleware('abilities:vm:read')->name('api.v1.projects.index');

    Route::prefix('projects/{project}/wallet')->middleware('abilities:wallet:read')->group(function (): void {
        Route::get('/', [WalletController::class, 'show'])->name('api.v1.wallet.show');
        Route::get('transactions', [WalletController::class, 'transactions'])->name('api.v1.wallet.transactions');
        Route::get('transactions/{transaction}', [WalletController::class, 'transaction'])->name('api.v1.wallet.transaction');
    });

    Route::prefix('projects/{project}/virtual-machines')->group(function (): void {
        Route::get('options', [VirtualMachineController::class, 'options'])
            ->middleware('abilities:vm:read')
            ->name('api.v1.virtual-machines.options');
        Route::get('/', [VirtualMachineController::class, 'index'])
            ->middleware('abilities:vm:read')
            ->name('api.v1.virtual-machines.index');
        Route::get('{virtual_machine}', [VirtualMachineController::class, 'show'])
            ->middleware('abilities:vm:read')
            ->name('api.v1.virtual-machines.show');
        Route::get('{virtual_machine}/network-usage', [VirtualMachineController::class, 'networkUsage'])
            ->middleware('abilities:vm:read')->name('api.v1.virtual-machines.network-usage.show');
        Route::get('{virtual_machine}/network-usage/periods', [VirtualMachineController::class, 'networkPeriods'])
            ->middleware('abilities:vm:read')->name('api.v1.virtual-machines.network-usage.periods.index');
        Route::post('{virtual_machine}/operations', [VirtualMachineController::class, 'storeOperation'])
            ->middleware('abilities:vm:operate')->name('api.v1.virtual-machines.operations.store');
        Route::get('{virtual_machine}/operations/{operation}', [VirtualMachineController::class, 'showOperation'])
            ->whereNumber('operation')->middleware('abilities:vm:read')->name('api.v1.virtual-machines.operations.show');
        Route::post('/', [VirtualMachineController::class, 'store'])
            ->middleware('abilities:vm:create')
            ->name('api.v1.virtual-machines.store');
        Route::delete('{virtual_machine}', [VirtualMachineController::class, 'destroy'])
            ->middleware('abilities:vm:delete')
            ->name('api.v1.virtual-machines.destroy');
    });
});

Route::domain(config('portals.admin.domain'))
    ->middleware(['web', 'portal.host:admin', 'auth:admin', 'admin.active', 'admin.audit', 'admin.route-access'])
    ->name('api.admin.')
    ->group(function () {
        Route::apiResource('proxmox-servers', ProxmoxServerController::class)
            ->parameters(['proxmox-servers' => 'proxmoxServer']);
    });

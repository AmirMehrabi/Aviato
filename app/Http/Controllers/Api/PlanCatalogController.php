<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\VmBundle;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class PlanCatalogController extends Controller
{
    private const CACHE_SECONDS = 60;

    public function __invoke(): JsonResponse
    {
        $catalog = Cache::remember('api.v1.plan-catalog', self::CACHE_SECONDS, fn (): array => [
            'data' => VmBundle::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('monthly_price')
                ->orderBy('id')
                ->get()
                ->map(fn (VmBundle $bundle): array => [
                    'id' => $bundle->id,
                    'slug' => $bundle->slug,
                    'name' => $bundle->name,
                    'description' => $bundle->description,
                    'cpu_cores' => $bundle->cpu_cores,
                    'ram_gb' => $bundle->ram_gb,
                    'disk_gb' => $bundle->disk_gb,
                    'ip_count' => $bundle->ip_count,
                    'monthly_price' => $bundle->monthly_price,
                    'hourly_price' => $bundle->hourly_price,
                    'stopped_monthly_price' => $bundle->stopped_monthly_price,
                    'network' => $bundle->network_accounting_enabled ? [
                        'included_bytes' => $bundle->network_included_bytes_monthly,
                        'direction' => $bundle->network_usage_direction,
                        'price_per_unit' => $bundle->network_overage_price,
                        'price_unit_bytes' => $bundle->network_overage_price_unit_bytes,
                        'timezone' => $bundle->network_billing_timezone,
                    ] : null,
                ])->all(),
            'meta' => ['currency' => AppSetting::currency()],
        ]);

        return response()->json($catalog)
            ->header('Access-Control-Expose-Headers', 'X-RateLimit-Limit, X-RateLimit-Remaining')
            ->setPrivate()
            ->setMaxAge(self::CACHE_SECONDS);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\VmBundle;
use Dedoc\Scramble\Scramble;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PlanCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_list_all_active_cloud_plans_in_catalog_order(): void
    {
        AppSetting::setValue(AppSetting::BILLING_CURRENCY, 'IRT');
        $expensive = $this->plan('premium', ['monthly_price' => 1460000]);
        $hidden = $this->plan('hidden', [
            'show_on_marketing' => false,
            'stopped_monthly_price' => 125000,
            'network_accounting_enabled' => true,
        ]);
        $tied = $this->plan('standard');
        $first = $this->plan('featured', ['sort_order' => 0, 'monthly_price' => 2190000]);
        $this->plan('inactive', ['is_active' => false, 'sort_order' => 0]);

        $response = $this->get('/api/v1/plans')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, private')
            ->assertJsonPath('meta.currency', 'IRT');

        $this->assertSame([$first->id, $hidden->id, $tied->id, $expensive->id], array_column($response->json('data'), 'id'));
        $this->assertSame([
            'id' => $hidden->id,
            'slug' => 'hidden',
            'name' => 'hidden',
            'description' => null,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'ip_count' => 1,
            'monthly_price' => 730000,
            'hourly_price' => '1000.000000',
            'stopped_monthly_price' => 125000,
            'network' => [
                'included_bytes' => 1099511627776,
                'direction' => 'both',
                'price_per_unit' => 9000,
                'price_unit_bytes' => 1073741824,
                'timezone' => 'Asia/Tehran',
            ],
        ], $response->json('data.1'));
        $response->assertJsonPath('data.2.network', null)->assertJsonPath('data.2.stopped_monthly_price', null);
    }

    public function test_empty_catalog_is_cached_for_sixty_seconds(): void
    {
        $this->freezeSecond();
        $this->getJson('/api/v1/plans')->assertOk()->assertExactJson(['data' => [], 'meta' => ['currency' => 'IRR']]);
        $plan = $this->plan('new');

        $this->travel(59)->seconds();
        $this->getJson('/api/v1/plans')->assertJsonCount(0, 'data');

        $this->travel(2)->seconds();
        $this->getJson('/api/v1/plans')->assertJsonPath('data.0.id', $plan->id);
    }

    public function test_cross_origin_callers_can_read_rate_limit_headers_and_each_ip_has_its_own_budget(): void
    {
        $this->withHeaders(['Origin' => 'https://prices.example'])
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        $this->options('/api/v1/plans', [], ['Access-Control-Request-Method' => 'GET'])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        for ($count = 1; $count <= 30; $count++) {
            $this->get('/api/v1/plans')->assertOk()
                ->assertHeader('Access-Control-Allow-Origin', '*')
                ->assertHeader('Access-Control-Expose-Headers', 'X-RateLimit-Limit, X-RateLimit-Remaining')
                ->assertHeader('X-RateLimit-Limit', '30')
                ->assertHeader('X-RateLimit-Remaining', (string) (30 - $count));
        }

        $limited = $this->get('/api/v1/plans')->assertTooManyRequests()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset')
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Reset')
            ->assertJsonPath('error.code', 'rate_limited');
        $this->assertTrue($limited->headers->hasCacheControlDirective('no-store'));

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])->get('/api/v1/plans')
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '29');
    }

    public function test_only_current_unexpired_signed_links_open_the_private_documentation(): void
    {
        $this->freezeSecond();
        $revision = ['revision' => config('plan-catalog.docs_revision')];
        $link = URL::temporarySignedRoute('api.plans.documentation', now()->addDays(7), $revision);

        $this->artisan('api:plans-docs-link')->expectsOutput($link)->assertSuccessful();

        $docs = $this->get($link)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('GET '.route('api.v1.plans.index'))
            ->assertSee('Retry-After');
        $this->assertTrue($docs->headers->hasCacheControlDirective('no-store'));

        $this->get('/api-docs/plans')->assertForbidden();
        $this->get($link.'&extra=1')->assertForbidden();
        $this->get(URL::signedRoute('api.plans.documentation', $revision))->assertForbidden();

        config(['plan-catalog.docs_revision' => 'new-revision']);
        $this->get($link)->assertForbidden();
        config(['plan-catalog.docs_revision' => $revision['revision']]);

        $this->travel(7)->days();
        $this->travel(1)->second();
        $this->get($link)->assertForbidden();
    }

    public function test_private_docs_are_omitted_from_public_navigation_and_api_reference(): void
    {
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/api-docs/plans');
        $this->get('/pricing')->assertOk()->assertDontSee('/api-docs/plans');
        $this->get('/api-docs')->assertOk()->assertDontSee('/api-docs/plans');

        $matches = Scramble::configure()->routes();
        $this->assertFalse($matches(Route::getRoutes()->getByName('api.v1.plans.index')));
    }

    private function plan(string $slug, array $attributes = []): VmBundle
    {
        return VmBundle::create(array_replace([
            'name' => $slug,
            'slug' => $slug,
            'cpu_cores' => 2,
            'ram_gb' => 4,
            'disk_gb' => 40,
            'monthly_price' => 730000,
            'sort_order' => 1,
        ], $attributes));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\User;
use App\Services\CustomerBillingSettings;
use App\Services\WorkspaceProtectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerBillingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, true, 'boolean', 'billing');
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_PERCENTAGE, 80, 'float', 'billing');
    }

    public function test_missing_and_null_overrides_preserve_global_billing_and_rounding(): void
    {
        $customer = Customer::factory()->create();
        $service = app(CustomerBillingSettings::class);
        foreach ([null, $customer] as $owner) {
            $pricing = $service->resolve($owner);
            $this->assertSame(AppSetting::vmCreationChargeAmount(100001), $pricing->amount(100001));
            $this->assertSame(80001, $pricing->minimumBalance(100001));
            $this->assertSame(['enabled' => 'global', 'percentage' => 'global'], $pricing->sources());
        }
        $customer->billingSetting()->create([]);
        $this->assertSame(80000, $service->resolve($customer->fresh())->amount(100000));
    }

    public function test_zero_false_partial_overrides_and_reset_follow_inheritance(): void
    {
        $customer = Customer::factory()->create();
        $service = app(CustomerBillingSettings::class);
        $settings = $customer->billingSetting()->create(['vm_creation_charge_percentage' => 0]);
        $this->assertSame(0, $service->resolve($customer->fresh())->amount(100000));

        $settings->update(['vm_creation_charge_enabled' => false, 'vm_creation_charge_percentage' => null]);
        $pricing = $service->resolve($customer->fresh());
        $this->assertFalse($pricing->enabled);
        $this->assertSame(80.0, $pricing->percentage);
        $this->assertSame(0, $pricing->amount(100000));
        $this->assertSame(50000, $pricing->minimumBalance(100000));

        $settings->update(['vm_creation_charge_enabled' => null, 'vm_creation_charge_percentage' => 12.34]);
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_PERCENTAGE, 30, 'float', 'billing');
        $this->assertSame(12340, $service->resolve($customer->fresh())->amount(100000));
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, false, 'boolean', 'billing');
        $this->assertSame(0, $service->resolve($customer->fresh())->amount(100000));
        $settings->update(['vm_creation_charge_enabled' => true]);
        $this->assertSame(12340, $service->resolve($customer->fresh())->amount(100000));

        $settings->update(['vm_creation_charge_enabled' => null, 'vm_creation_charge_percentage' => null]);
        AppSetting::setValue(AppSetting::VM_CREATION_CHARGE_ENABLED, true, 'boolean', 'billing');
        $this->assertSame(30000, $service->resolve($customer->fresh())->amount(100000));
    }

    public function test_rebuild_uses_customer_creation_fee_and_workspace_multiplier(): void
    {
        $customer = Customer::factory()->create();
        $customer->billingSetting()->create(['vm_creation_charge_percentage' => 20]);
        $project = $customer->ensureDefaultProject();
        $project->forceFill(['protection_overrides' => ['vm_rebuild_fee_multiplier_percentage' => 25]])->save();
        $service = app(WorkspaceProtectionSettings::class);
        $this->assertSame(5000, $service->rebuildFee($project, 100000));
        $customer->billingSetting()->update(['vm_creation_charge_percentage' => 0]);
        $this->assertSame(0, $service->rebuildFee($project->fresh(), 100000));
    }

    public function test_admin_can_save_clear_and_audit_customer_overrides(): void
    {
        $admin = User::factory()->create();
        $customer = Customer::factory()->create();
        $url = 'https://admin.localhost/customers/'.$customer->id;
        $this->actingAs($admin, 'admin')->get($url.'?tab=settings')
            ->assertOk()->assertSee('تنظیمات مالی اختصاصی مشتری')->assertSee('80٪')->assertSee('name="top_up_bonus_percentage"', false);
        $this->patch($url.'/billing-settings', [
            'vm_creation_charge_enabled' => '0', 'vm_creation_charge_percentage' => '0',
            'top_up_bonus_percentage' => '10.25',
        ])->assertRedirect($url.'?tab=settings');
        $this->assertDatabaseHas('customer_billing_settings', [
            'customer_id' => $customer->id, 'vm_creation_charge_enabled' => 0, 'vm_creation_charge_percentage' => 0,
            'top_up_bonus_percentage' => 10.25,
        ]);
        $audit = AdminAuditLog::where('event', 'admin.customers.billing-settings.update')->firstOrFail();
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame((string) $customer->id, $audit->target_id);
        $this->assertFalse($audit->changes['billing_settings']['after']['vm_creation_charge_enabled']);
        $this->assertEquals(0, $audit->changes['billing_settings']['after']['vm_creation_charge_percentage']);
        $this->assertSame('10.25', $audit->changes['billing_settings']['after']['top_up_bonus_percentage']);
        $this->patch($url.'/billing-settings', [
            'vm_creation_charge_enabled' => '', 'vm_creation_charge_percentage' => '',
        ])->assertRedirect();
        $this->assertSame('10.25', $customer->billingSetting()->firstOrFail()->top_up_bonus_percentage);
        $this->patch($url.'/billing-settings', [
            'vm_creation_charge_enabled' => '', 'vm_creation_charge_percentage' => '', 'top_up_bonus_percentage' => '',
        ])->assertRedirect();
        $this->assertDatabaseHas('customer_billing_settings', [
            'customer_id' => $customer->id, 'vm_creation_charge_enabled' => null, 'vm_creation_charge_percentage' => null,
            'top_up_bonus_percentage' => null,
        ]);
        $this->assertSame(80000, app(CustomerBillingSettings::class)->resolve($customer->fresh())->amount(100000));
    }

    public function test_invalid_or_incomplete_settings_are_rejected(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs(User::factory()->create(), 'admin');
        foreach ([-1, 101, 'no', 1.234] as $percentage) {
            $this->patch('https://admin.localhost/customers/'.$customer->id.'/billing-settings', [
                'vm_creation_charge_enabled' => null, 'vm_creation_charge_percentage' => $percentage,
            ])->assertSessionHasErrors('vm_creation_charge_percentage');
        }
        foreach (['0', '-0.01', '100.01', '1.234', '1e1'] as $percentage) {
            $this->patch('https://admin.localhost/customers/'.$customer->id.'/billing-settings', [
                'vm_creation_charge_enabled' => null, 'vm_creation_charge_percentage' => null, 'top_up_bonus_percentage' => $percentage,
            ])->assertSessionHasErrors('top_up_bonus_percentage');
        }
        $this->patch('https://admin.localhost/customers/'.$customer->id.'/billing-settings', [])
            ->assertSessionHasErrors(['vm_creation_charge_enabled', 'vm_creation_charge_percentage']);
        $this->assertDatabaseCount('customer_billing_settings', 0);
    }

    public function test_customer_and_admin_without_billing_management_cannot_change_overrides(): void
    {
        $customer = Customer::factory()->create();
        $url = 'https://admin.localhost/customers/'.$customer->id.'/billing-settings';
        $data = ['vm_creation_charge_enabled' => false, 'vm_creation_charge_percentage' => 0, 'top_up_bonus_percentage' => 10];
        $this->actingAs($customer, 'customer')->patch($url, $data)->assertRedirect();
        $this->actingAs(User::factory()->create([
            'role' => AdminRole::Custom, 'permissions' => ['customers.read', 'customers.manage', 'billing.read'],
        ]), 'admin')->patch($url, $data)->assertForbidden();
        $this->get('https://admin.localhost/customers/'.$customer->id.'?tab=settings')
            ->assertOk()->assertSee('تنظیمات مالی اختصاصی مشتری')
            ->assertDontSee('name="vm_creation_charge_percentage"', false)
            ->assertDontSee('name="top_up_bonus_percentage"', false);
        $this->assertDatabaseCount('customer_billing_settings', 0);
    }
}

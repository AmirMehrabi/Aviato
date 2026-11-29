<?php

namespace Tests\Feature;

use App\Models\Customer;
use Tests\TestCase;

class ChangelogPageTest extends TestCase
{
    public function test_guest_can_view_the_changelog_page(): void
    {
        $this->get('/changelog')
            ->assertOk()
            ->assertSeeInOrder(['نسخه 1.5.0', 'نسخه 1.4.0', 'نسخه 1.3.5', 'نسخه 1.2.0', 'نسخه 1.1.0'])
            ->assertSee('یکشنبه هشتم آذر ۱۴۰۵')
            ->assertSee('نمودار ترافیک سرور، پیش‌فاکتور فضای کاری و مدیریت آسان‌تر دامنه')
            ->assertSee('دوشنبه هجدهم آبان ۱۴۰۵')
            ->assertSee('کنسول سرور')
            ->assertSee('شارژ کیف پول و شفافیت هزینه‌ها')
            ->assertSee('دوشنبه یازدهم آبان ۱۴۰۵')
            ->assertSee('مدیریت DNS و دامنه')
            ->assertSee('حساب حقوقی و صورتحساب‌ها')
            ->assertSee('سفارش و پرداخت کولوکیشن')
            ->assertSee('دوشنبه ششم مهر ۱۴۰۵')
            ->assertSee('درصدهای پیش‌فرض ۱۵، ۱۰ و ۵ هستند')
            ->assertSee('نسخه 1.0.0')
            ->assertSee('نسخه 0.9.9')
            ->assertSee('پنج‌شنبه پانزدهم مرداد ۱۴۰۵')
            ->assertSee('نسخه 0.8.5')
            ->assertSee('نسخه 0.8.6');
    }

    public function test_authenticated_customer_is_redirected_away_from_the_changelog_page(): void
    {
        $customer = new Customer;

        $this->actingAs($customer, 'customer')
            ->get('/changelog')
            ->assertRedirectToRoute('dashboard');
    }
}

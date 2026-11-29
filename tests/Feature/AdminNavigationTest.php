<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TicketDatabaseNotification;
use App\Support\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_main_sidebar_keeps_daily_destinations_visible_and_moves_tools_to_secondary_panels(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin, 'admin');
        $groups = collect(AdminNavigation::groups($admin))->keyBy('id');
        $this->assertContains('admin.corporate.index', array_column($groups['support']['items'], 'route'));
        $this->assertNotContains('admin.corporate.index', array_column($groups['customers']['items'], 'route'));

        $response = $this->get('https://admin.localhost/profile')->assertOk()
            ->assertSee('data-initial-panel="main"', false);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(14, $xpath->query('//*[@id="admin-nav-main"]//a')->length);
        $this->assertSame(5, $xpath->query('//*[@id="admin-nav-main"]//button[@aria-controls]')->length);
        $main = $document->saveHTML($document->getElementById('admin-nav-main'));
        foreach (['admin.corporate.index', 'admin.customers.index', 'admin.projects.index', 'admin.resellers.index',
            'admin.cloud-dns.index', 'admin.virtual-machines.index', 'admin.tickets.index', 'admin.incidents.index',
            'admin.billing.overview', 'admin.billing.invoices.index', 'admin.billing.payments.index',
            'admin.billing.wallets.index', 'admin.billing.transactions.index'] as $route) {
            $this->assertStringContainsString('href="'.route($route).'"', $main);
        }
        foreach (['admin.proxmox-servers.index', 'admin.billing.rates.index', 'admin.users.index'] as $route) {
            $this->assertStringNotContainsString('href="'.route($route).'"', $main);
        }
        $this->assertStringContainsString('href="'.route('admin.colocation.index').'"', $document->saveHTML($document->getElementById('admin-nav-billing-tools')));
        foreach (['infrastructure' => 6, 'support-settings' => 2, 'billing-tools' => 3, 'sales' => 3, 'administration' => 4] as $panel => $count) {
            $this->assertSame($count, $xpath->query('//*[@id="admin-nav-'.$panel.'"]//a')->length);
            $this->assertStringContainsString('منوی اصلی', $document->saveHTML($document->getElementById('admin-nav-'.$panel)));
        }
    }

    public function test_secondary_destination_opens_its_panel_and_highlights_the_current_page(): void
    {
        $this->actingAs(User::factory()->create(), 'admin');

        $response = $this->get('https://admin.localhost/billing/bundles')->assertOk()
            ->assertSee('data-initial-panel="sales"', false)
            ->assertSee('background-color: #073C8C', false);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $active = $xpath->query('//*[@id="admin-nav-sales"]//a[@aria-current="page"]');
        $this->assertSame(1, $active->length);
        $this->assertSame(route('admin.billing.bundles.index'), $active->item(0)->getAttribute('href'));
        $this->assertStringNotContainsString('adminNavGroup', $response->getContent());
    }

    public function test_sidebar_account_dropdown_is_inside_the_scrollable_area_and_preserves_secure_logout(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Navigation Admin']), 'admin');

        $response = $this->get('https://admin.localhost/profile')->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $toggle = $xpath->query('//*[@x-ref="adminSidebar"]//button[@aria-controls="sidebar-account-dropdown"]');
        $this->assertSame(1, $toggle->length);
        $this->assertStringContainsString('Navigation Admin', $toggle->item(0)->textContent);
        $dropdown = $document->getElementById('sidebar-account-dropdown');
        $this->assertSame(route('admin.profile.edit'), $xpath->query('.//a', $dropdown)->item(0)->getAttribute('href'));
        $logout = $xpath->query('.//form', $dropdown)->item(0);
        $this->assertSame('POST', $logout->getAttribute('method'));
        $this->assertSame(route('admin.logout'), $logout->getAttribute('action'));
        $this->assertSame(csrf_token(), $xpath->query('.//input[@name="_token"]', $logout)->item(0)->getAttribute('value'));
    }

    public function test_page_search_supports_english_and_persian_navigation_terms(): void
    {
        $this->actingAs(User::factory()->create(), 'admin');

        foreach (['pricing', 'قیمت', 'تعرفه'] as $query) {
            $this->getJson('https://admin.localhost/search?q='.urlencode($query))
                ->assertOk()
                ->assertJsonPath('groups.0.label', 'صفحات مدیریت')
                ->assertJsonPath('groups.0.items.0.title', 'قیمت منابع')
                ->assertJsonPath('groups.0.items.0.subtitle', 'طرح‌ها و پروموشن‌ها')
                ->assertJsonPath('groups.0.items.0.url', route('admin.billing.rates.index'));
        }
    }

    public function test_restricted_admin_cannot_discover_unauthorized_pages_or_empty_groups(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => AdminRole::Custom,
            'permissions' => ['tickets.read'],
        ]), 'admin');

        $this->get('https://admin.localhost/profile')->assertOk()
            ->assertSee('پشتیبانی و رخدادها')
            ->assertDontSee('id="admin-nav-finance"', false)
            ->assertDontSee('id="admin-nav-sales"', false)
            ->assertDontSee('تنظیمات پشتیبانی');
        $this->getJson('https://admin.localhost/search?q=pricing')->assertExactJson(['groups' => []]);
        $this->getJson('https://admin.localhost/search?q=tickets')
            ->assertJsonPath('groups.0.items.0.title', 'تیکت‌ها');
    }

    public function test_custom_admin_with_only_pricing_access_gets_only_the_sales_panel(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => AdminRole::Custom,
            'permissions' => ['pricing.manage'],
        ]), 'admin');

        $this->get('https://admin.localhost/billing/rates')->assertOk()
            ->assertSee('data-initial-panel="sales"', false)
            ->assertSee('aria-controls="admin-nav-sales"', false)
            ->assertDontSee('id="admin-nav-infrastructure"', false)
            ->assertDontSee('id="admin-nav-administration"', false)
            ->assertDontSee('href="'.route('admin.billing.bundles.index').'"', false);
        $this->getJson('https://admin.localhost/search?q=pricing')
            ->assertJsonPath('groups.0.items.0.url', route('admin.billing.rates.index'));
    }

    public function test_ticket_badge_counts_only_the_viewers_unread_ticket_notifications(): void
    {
        $ticket = Ticket::create([
            'number' => 'NAV-1',
            'customer_id' => Customer::factory()->create()->id,
            'subject' => 'Navigation badge',
            'status' => Ticket::STATUS_ANSWERED,
            'priority' => Ticket::PRIORITY_NORMAL,
        ]);
        $support = User::factory()->create(['role' => AdminRole::Support]);
        $otherSupport = User::factory()->create(['role' => AdminRole::Support]);
        $accountant = User::factory()->create(['role' => AdminRole::Accountant]);

        foreach ([$support, $otherSupport, $accountant] as $recipient) {
            $recipient->notify(new TicketDatabaseNotification($ticket, 'reply', 'Ticket reply', 'New reply'));
        }
        $support->unreadNotifications()->firstOrFail()->markAsRead();
        $support->notify(new TicketDatabaseNotification($ticket, 'reply', 'Ticket reply', 'Another reply'));
        $support->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'non-ticket-notification',
            'data' => [],
        ]);

        $this->actingAs($support, 'admin')->get('https://admin.localhost/profile')->assertOk()
            ->assertSee('ticketUnreadCount: 1', false)
            ->assertSee('اعلان خوانده‌نشده تیکت');

        $this->actingAs($accountant, 'admin')->get('https://admin.localhost/profile')->assertOk()
            ->assertSee('ticketUnreadCount: 0', false)
            ->assertDontSee('اعلان خوانده‌نشده تیکت');
    }
}

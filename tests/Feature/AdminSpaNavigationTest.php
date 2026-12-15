<?php

namespace Tests\Feature;

use App\Filament\Pages\SeoCenter;
use App\Filament\Pages\ShopeeBrowserWorker;
use App\Models\AffiliateAccount;
use App\Models\Article;
use App\Models\User;
use App\Services\SeoGrowthPlanner;
use App\Services\ShopeeBrowserShortlinkClient;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class AdminSpaNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin SPA',
            'email' => 'admin-spa@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_admin_panel_enables_spa_mode_vite_theme_and_security_url_exceptions(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->hasSpaMode());
        $this->assertSame('resources/css/filament/admin/theme.css', $panel->getViteTheme());

        Filament::setCurrentPanel($panel);
        Filament::bootCurrentPanel();

        $this->assertTrue(FilamentView::hasSpaMode());
        $this->assertTrue(FilamentView::hasSpaMode(url('/admin')));
        $this->assertTrue(FilamentView::hasSpaMode(url('/admin/manage-settings/general')));
        $this->assertTrue(FilamentView::hasSpaMode(url('/admin/gmail-smtp')));

        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/login')));
        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/login/challenge')));
        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/logout')));
        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/shopee-worker-console')));
        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/shopee-worker-console/authorize')));
        $this->assertFalse(FilamentView::hasSpaMode(url('/admin/gmail-smtp/save')));
    }

    public function test_admin_custom_pages_emit_wire_navigate_for_internal_links_and_load_vite_theme(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $dashboardHtml = $this->get('/admin')->assertOk()->getContent();
        $this->assertIsString($dashboardHtml);
        $this->assertStringContainsString('/build/assets/theme-', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/converted-links"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/withdrawals[^"]*"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/cashback-orders[^"]*"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/privacy-requests"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/telegram"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/shopee"[^>]*wire:navigate/', $dashboardHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/import-shopee-report"[^>]*wire:navigate/', $dashboardHtml);

        $analyticsHtml = $this->get('/admin/analytics')->assertOk()->getContent();
        $this->assertIsString($analyticsHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/analytics"[^>]*wire:navigate/', $analyticsHtml);

        $seoHtml = $this->get('/admin/seo-center')->assertOk()->getContent();
        $this->assertIsString($seoHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/ai"[^>]*wire:navigate/', $seoHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/seo"[^>]*wire:navigate/', $seoHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/analytics"[^>]*wire:navigate/', $seoHtml);

        $gmailHtml = $this->get('/admin/gmail-smtp')->assertOk()->getContent();
        $this->assertIsString($gmailHtml);
        $this->assertStringContainsString('action="'.route('filament.admin.gmail-smtp.store').'"', $gmailHtml);
        $this->assertStringNotContainsString('wire:model="password"', $gmailHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="https:\/\/myaccount\.google\.com\/apppasswords"[^>]+target="_blank"/', $gmailHtml);
    }

    public function test_seo_center_content_tab_uses_wire_navigate_for_admin_edits_and_new_tab_for_storefront_links(): void
    {
        $article = Article::query()->create([
            'title' => 'Bài nháp kiểm thử SPA',
            'slug' => 'bai-nhap-kiem-thu-spa',
            'summary' => 'Tóm tắt ngắn.',
            'body' => 'Nội dung kiểm thử.',
            'status' => 'draft',
            'reviewed' => false,
        ]);

        $html = Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->call('setTab', 'content')
            ->html();

        $priorityKeywords = app(SeoGrowthPlanner::class)->priorityKeywords();
        $this->assertNotEmpty($priorityKeywords);
        $publicUrl = route($priorityKeywords[0]['route']);

        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/articles\/'.$article->id.'\/edit"[^>]*wire:navigate/', $html);
        $this->assertMatchesRegularExpression('/<a[^>]+href="'.preg_quote($publicUrl, '/').'"[^>]+target="_blank"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]+href="'.preg_quote($publicUrl, '/').'"[^>]*wire:navigate/', $html);
    }

    public function test_shopee_browser_worker_custom_protocol_and_console_links_disable_spa_mode(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        Filament::bootCurrentPanel();

        RateLimiter::clear('shopee.browser.connect');
        AffiliateAccount::query()->create([
            'name' => 'Main',
            'affiliate_id' => '12345678901',
            'is_active' => true,
        ]);

        $windowsClient = Mockery::mock(ShopeeBrowserShortlinkClient::class);
        $windowsClient->shouldReceive('lgAvailable')->andReturn(false);
        $windowsClient->shouldReceive('provider')->andReturn('windows');
        $windowsClient->shouldReceive('health')->andReturn('offline');
        $windowsClient->shouldReceive('enabled')->andReturn(false);
        $this->app->instance(ShopeeBrowserShortlinkClient::class, $windowsClient);

        $windowsHtml = Livewire::actingAs($this->admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->callAction('connect')
            ->html();

        $this->assertMatchesRegularExpression('/<a\b[^>]*href="shopee-aff-worker:\/\/connect\/[0-9a-f]{64}"[^>]*>/', $windowsHtml);
        $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*href="shopee-aff-worker:\/\/connect\/[0-9a-f]{64}"[^>]*wire:navigate/', $windowsHtml);
        $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*wire:navigate[^>]*href="shopee-aff-worker:\/\/connect\/[0-9a-f]{64}"/', $windowsHtml);

        RateLimiter::clear('shopee.browser.connect');

        $lgClient = Mockery::mock(ShopeeBrowserShortlinkClient::class);
        $lgClient->shouldReceive('lgAvailable')->andReturn(true);
        $lgClient->shouldReceive('provider')->andReturn('lg');
        $lgClient->shouldReceive('health')->andReturn('connecting');
        $lgClient->shouldReceive('enabled')->andReturn(false);
        $lgClient->shouldReceive('connectLg')->once()->andReturn(true);
        $this->app->instance(ShopeeBrowserShortlinkClient::class, $lgClient);

        $lgHtml = Livewire::actingAs($this->admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->callAction('connect')
            ->html();

        $this->assertMatchesRegularExpression('/<a\b[^>]*href="\/admin\/shopee-worker-console"[^>]*target="_blank"[^>]*>/', $lgHtml);
        $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*href="\/admin\/shopee-worker-console"[^>]*wire:navigate/', $lgHtml);
        $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*wire:navigate[^>]*href="\/admin\/shopee-worker-console"/', $lgHtml);
    }

    public function test_manage_settings_sub_navigation_uses_spa_links_and_query_redirect_resolves(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $this->get('/admin/manage-settings?section=seo')
            ->assertRedirect(url('/admin/manage-settings/seo'));

        $settingsHtml = $this->get('/admin/manage-settings/general')->assertOk()->getContent();
        $this->assertIsString($settingsHtml);
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*\/admin\/manage-settings\/seo"[^>]*wire:navigate/', $settingsHtml);
    }
}

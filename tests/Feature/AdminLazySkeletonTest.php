<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\SeoCenter;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AdminLazySkeletonTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Lazy Skeleton',
            'email' => 'admin-lazy@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_dashboard_stats_overview_is_lazy_and_renders_four_kpi_shimmer_cards(): void
    {
        $this->assertTrue(DashboardStatsOverview::isLazyLoaded());
        $this->assertTrue(DashboardStatsOverview::isLazy());

        $widget = new DashboardStatsOverview;
        $placeholderHtml = $widget->placeholder()->render();

        $this->assertStringContainsString('role="status"', $placeholderHtml);
        $this->assertStringContainsString('aria-busy="true"', $placeholderHtml);
        $this->assertStringContainsString('data-admin-widget-skeleton="dashboard-stats"', $placeholderHtml);
        $this->assertStringContainsString('admin-shimmer', $placeholderHtml);
        $this->assertStringContainsString('admin-shimmer--card', $placeholderHtml);
        $this->assertStringContainsString('admin-shimmer--circle', $placeholderHtml);
        $this->assertSame(4, substr_count($placeholderHtml, 'data-admin-kpi-skeleton="true"'));

        $this->actingAsVerifiedAdmin($this->admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('data-admin-page="overview"', false)
            ->assertSee('Việc cần xử lý')
            ->assertSee('Trạng thái dịch vụ')
            ->assertSee('Số dư ví thành viên');

        Livewire::actingAs($this->admin, 'admin')
            ->test(DashboardStatsOverview::class)
            ->assertSee('Lệnh rút chờ duyệt')
            ->assertSee('Đang tạm giữ')
            ->assertSee('Tiền hoàn chờ đối soát')
            ->assertSee('Số dư khả dụng của khách')
            ->assertSee('admin-shimmer-fade-in', false);
    }

    public function test_analytics_renders_deferred_cold_load_skeleton_and_hydrates_on_load_and_filter(): void
    {
        $today = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();

        DB::table('analytics_daily')->insert([
            'period' => $today->toDateString(),
            'metric' => 'page_view',
            'dimension' => 'converter',
            'count' => 42,
        ]);

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(Analytics::class)
            ->assertSet('readyToLoad', false)
            ->assertSee('wire:init="loadAnalytics"', false)
            ->assertSee('data-analytics-skeleton="initial"', false)
            ->assertSee('aria-busy="true"', false)
            ->assertSee('Hôm nay')
            ->assertSee('7 ngày')
            ->assertSee('30 ngày')
            ->assertSee('90 ngày')
            ->assertSee('Lượt xem công khai')
            ->assertSee('Kỳ trước:')
            ->assertSee('Website')
            ->assertDontSee('class="shopee-admin-analytics__chart"', false);

        $component->call('loadAnalytics')
            ->assertSet('readyToLoad', true)
            ->assertDontSee('data-analytics-skeleton="initial"', false)
            ->assertSee('data-analytics-skeleton="updating"', false)
            ->assertSee('wire:loading.block.delay.short', false)
            ->assertSee('wire:target="preset,applyRange,resetRange,fromDate,toDate,activePreset"', false)
            ->assertSee('data-analytics-metrics', false)
            ->assertSee('Lượt xem công khai')
            ->assertSee('Xu hướng truy cập')
            ->assertSee('Kỳ trước:')
            ->assertDontSee('admin-shimmer-fade-in', false)
            ->assertSee('class="shopee-admin-analytics__chart"', false)
            ->assertSee('42');

        Livewire::actingAs($this->admin, 'admin')
            ->test(Analytics::class)
            ->assertSet('readyToLoad', false)
            ->call('preset', 1)
            ->assertSet('readyToLoad', true)
            ->assertSee('42')
            ->call('export')
            ->assertFileDownloaded('analytics-'.$today->toDateString().'-'.$today->toDateString().'.csv');

        Livewire::actingAs($this->admin, 'admin')
            ->test(Analytics::class)
            ->assertSet('readyToLoad', false)
            ->set('fromDate', $today->toDateString())
            ->set('toDate', $today->toDateString())
            ->call('applyRange')
            ->assertSet('readyToLoad', true)
            ->assertSet('activePreset', null)
            ->assertSee('42');

        $member = User::factory()->create(['is_admin' => false]);
        Livewire::actingAs($member, 'admin')
            ->test(Analytics::class)
            ->assertForbidden();
    }

    public function test_seo_center_defers_heavy_reports_retains_native_tab_and_preserves_security(): void
    {
        $fixtureKey = 'test-openrouter-placeholder';
        AppSetting::current(fresh: true)->update([
            'seo_openrouter_key' => $fixtureKey,
            'seo_openrouter_model' => 'vendor/text:free',
        ]);

        $draft = Article::query()->create([
            'title' => 'Bài kiểm thử skeleton SEO',
            'slug' => 'bai-kiem-thu-skeleton-seo',
            'summary' => 'Tóm tắt ngắn.',
            'body' => 'Nội dung bài viết.',
            'status' => 'draft',
            'reviewed' => false,
        ]);

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->assertSet('readyToLoad', false)
            ->assertSee('wire:init="loadSeoCenter"', false)
            ->assertSee('data-seo-initial-skeleton="true"', false)
            ->assertSee('data-seo-tab-pending', false)
            ->assertDontSee('data-seo-tab-skeleton', false)
            ->assertSee('aria-busy="true"', false)
            ->assertSee('Tổng quan & Tích hợp')
            ->assertSee('URL sitemap')
            ->assertSee('Thẻ xác minh Google Search Console')
            ->assertSee('Bing Webmaster Tools')
            ->assertSee('vendor/text:free')
            ->assertDontSee($fixtureKey)
            ->assertDontSee('&amp;amp;', false);

        $component->call('loadSeoCenter')
            ->assertSet('readyToLoad', true)
            ->assertDontSee('data-seo-initial-skeleton="true"', false)
            ->assertDontSee('admin-shimmer-fade-in', false)
            ->assertSee('Bài nháp hoặc chờ duyệt:')
            ->assertDontSee($fixtureKey)
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'google')
            ->assertSet('activeTab', 'google')
            ->assertSee('Google Search Console')
            ->assertDontSee($fixtureKey)
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'audit')
            ->assertSet('activeTab', 'audit')
            ->assertSee('URL đủ điều kiện sitemap')
            ->assertDontSee($fixtureKey)
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'content')
            ->assertSet('activeTab', 'content')
            ->assertSee($draft->title)
            ->assertDontSee($fixtureKey)
            ->assertDontSee('&amp;amp;', false);

        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAs($member, 'admin')->get('/admin/seo-center')->assertForbidden();
    }
}

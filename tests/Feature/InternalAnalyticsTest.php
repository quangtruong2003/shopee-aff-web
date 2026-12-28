<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\InternalAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class InternalAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function analyticsHeaders(): array
    {
        $service = app(InternalAnalyticsService::class);

        return ['X-Internal-Analytics-Token' => $service->issueToken($service->requestBinding(Request::create('/', 'POST')))];
    }

    public function test_counter_accepts_only_fixed_groups_and_is_independent_of_ga4(): void
    {
        config(['internal-analytics.enabled' => true, 'seo.ga4_enabled' => false]);
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 browser', ...$this->analyticsHeaders()]);
        $payload = ['metric' => 'page_view', 'dimension' => 'converter'];
        $this->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->assertDatabaseHas('analytics_daily', ['period' => now('Asia/Ho_Chi_Minh')->toDateString(), 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 2]);
        $this->postJson(route('analytics.internal'), ['metric' => 'page_view', 'dimension' => 'history'])->assertUnprocessable();
        $this->postJson(route('analytics.internal'), ['metric' => 'page_view', 'dimension' => '/wallet?account=123'])->assertUnprocessable();
        $this->postJson(route('analytics.internal'), ['metric' => 'affiliate_click', 'dimension' => 'history'])->assertNoContent();
        $this->assertDatabaseHas('analytics_daily', ['metric' => 'affiliate_click', 'dimension' => 'history', 'count' => 1]);
        $this->assertDatabaseCount('analytics_daily', 2);
        $this->assertDatabaseCount('seo_analytics_consents', 0);
        $this->assertDatabaseCount('seo_conversion_events', 0);
    }

    public function test_counter_excludes_admin_bots_cross_site_prefetch_and_disabled_collection(): void
    {
        config(['internal-analytics.enabled' => true]);
        $payload = ['metric' => 'page_view', 'dimension' => 'converter'];
        $this->withHeader('Sec-Fetch-Site', 'cross-site')->postJson(route('analytics.internal'), $payload)->assertForbidden();
        $this->withHeaders($this->analyticsHeaders());
        $this->withHeader('Sec-Fetch-Site', 'cross-site')->withHeader('User-Agent', 'Googlebot')->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->withHeader('User-Agent', 'Mozilla/5.0 browser')->withHeader('Sec-Purpose', 'prefetch')->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->withHeader('Sec-Purpose', '')->actingAs(User::factory()->create(['is_admin' => true]))->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        config(['internal-analytics.enabled' => false]);
        $this->postJson(route('analytics.internal'), $payload)->assertNoContent();
        $this->assertDatabaseCount('analytics_daily', 0);
    }

    public function test_monthly_rollup_is_idempotent_and_preserves_current_daily_data(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00', 'Asia/Ho_Chi_Minh'));
        DB::table('analytics_daily')->insert([
            ['period' => '2024-11-01', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 3],
            ['period' => '2024-11-30', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 7],
            ['period' => '2026-12-12', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 11],
        ]);
        DB::table('analytics_monthly')->insert(['period' => '2020-12-01', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 22]);
        $service = app(InternalAnalyticsService::class);
        $service->rollup();
        $service->rollup();
        $this->assertDatabaseCount('analytics_daily', 1);
        $this->assertDatabaseCount('analytics_monthly', 1);
        $this->assertDatabaseHas('analytics_monthly', ['period' => '2024-11-01', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 10]);
        $this->assertDatabaseHas('analytics_daily', ['period' => '2026-12-12', 'count' => 11]);
        $monthly = $service->monthlyReport();
        $this->assertSame(10, (int) $monthly['2024-11']->first()->total);
        $this->assertSame(11, (int) $monthly['2026-12']->first()->total);
    }

    public function test_business_report_counts_distinct_customer_orders_and_actual_wallet_credits(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $second = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);
        foreach ([[$member, 'web'], [$second, 'tg'], [$admin, 'web']] as [$user,$source]) {
            ConvertedLink::create(['user_id' => $user->id, 'affiliate_id' => '123', 'country' => 'vn', 'shop_id' => '123', 'item_id' => '456', 'raw_input' => 'https://shopee.vn/product/123/456', 'clean_landing_url' => 'https://shopee.vn/product/123/456', 'affiliate_link' => 'https://shopee.vn/product/123/456', 'source' => $source, 'cashback_rate_snapshot' => 70, 'was_short_link' => false]);
        }
        foreach ([$member, $member, $second, $admin] as $index => $user) {
            $item = CashbackOrder::create(['unique_item_key' => 'analytics-item-'.$index, 'order_id' => 'SAME-ORDER', 'user_id' => $user->id, 'item_id' => (string) ($index + 1), 'shopee_status' => 'completed', 'payout_status' => 'clawback', 'unlocked_amount_vnd' => 0]);
            WalletTransaction::create(['user_id' => $user->id, 'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE, 'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE, 'amount_vnd' => 1000, 'balance_before' => 0, 'balance_after' => 1000, 'reference_type' => $item->getMorphClass(), 'reference_id' => $item->id, 'note' => 'Fixture']);
        }
        $today = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();
        $data = app(InternalAnalyticsService::class)->report($today, $today);
        $this->assertSame(2, $data['links']);
        $this->assertSame(2, $data['orders']);
        $this->assertSame(2, $data['paid']);
        $this->assertSame(3000, $data['credited']);
        $this->assertSame(2, $data['days'][$today->toDateString()]['links']);
        $this->assertSame(2, $data['registrations']);
    }

    public function test_admin_can_read_aggregate_report_and_members_cannot(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);
        DB::table('analytics_daily')->insert(['period' => now('Asia/Ho_Chi_Minh')->toDateString(), 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 37]);
        $this->actingAs($member, 'admin')->get('/admin/analytics')->assertForbidden();
        $this->actingAsVerifiedAdmin($admin)->get('/admin/analytics')
            ->assertOk()
            ->assertSee('Thống kê tăng trưởng')
            ->assertSee('data-analytics-skeleton="initial"', false);
        Livewire::actingAs($admin, 'admin')
            ->test(Analytics::class)
            ->call('loadAnalytics')
            ->assertSet('readyToLoad', true)
            ->assertSee('37');
        $day = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();
        $report = app(InternalAnalyticsService::class)->report($day, $day);
        $this->assertSame(37, $report['views']);
        $this->assertSame(1, $report['registrations']);
        $this->assertSame(['converter' => 37], $report['pages']);
        Livewire::test(Analytics::class)->call('preset', 1)->call('export')->assertFileDownloaded('analytics-'.$day->toDateString().'-'.$day->toDateString().'.csv');
    }
}

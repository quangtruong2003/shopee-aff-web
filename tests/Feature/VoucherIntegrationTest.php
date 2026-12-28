<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\VoucherFeed;
use App\Services\VoucherCatalog;
use App\Services\VoucherSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class VoucherIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vouchers_sync_from_both_sources_and_do_not_redirect_affiliate_tracking(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/coupon*' => function ($request) {
                $this->assertTrue($request->hasHeader('Authorization', 'Token test-key'));

                return str_contains($request->url(), 'is_next_day_coupon=true') ? Http::response(['data' => []]) : Http::response(['data' => [
                    ['id' => '1', 'name' => 'Giảm giá toàn sàn', 'domain' => 'shopee.vn', 'start_time' => now()->subHour()->toIso8601String(), 'end_time' => now()->addHour()->toIso8601String(), 'prod_link' => 'https://external.example/affiliate', 'coupons' => [['coupon_code' => 'SAVE10', 'discount_percentage' => 10]]],
                    ['id' => '2', 'name' => 'Ưu đãi hết hạn', 'start_time' => now()->subDays(2)->toIso8601String(), 'end_time' => now()->subDay()->toIso8601String(), 'coupons' => [['coupon_code' => 'OLD10']]],
                    ['id' => '3', 'name' => 'Ưu đãi sắp tới', 'start_time' => now()->addHour()->toIso8601String(), 'end_time' => now()->addDay()->toIso8601String(), 'coupons' => [['coupon_code' => 'NEXT10']]],
                ]]);
            },
            VoucherSyncService::ALT_URL => Http::response(['vouchers' => [
                ['voucher_promotion_id' => '100', 'voucher_code' => 'SAVE10', 'voucher_signature' => 'ignored'],
                ['voucher_promotion_id' => '101', 'voucher_code' => 'UNKNOWN10'],
            ], 'total' => 250]),
        ]);

        $this->artisan('vouchers:sync')->assertSuccessful();
        $this->assertDatabaseCount('voucher_feeds', 2);
        $this->get(route('vouchers.index'))->assertOk()->assertSee('SAVE10')->assertSee('NEXT10')->assertSee('UNKNOWN10')->assertDontSee('OLD10')->assertDontSee('external.example');
        $this->get(route('vouchers.index', ['status' => 'active']))->assertOk()->assertSee('SAVE10')->assertDontSee('UNKNOWN10')->assertDontSee('NEXT10');
        $this->get(route('vouchers.index', ['status' => 'unknown']))->assertOk()->assertSee('UNKNOWN10')->assertDontSee('SAVE10')
            ->assertSee('voucher-ticket-compact')
            ->assertSee('data-copy-text="UNKNOWN10"', false)
            ->assertDontSee('Chưa có thông tin ưu đãi')
            ->assertDontSee('Chưa xác minh thời hạn');
        $this->get(route('vouchers.index', ['status' => 'expired']))->assertOk()->assertSee('OLD10')->assertDontSee('SAVE10');
        $this->get(route('vouchers.index', ['q' => 'NEXT10']))->assertOk()->assertSee('NEXT10')->assertDontSee('SAVE10');
        Http::assertSentCount(3);
    }

    public function test_failed_sync_retains_snapshot_but_stale_data_is_not_active(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => null, 'vouchers.addlivetag_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([VoucherSyncService::ALT_URL => Http::sequence()
            ->push(['vouchers' => [['voucher_promotion_id' => '123', 'voucher_code' => 'LAST10']]])
            ->push(['error' => 'bad schema'])]);
        $this->artisan('vouchers:sync')->assertSuccessful();
        $first = VoucherFeed::findOrFail('addlivetag');
        $this->travel(31)->minutes();
        $this->artisan('vouchers:sync')->assertFailed();
        $this->assertEquals($first->synced_at, $first->fresh()->synced_at);
        $this->get(route('vouchers.index', ['status' => 'unknown']))->assertOk()->assertSee('LAST10')->assertSee('Dữ liệu cũ');
        $this->travel(25)->hours();
        $this->get(route('vouchers.index'))->assertOk()->assertDontSee('LAST10');
    }

    public function test_access_trade_discovers_shopee_and_fetches_remaining_pages(): void
    {
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => null, 'vouchers.addlivetag_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/merchant_list' => Http::response(['data' => [['id' => 'shop-id', 'display_name' => 'Shopee']]]),
            VoucherSyncService::AT_URL.'/coupon*' => function ($request) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
                $this->assertSame('shop-id', $params['merchant']);
                if ($params['is_next_day_coupon'] === 'true') {
                    return Http::response(['data' => []]);
                }

                return Http::response(['total' => 2, 'data' => [[
                    'id' => $params['page'], 'name' => 'Ưu đãi trang '.$params['page'],
                    'start_time' => now()->subHour()->toIso8601String(), 'end_time' => now()->addHour()->toIso8601String(),
                    'coupons' => [['coupon_code' => 'PAGE'.$params['page']]],
                ]]]);
            },
        ]);
        $this->artisan('vouchers:sync')->assertSuccessful();
        $this->get(route('vouchers.index'))->assertOk()->assertSee('PAGE1')->assertSee('PAGE2');
        Http::assertSentCount(4);
    }

    public function test_access_trade_falls_back_when_live_coupon_endpoint_fails(): void
    {
        $this->freezeTime();
        Sleep::fake();
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => null, 'vouchers.addlivetag_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/merchant_list' => Http::response(['data' => [['id' => '123', 'display_name' => ['Shopee'], 'login_name' => 'shopee']]]),
            VoucherSyncService::AT_URL.'/coupon*' => Http::response(['message' => 'Internal Server Error'], 500),
            VoucherSyncService::AT_URL.'?*' => Http::sequence()
                ->push([], 429, ['Retry-After' => '1.0'])
                ->push(['data' => [[
                    'id' => 'legacy-1', 'name' => 'Ưu đãi Shopee', 'domain' => 'shopee.vn',
                    'image' => 'https://cf.shopee.vn/file/shopee-campaign',
                    'start_time' => now('Asia/Ho_Chi_Minh')->subDay()->format('Y-m-d'),
                    'end_time' => now('Asia/Ho_Chi_Minh')->addDay()->format('Y-m-d'),
                    'coupons' => [['coupon_code' => 'LEGACY10', 'coupon_desc' => 'Giảm 10.000đ cho đơn tối thiểu 50.000đ']],
                ]]]),
        ]);
        $this->artisan('vouchers:sync')->assertSuccessful();
        $this->get(route('vouchers.index', ['status' => 'active', 'type' => 'discount']))
            ->assertOk()->assertSee('LEGACY10')->assertSee('src="https://cf.shopee.vn/file/shopee-campaign"', false)
            ->assertSee('<h2 class="voucher-ticket-title">Giảm 10.000đ</h2>', false)
            ->assertSee('Đơn tối thiểu 50.000đ')
            ->assertSee('HSD '.now('Asia/Ho_Chi_Minh')->addDay()->format('d/m/Y'))
            ->assertDontSee('Chưa rõ giờ');
        $this->travelTo(now('Asia/Ho_Chi_Minh')->addDay()->startOfDay());
        $this->get(route('vouchers.index', ['status' => 'unknown']))->assertOk()->assertSee('LEGACY10');
        Http::assertSentCount(4);
        Sleep::assertSleptTimes(1);
    }

    public function test_voucher_category_tabs_filter_source_labels_and_keep_unknown_codes_separate(): void
    {
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/coupon*' => Http::response(['data' => [
                ['id' => '1', 'name' => '[Test Store]-Giảm 10.000đ cho đơn tối thiểu 50.000đ', 'coupons' => [['coupon_code' => 'SHOP10']]],
                ['id' => '2', 'name' => 'ShopeeVIP Giảm 20%', 'coupons' => [['coupon_code' => 'VIP20']]],
                ['id' => '3', 'name' => 'Freeship toàn sàn', 'coupons' => [['coupon_code' => 'SHIP10']]],
            ]]),
            VoucherSyncService::ALT_URL => Http::response(['vouchers' => [['voucher_promotion_id' => '99', 'voucher_code' => 'SVIPUNKNOWN']]]),
        ]);
        $this->artisan('vouchers:sync')->assertSuccessful();
        $this->get(route('vouchers.index', ['category' => 'shop']))->assertOk()->assertSee('SHOP10')->assertSee('Đơn tối thiểu 50.000đ')->assertDontSee('VIP20');
        $this->get(route('vouchers.index', ['category' => 'vip']))->assertOk()->assertSee('VIP20')->assertDontSee('SVIPUNKNOWN');
        $this->get(route('vouchers.index', ['category' => 'shipping']))->assertOk()->assertSee('SHIP10')->assertDontSee('SHOP10');
        $this->get(route('vouchers.index', ['category' => 'other']))->assertOk()->assertSee('SVIPUNKNOWN')->assertDontSee('VIP20');
    }

    public function test_voucher_search_deduplication_and_expiration_reasons(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'fixture', 'vouchers.addlivetag_enabled' => false]);
        $base = [
            'title' => '[Shop A] Giảm giá 50.000đ', 'code' => 'SAME50', 'description' => 'Đơn tối thiểu 200.000đ',
            'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHour()->timestamp,
            'discount_value' => 50000, 'source' => 'accesstrade', 'percentage_used' => 20,
        ];
        VoucherFeed::create(['source' => 'accesstrade', 'synced_at' => now(), 'items' => [
            ['id' => 'a', ...$base],
            ['id' => 'duplicate', ...$base],
            ['id' => 'b', ...array_replace($base, ['title' => '[Shop B] Giảm giá 50.000đ'])],
            ['id' => 'used', ...array_replace($base, ['code' => 'USED50', 'percentage_used' => 100])],
            ['id' => 'expired', ...array_replace($base, ['code' => 'TIME50', 'ends_at' => now()->subSecond()->timestamp])],
            ['id' => 'conflict-a', ...array_replace($base, ['code' => 'CONFLICT'])],
            ['id' => 'conflict-b', ...array_replace($base, ['code' => 'CONFLICT', 'ends_at' => now()->addHours(2)->timestamp])],
            ['id' => 'not50', ...array_replace($base, ['code' => 'LARGE', 'title' => 'Giảm giá 150.000đ', 'discount_value' => 150000])],
        ]]);
        $response = $this->get(route('vouchers.index', ['q' => 'giam gia', 'status' => 'active']))->assertOk();
        $response->assertSee('data-voucher-id="a"', false)->assertSee('data-voucher-id="b"', false)->assertDontSee('data-voucher-id="duplicate"', false);
        $response->assertDontSee('CONFLICT');
        $this->get(route('vouchers.index', ['status' => 'unknown', 'q' => 'CONFLICT']))->assertOk()->assertSee('Thời hạn giữa các bản ghi không thống nhất.')->assertSee('data-voucher-id="conflict-a"', false)->assertSee('data-voucher-id="conflict-b"', false);
        $this->get(route('vouchers.index', ['q' => '50k']))->assertOk()->assertSee('SAME50')->assertDontSee('LARGE');
        $this->get(route('vouchers.index', ['status' => 'expired']))->assertOk()->assertSee('Hết lượt')->assertSee('Hết hạn')->assertSee('USED50')->assertSee('TIME50')->assertDontSee('data-copy-text="USED50"', false);
    }

    public function test_large_catalog_preserves_first_id_and_offer_deduplication(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'fixture', 'vouchers.addlivetag_enabled' => false]);
        $base = [
            'title' => 'Giảm giá toàn sàn', 'description' => '',
            'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHour()->timestamp,
        ];
        $items = [];
        for ($i = 0; $i < 7000; $i++) {
            $items[] = ['id' => 'offer-'.$i, 'code' => 'CODE'.$i, ...$base];
        }
        $items[] = ['id' => 'offer-0', 'code' => 'REPLACEMENT', ...$base];
        $items[] = ['id' => 'duplicate-offer', 'code' => 'CODE0', ...$base];
        VoucherFeed::create(['source' => 'accesstrade', 'synced_at' => now(), 'items' => $items]);

        $catalog = app(VoucherCatalog::class)->snapshot(app(VoucherSyncService::class))['items'];
        $this->assertCount(7000, $catalog);
        $this->assertSame('CODE0', $catalog->firstWhere('id', 'offer-0')['code']);
        $this->assertFalse($catalog->contains('id', 'duplicate-offer'));
        $this->get(route('vouchers.index', ['q' => 'CODE6999']))->assertOk()->assertSee('CODE6999');
        $this->travel(31)->minutes();
        $this->assertSame('unknown', app(VoucherCatalog::class)->snapshot(app(VoucherSyncService::class))['items']->first()['status']);
    }

    public function test_disabled_sources_do_not_make_requests_or_publish_old_snapshots(): void
    {
        config(['vouchers.accesstrade_token' => null, 'vouchers.addlivetag_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        $this->artisan('vouchers:sync')->assertSuccessful();
        $this->get(route('vouchers.index'))->assertOk()
            ->assertSee('Mã giảm giá đang được cập nhật')
            ->assertSee('Về trang Đổi link')
            ->assertDontSee('Kho mã trên Shopee')
            ->assertDontSee('https://shopee.vn/m/ma-giam-gia', false)
            ->assertDontSee('nguồn dữ liệu được cấu hình');
        Http::assertNothingSent();
    }

    public function test_access_trade_falls_back_on_coupon_connection_error_and_retries_transient_503_and_429(): void
    {
        $this->freezeTime();
        Sleep::fake();
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/coupon*' => Http::failedConnection(),
            VoucherSyncService::AT_URL.'?*' => Http::sequence()
                ->push([], 503)
                ->push([], 429, ['Retry-After' => '1.0'])
                ->push(['data' => [[
                    'id' => 'legacy-retry', 'name' => '[Shop A]-Giảm 30,000 VNĐ cho đơn tối thiểu 200,000 VNĐ',
                    'content' => '[Shop A] [Shop A]-Giảm 30,000 VNĐ cho đơn tối thiểu 200,000 VNĐ',
                    'domain' => 'shopee.vn',
                    'image' => 'https://cf.shopee.vn/file/retry-artwork',
                    'start_time' => now('Asia/Ho_Chi_Minh')->subDay()->format('Y-m-d'),
                    'end_time' => now('Asia/Ho_Chi_Minh')->addDay()->format('Y-m-d'),
                    'coupons' => [['coupon_code' => 'RETRY30', 'coupon_desc' => 'Giảm 30,000 VNĐ cho đơn tối thiểu 200,000 VNĐ']],
                ]]]),
        ]);

        $this->artisan('vouchers:sync')->assertSuccessful();

        $rawJson = (string) DB::table('voucher_feeds')->where('source', 'accesstrade')->value('items');
        $this->assertStringContainsString('Giảm 30,000 VNĐ', $rawJson);
        $this->assertStringNotContainsString('"description":', $rawJson);
        $this->assertStringNotContainsString('"source":', $rawJson);

        $this->get(route('vouchers.index', ['status' => 'active']))
            ->assertOk()
            ->assertSee('RETRY30')
            ->assertSee('Shop A')
            ->assertSee('Giảm 30,000 VNĐ')
            ->assertSee('Đơn tối thiểu 200,000 VNĐ')
            ->assertSee('https://cf.shopee.vn/file/retry-artwork', false);
    }

    public function test_sync_logs_sanitized_failure_reason_without_exposing_token_or_body(): void
    {
        $fixtureToken = str_repeat('t', 8);
        config(['vouchers.accesstrade_token' => $fixtureToken, 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/coupon*' => Http::response(['detail' => 'sensitive-provider-body'], 401),
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($fixtureToken): bool {
                $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                return $message === 'Voucher source sync failed.'
                    && ($context['source'] ?? null) === 'accesstrade'
                    && ($context['reason'] ?? null) === 'http_401'
                    && ($context['http_status'] ?? null) === 401
                    && ! str_contains($serialized, $fixtureToken)
                    && ! str_contains($serialized, 'sensitive-provider-body');
            });

        $this->artisan('vouchers:sync')
            ->expectsOutputToContain('accesstrade [http_401]:')
            ->assertFailed();
    }

    public function test_vouchers_page_strips_zero_cap_and_zero_minimum_clauses_and_marks_outbound_links_sponsored(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'fixture', 'vouchers.addlivetag_enabled' => false]);
        AffiliateAccount::query()->create([
            'name' => 'Voucher Affiliate',
            'affiliate_id' => '17399988877',
            'is_active' => true,
        ]);

        VoucherFeed::create([
            'source' => 'accesstrade',
            'synced_at' => now(),
            'items' => [
                [
                    'id' => 'zero-clause-no-code',
                    'title' => 'Giảm 15% tối đa 0 VNĐ cho đơn tối thiểu 0 VNĐ',
                    'code' => null,
                    'description' => 'Không cần nhập mã - tối đa 0 VNĐ - đơn tối thiểu 0 VNĐ',
                    'starts_at' => now()->subHour()->timestamp,
                    'ends_at' => now()->addDay()->timestamp,
                    'discount_value' => 0,
                    'source' => 'accesstrade',
                    'percentage_used' => 10,
                ],
            ],
        ]);

        $response = $this->get(route('vouchers.index'))
            ->assertOk()
            ->assertHeaderMissing('X-Powered-By')
            ->assertSee('Giảm 15%')
            ->assertDontSee('tối đa 0 VNĐ')
            ->assertDontSee('tối thiểu 0 VNĐ')
            ->assertDontSee('Chưa rõ giờ')
            ->assertSee('rel="noopener noreferrer nofollow sponsored"', false);

        $this->assertStringNotContainsString('tối đa 0', (string) $response->getContent());
    }
}

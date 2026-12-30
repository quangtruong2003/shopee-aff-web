<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\AddLiveTagClient;
use App\Services\ShopeePortalApiClient;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeePortalApiClientTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenFile;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        AffiliateAccount::create(['name' => 'Fixture', 'affiliate_id' => '123456', 'is_active' => true]);
        $settings = AppSetting::current(fresh: true);
        $settings->saveShopeePortalCookie('SPC_EC=fixture; csrftoken=fixture', [
            'status' => 'ready',
            'affiliate_id' => '123456',
        ]);
        $settings->update(['shopee_browser_worker_location' => 'lg']);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'fixture', 300);
        $this->tokenFile = tempnam(sys_get_temp_dir(), 'portal-api-token-');
        file_put_contents($this->tokenFile, str_repeat('a', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $this->tokenFile);
    }

    protected function tearDown(): void
    {
        if (is_file($this->tokenFile)) {
            unlink($this->tokenFile);
        }
        parent::tearDown();
    }

    public function test_shop_and_campaign_queries_map_portal_offers_to_feed_items(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/offer/shop/list*' => Http::response([
                'code' => 0, 'data' => [
                    'page_offset' => 0, 'page_limit' => 2, 'has_more' => true, 'total_count' => 9,
                    'list' => [[
                        'shop_id' => '1924078328', 'shop_name' => 'Shop Fixture', 'shop_image' => 'https://cf.shopee.vn/file/abc',
                        'shop_link' => 'https://shopee.vn/shop/1924078328', 'commission_rate' => '12,5%',
                        'period_start_time' => 1789824700, 'period_end_time' => 32503651199, 'type' => 0,
                    ]],
                ],
            ]),
            'https://affiliate.shopee.vn/api/v3/offer/campaign/list*' => Http::response([
                'code' => 0, 'data' => [
                    'page_offset' => 0, 'page_limit' => 2, 'has_more' => false, 'total_count' => 1,
                    'list' => [[
                        'offer_name' => 'Campaign Fixture', 'offer_image' => 'https://cf.shopee.vn/file/def',
                        'offer_type' => 2, 'campaign_id' => 100001, 'campaign_link' => 'https://shopee.vn/Health-cat.11036345',
                        'period_start_time' => 1796058000, 'period_end_time' => 1798736399, 'commission_rate' => '2,5%',
                    ]],
                ],
            ]),
        ]);

        $client = app(ShopeePortalApiClient::class);
        $shops = $client->shopOffers(['page_limit' => 2]);
        $this->assertTrue($shops['ok']);
        $this->assertSame(1924078328, $shops['items'][0]['shop_id']);
        $this->assertSame(12.5, $shops['items'][0]['commission_rate']);
        $this->assertTrue($shops['has_next_page']);

        $campaigns = $client->shopeeOffers(['page_limit' => 2]);
        $this->assertTrue($campaigns['ok']);
        $this->assertSame('Campaign Fixture', $campaigns['items'][0]['name']);
        $this->assertSame(2.5, $campaigns['items'][0]['commission_rate']);
        $this->assertFalse($campaigns['has_next_page']);
    }

    public function test_product_offer_search_uses_signed_lg_worker_filters_and_maps_card_rates(): void
    {
        Http::fake([
            'http://127.0.0.1:8767/v1/product-offers' => Http::response([
                'ok' => true, 'affiliate_id' => '123456',
                'search' => [
                    'page_offset' => 0, 'page_limit' => 20, 'has_more' => false, 'total_count' => 1,
                    'list' => [[
                        'item_id' => '49423875229',
                        'product_link' => 'https://shopee.vn/product/1939305281/49423875229',
                        'max_commission_rate' => '0%', 'default_commission_rate' => '12,5%',
                        'batch_item_for_item_card_full' => [
                            'itemid' => '49423875229', 'shopid' => '1939305281', 'name' => 'Product Fixture',
                            'shop_name' => 'Shop Fixture', 'image' => 'sg-11134201-8259z-mx8ngprhaiah06',
                            'price' => '30078400000', 'historical_sold' => 42, 'item_rating' => ['rating_star' => 4.8],
                        ],
                    ]],
                ],
            ]),
        ]);

        $client = app(ShopeePortalApiClient::class);
        $result = $client->productOffers(['keyword' => 'iphone', 'page_limit' => 20]);

        $this->assertTrue($result['ok']);
        $this->assertSame('49423875229', $result['items'][0]['item_id']);
        $this->assertSame('Product Fixture', $result['items'][0]['name']);
        $this->assertSame(12.5, $result['items'][0]['commission_rate']);
        $this->assertSame(300784, $result['items'][0]['price_vnd']);
        $this->assertSame('https://cf.shopee.vn/file/sg-11134201-8259z-mx8ngprhaiah06', $result['items'][0]['image']);
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8767/v1/product-offers'
            && $request['list_type'] === 0
            && $request['page_limit'] === 20
            && $request['keyword'] === 'iphone');
    }

    public function test_report_feed_and_batch_link_operations_use_first_party_portal_endpoints(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/report/list*' => Http::response(['code' => 0, 'data' => ['list' => []]]),
            'https://affiliate.shopee.vn/api/v3/report/validation_detail/v2*' => Http::response(['code' => 0, 'data' => ['list' => []]]),
            'https://affiliate.shopee.vn/api/v1/datafeed/list*' => Http::response(['code' => 0, 'data' => ['list' => []]]),
            'https://affiliate.shopee.vn/api/v1/datafeed/link*' => Http::response(['code' => 0, 'data' => ['link' => ['https://cdn.example/feed.csv'], 'amount' => 1]]),
            'https://affiliate.shopee.vn/api/v3/link/affiliate/batch/conversion*' => Http::response([
                'code' => 0, 'data' => [[
                    'index' => 0,
                    'original_url' => 'https://shopee.vn/product/1/2',
                    'short_url' => 'https://s.shopee.vn/Fixture',
                ]],
            ]),
        ]);

        $client = app(ShopeePortalApiClient::class);
        $this->assertTrue($client->conversionReport(['from' => '2026-01-01', 'to' => '2026-01-07'])['ok']);
        $this->assertTrue($client->validatedReport(['start_time' => 1, 'end_time' => 2])['ok']);
        $this->assertTrue($client->listItemFeeds()['ok']);
        $feed = $client->getItemFeedData('123_FULL_20260205');
        $this->assertSame(['https://cdn.example/feed.csv'], $feed['links']);

        $batch = $client->generateBatchShortLink(['https://shopee.vn/product/1/2'], ['sub1']);
        $this->assertTrue($batch['ok']);
        $this->assertSame('https://s.shopee.vn/Fixture', $batch['items'][0]['short_url']);
    }

    public function test_offer_feed_uses_portal_client_when_session_is_ready(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/offer/shop/list*' => Http::response([
                'code' => 0, 'data' => ['page_offset' => 0, 'page_limit' => 2, 'has_more' => false, 'total_count' => 1,
                    'list' => [['shop_id' => '1924078328', 'shop_name' => 'Shop Fixture', 'commission_rate' => '5%']]],
            ]),
        ]);

        $feed = app(AddLiveTagClient::class)->getOffers('shop', ['page' => 1, 'limit' => 2], AppSetting::current());
        $this->assertTrue($feed['ok']);
        $this->assertSame('shopee_portal', $feed['data_source']);
        $this->assertSame('Shop Fixture', $feed['items'][0]['name']);
    }

    public function test_batch_shortlink_operation_falls_back_to_single_conversion_when_legacy_batch_route_is_missing(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/affiliate/batch/conversion' => Http::response([
                'code' => 404, 'msg' => 'Cannot POST /api/v3/link/affiliate/batch/conversion',
            ]),
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response([
                'code' => 0, 'data' => ['link' => 'https://shp.ee/Fixture', 'long_link' => 'https://shopee.vn/product/1/2'],
            ]),
        ]);

        $result = app(ShopeePortalApiClient::class)->generateBatchShortLink(['https://shopee.vn/product/1/2'], ['web']);
        $this->assertTrue($result['ok']);
        $this->assertSame('https://shp.ee/Fixture', $result['items'][0]['short_url']);
    }
}

<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopeeApiData;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ShopeeApiDataPageTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '76543210987';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        AffiliateAccount::create(['name' => 'Fixture', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $settings = AppSetting::current(fresh: true);
        $settings->saveShopeePortalCookie('SPC_EC=secret_cookie; csrftoken=secret_csrf', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'secret_csrf', 300);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_page_is_discoverable_under_shopee_group_and_does_not_request_on_mount(): void
    {
        $admin = $this->admin();

        $this->actingAsVerifiedAdmin($admin)->get('/admin/shopee-api-data')
            ->assertOk()
            ->assertSee('API &amp; Dữ liệu Shopee', false)
            ->assertDontSee(self::ACCOUNT)
            ->assertDontSee('secret_cookie')
            ->assertDontSee('secret_csrf');

        Http::assertNothingSent();
    }

    public function test_guest_and_non_admin_cannot_access_page(): void
    {
        $this->get('/admin/shopee-api-data')->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => false]), 'admin')
            ->get('/admin/shopee-api-data')
            ->assertForbidden();
    }

    public function test_offer_shop_query_renders_normalized_rows(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/offer/shop/list*' => Http::response([
                'code' => 0,
                'data' => [
                    'page_offset' => 0, 'page_limit' => 20, 'has_more' => false, 'total_count' => 1,
                    'list' => [[
                        'shop_id' => '1924078328', 'shop_name' => 'Shop Fixture',
                        'shop_image' => 'https://cf.shopee.vn/file/abc', 'shop_link' => 'https://shopee.vn/shop/1924078328',
                        'commission_rate' => '12,5%', 'period_start_time' => 1, 'period_end_time' => 2,
                    ]],
                ],
            ]),
        ]);

        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeApiData::class)
            ->set('offerType', 'shop')
            ->call('runOffers')
            ->assertSet('offerError', null)
            ->assertSee('Shop Fixture')
            ->assertSee('12,5%');

        Http::assertSentCount(1);
    }

    public function test_report_feed_and_shortlink_actions_use_portal_client(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/report/list*' => Http::response([
                'code' => 0, 'data' => ['total_count' => 1, 'list' => [[
                    'purchase_time' => 1798515206, 'checkout_id' => '252214404262247', 'commission' => '42110',
                ]]],
            ]),
            'https://affiliate.shopee.vn/api/v1/datafeed/list*' => Http::response([
                'code' => 0, 'data' => ['total_count' => 0, 'list' => []],
            ]),
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response([
                'code' => 0, 'data' => ['link' => 'https://shp.ee/Fixture', 'long_link' => 'https://shopee.vn/product/1/2'],
            ]),
        ]);

        $admin = $this->admin();

        Livewire::actingAs($admin, 'admin')->test(ShopeeApiData::class)
            ->call('setTab', 'reports')
            ->call('runReport')
            ->assertSet('reportError', null)
            ->assertSee('Conversion report')
            ->assertSee('252214404262247');

        Livewire::actingAs($admin, 'admin')->test(ShopeeApiData::class)
            ->call('setTab', 'feeds')
            ->call('runFeeds')
            ->assertSet('feedError', null)
            ->assertSee('Tổng 0 feed');

        Livewire::actingAs($admin, 'admin')->test(ShopeeApiData::class)
            ->call('setTab', 'shortlinks')
            ->set('shortUrl', 'https://shopee.vn/product/1/2')
            ->set('subIds.0', 'web')
            ->call('runShortLink')
            ->assertSet('shortError', null)
            ->assertSee('https://shp.ee/Fixture');

        Http::assertSentCount(3);
    }

    public function test_feed_read_failures_keep_the_other_successful_read_independent(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v1/datafeed/list*' => Http::sequence()
                ->push(['code' => 0, 'data' => ['total_count' => 1, 'list' => [['feed_id' => 'fixture-feed-alpha']]]])
                ->push(['code' => 1, 'msg' => 'Fixture list failure.']),
            'https://affiliate.shopee.vn/api/v1/datafeed/link*' => Http::sequence()
                ->push(['code' => 1, 'msg' => 'Fixture download failure.'])
                ->push(['code' => 0, 'data' => ['link' => ['https://example.test/data/beta.csv'], 'amount' => 1]]),
        ]);

        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeApiData::class)
            ->call('setTab', 'feeds')
            ->call('runFeeds')
            ->assertSet('feedResult.rows.0.feed_id', 'fixture-feed-alpha')
            ->assertSet('feedError', null)
            ->set('datafeedId', 'fixture_ALPHA')
            ->call('runFeedData')
            ->assertSet('feedResult.rows.0.feed_id', 'fixture-feed-alpha')
            ->assertSet('feedError', null)
            ->assertSet('feedDataResult', null)
            ->assertSet('feedDataError', 'Shopee trả về lỗi (1): Fixture download failure.')
            ->set('datafeedId', 'fixture_BETA')
            ->call('runFeedData')
            ->assertSet('feedDataError', null)
            ->assertSet('feedDataResult.links.0', 'https://example.test/data/beta.csv')
            ->call('runFeeds')
            ->assertSet('feedResult', null)
            ->assertSet('feedError', 'Shopee trả về lỗi (1): Fixture list failure.')
            ->assertSet('feedDataError', null)
            ->assertSet('feedDataResult.links.0', 'https://example.test/data/beta.csv');

        Http::assertSentCount(4);
    }

    public function test_offer_shop_id_filter_is_passed_to_product_offer_worker(): void
    {
        $tokenFile = tempnam(sys_get_temp_dir(), 'api-page-token-');
        file_put_contents($tokenFile, str_repeat('a', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $tokenFile);
        AppSetting::current()->update(['shopee_browser_worker_location' => 'lg']);

        Http::fake([
            'http://127.0.0.1:8767/v1/product-offers' => Http::response([
                'ok' => true, 'affiliate_id' => self::ACCOUNT,
                'search' => [
                    'page_offset' => 0, 'page_limit' => 20, 'has_more' => false, 'total_count' => 1,
                    'list' => [[
                        'item_id' => '123', 'product_link' => 'https://shopee.vn/product/789/123',
                        'default_commission_rate' => '10%',
                        'batch_item_for_item_card_full' => [
                            'itemid' => '123', 'shopid' => '789', 'name' => 'Shop Product', 'price' => '10000000000',
                        ],
                    ]],
                ],
            ]),
        ]);

        try {
            Livewire::actingAs($this->admin(), 'admin')->test(ShopeeApiData::class)
                ->set('offerType', 'product')
                ->set('offerShopId', '789')
                ->call('runOffers')
                ->assertSet('offerError', null)
                ->assertSee('Shop Product');

            Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8767/v1/product-offers'
                && $request['list_type'] === 5
                && $request['match_type'] === 1
                && $request['match_id'] === '789');
        } finally {
            @unlink($tokenFile);
        }
    }

    public function test_invalid_report_range_does_not_call_shopee(): void
    {
        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeApiData::class)
            ->set('reportFrom', '2026-12-10')
            ->set('reportTo', '2026-12-01')
            ->call('runReport')
            ->assertHasErrors(['reportTo']);

        Http::assertNothingSent();
    }
}

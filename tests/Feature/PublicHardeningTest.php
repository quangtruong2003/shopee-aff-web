<?php

namespace Tests\Feature;

use App\Exceptions\ShopeeLinkException;
use App\Http\Controllers\SeoController;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ConvertedLink;
use App\Models\ProductSeoSnapshot;
use App\Models\User;
use App\Models\VoucherFeed;
use App\Services\AddLiveTagClient;
use App\Services\InternalAnalyticsService;
use App\Services\SeoManager;
use App\Services\SeoSearchInsights;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeProductMetadataService;
use App\Services\VoucherCatalog;
use App\Services\VoucherSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true);
        AbstractPaginator::defaultView('pagination::tailwind');
        AbstractPaginator::defaultSimpleView('pagination::simple-tailwind');
        config([
            'shopee.affiliate_id' => null,
            'shopee.browser_shortlink.enabled' => false,
            'shopee.browser_shortlink.token' => null,
            'vouchers.accesstrade_token' => null,
            'vouchers.addlivetag_enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_non_admin_cannot_override_affiliate_id_and_missing_configuration_fails_closed(): void
    {
        $payload = [
            'input' => 'https://shopee.vn/product/1608621545/43363310862',
            'affiliate_id' => '99999999999',
        ];

        $this->postJson(route('converter.convert'), $payload)
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'INVALID_AFFILIATE_ID');
        $this->postJson(route('converter.preview'), $payload)
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'INVALID_AFFILIATE_ID');
        $this->assertDatabaseCount('converted_links', 0);

        $this->get(route('converter.index'))->assertOk()
            ->assertDontSee('name="affiliate_id"', false);

        $member = User::factory()->acceptedTerms()->create(['is_admin' => false]);
        $this->actingAs($member)->get(route('converter.index'))->assertOk()
            ->assertDontSee('name="affiliate_id"', false);
        $this->actingAs($member)->postJson(route('converter.preview'), $payload)->assertStatus(422);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('converter.index'))->assertOk()
            ->assertSee('name="affiliate_id"', false);
        $this->actingAs($admin)->postJson(route('converter.convert'), $payload)
            ->assertOk()
            ->assertJsonPath('affiliate_id', '99999999999');

        $this->assertDatabaseHas('converted_links', ['affiliate_id' => '99999999999']);
    }

    public function test_active_affiliate_account_locks_preview_against_client_input(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17300001111',
            'is_active' => true,
        ]);

        $this->postJson(route('converter.preview'), [
            'input' => 'https://shopee.vn/product/1608621545/43363310862',
            'affiliate_id' => '99999999999',
        ])->assertOk()->assertJsonPath('affiliate_id', '17300001111');
    }

    public function test_outbound_deal_links_require_https_shopee_hosts_and_preserve_campaign_attribution(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17335480149',
            'default_sub2' => 'cb',
            'is_active' => true,
        ]);

        $service = app(ShopeeAffiliateService::class);
        $user = User::factory()->create();

        $wrapped = $service->buildGeneralAffiliateUrl(
            'https://shopee.vn/m/12-12?smtt=0.123&utm_source=evil&redir=https%3A%2F%2Fevil.example',
            $user,
            'deals_campaign',
        );
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $wrapped);
        $query = [];
        parse_str((string) parse_url($wrapped, PHP_URL_QUERY), $query);
        $this->assertSame('https://shopee.vn/m/12-12?smtt=0.123', $query['origin_link']);
        $this->assertStringContainsString('deals_campaign', (string) $query['sub_id']);

        foreach ([
            'javascript:alert(1)',
            'data:text/html,hi',
            'http://shopee.vn/m/12-12',
            'https://evil.example/x',
            'https://shopee.vn.evil.example/x',
        ] as $unsafe) {
            $this->assertSame('', $service->buildGeneralAffiliateUrl($unsafe, $user, 'deals_campaign'));
        }

        Http::fake([
            'https://s.shopee.vn/abc123' => Http::response('', 302, [
                'Location' => 'https://shopee.vn/product/1806348695/45364504028',
            ]),
        ]);
        $short = $service->buildGeneralAffiliateUrl('https://s.shopee.vn/abc123', $user, 'deals_campaign');
        $this->assertStringContainsString(rawurlencode('https://shopee.vn/product/1806348695/45364504028'), $short);
    }

    public function test_deals_view_never_renders_unvalidated_links_and_uses_deal_campaign_sub2(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17335480149',
            'is_active' => true,
        ]);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'DEALS_HARDENING_KEY']);

        Http::fake([
            'https://data.addlivetag.com/offers/shopee-offer.php*' => Http::response([
                'status' => 'success',
                'page' => 1,
                'limit' => 18,
                'hasNextPage' => false,
                'count' => 3,
                'offers' => [
                    ['name' => 'Chiến dịch hợp lệ', 'commissionRate' => 0.1, 'link' => 'https://shopee.vn/m/12-12?smtt=0.5', 'endTime' => now()->addDay()->timestamp],
                    ['name' => 'Chiến dịch XSS', 'commissionRate' => 0.1, 'link' => 'javascript:alert(1)', 'endTime' => now()->addDay()->timestamp],
                    ['name' => 'Chiến dịch lạ', 'commissionRate' => 0.1, 'link' => 'https://evil.example/x', 'endTime' => now()->addDay()->timestamp],
                ],
            ]),
            'https://data.addlivetag.com/offers/shop-offer.php*' => Http::response([
                'status' => 'success',
                'page' => 1,
                'limit' => 18,
                'hasNextPage' => false,
                'count' => 1,
                'shops' => [[
                    'shopId' => 1608621545,
                    'name' => 'Shop lạ',
                    'link' => 'https://evil.example/shop',
                ]],
            ]),
        ]);

        $campaigns = $this->get(route('deals.index', ['tab' => 'campaigns']))->assertOk();
        $campaigns->assertSee('deals_campaign')
            ->assertSee('smtt%3D0.5', false)
            ->assertDontSee('javascript:alert', false)
            ->assertDontSee('evil.example', false);

        $this->get(route('deals.index', ['tab' => 'shops']))->assertOk()
            ->assertSee('Shop lạ')
            ->assertDontSee('evil.example', false);
    }

    public function test_array_query_parameters_do_not_trigger_server_errors(): void
    {
        $this->get(route('deals.index').'?tab[]=x&q[]=y&sort[]=z&page[]=2')->assertOk();
        $this->getJson(route('deals.go').'?shop_id[]=1&item_id=2')
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'HISTORY_KEY']);
        Http::fake([
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'status' => 'success',
                'items' => [],
            ]),
        ]);
        $this->getJson(route('product.history', ['itemId' => '12345']).'?type[]=price')->assertOk();
    }

    public function test_oversized_product_ids_and_sub_ids_are_rejected_before_persisting(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17300001111',
            'is_active' => true,
        ]);
        $long = str_repeat('9', 40);
        foreach ([
            "https://shopee.vn/product/{$long}/{$long}",
            "https://shopee.vn/Test-i.{$long}.{$long}",
        ] as $input) {
            $this->postJson(route('converter.convert'), ['input' => $input])
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_PRODUCT_URL');
        }
        $this->assertDatabaseCount('converted_links', 0);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->postJson(route('converter.convert'), [
            'input' => 'https://shopee.vn/product/1608621545/43363310862',
            'sub_ids' => [str_repeat('a', 51)],
        ])->assertStatus(422)->assertJsonValidationErrors(['sub_ids.0']);

        $this->actingAs($admin)->postJson(route('converter.convert'), [
            'input' => 'https://shopee.vn/product/1608621545/43363310862',
            'sub_ids' => array_fill(0, 5, str_repeat('a', 50)),
        ])->assertOk();

        $link = ConvertedLink::query()->latest('id')->firstOrFail();
        $this->assertLessThanOrEqual(255, strlen((string) $link->sub_id));

        try {
            app(ShopeeAffiliateService::class)->formatSubId([str_repeat('b', 51)]);
            $this->fail('Expected oversized sub id to be rejected.');
        } catch (ShopeeLinkException $e) {
            $this->assertSame('INVALID_SUB_ID', $e->errorCode);
        }
    }

    public function test_addlivetag_shortlink_preserves_underscores_and_verifies_destination_and_tracking(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_SHORT_KEY']);
        $attempt = 0;
        $requests = [];

        Http::fake([
            'https://addlivetag.com/api/v1/shopee-link.php*' => function (Request $request) use (&$attempt, &$requests) {
                $attempt++;
                $payload = $request->data();
                $requests[] = $payload;
                $affiliate = (string) ($payload['aff_id'] ?? '');
                $productUrl = (string) ($payload['urls'][0] ?? 'https://shopee.vn/product/1806348695/45364504028');

                $longLink = static fn (string $product, ?string $content): string => 'https://shopee.vn/universal-link/'
                    .ltrim((string) parse_url($product, PHP_URL_PATH), '/')
                    .'?utm_source=an_'.$affiliate.($content !== null ? '&utm_content='.$content : '');

                return match ($attempt) {
                    1 => Http::response([
                        'ok' => true,
                        'account' => ['id' => 1, 'aff_id' => '17335480149'],
                        'data' => [[
                            'input' => $productUrl,
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/ShortHarness1',
                            'long_link' => $longLink($productUrl, 'u1-campaign_2026-web'),
                        ]],
                    ]),
                    2 => Http::response([
                        'ok' => true,
                        'account' => ['id' => 1, 'aff_id' => '17335480149'],
                        'data' => [[
                            'input' => $productUrl,
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/ShortHarness2',
                            'long_link' => $longLink('https://shopee.vn/product/1806348695/45364504999', 'u1-campaign_2026-web'),
                        ]],
                    ]),
                    default => Http::response([
                        'ok' => true,
                        'account' => ['id' => 1, 'aff_id' => '17335480149'],
                        'data' => [[
                            'input' => $productUrl,
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/ShortHarness3',
                            'long_link' => $longLink($productUrl, null),
                        ]],
                    ]),
                };
            },
        ]);

        $client = app(AddLiveTagClient::class);
        $settings = AppSetting::current();
        $slots = ['u1', 'campaign_2026', 'web'];

        $success = $client->createShortLinks(['https://shopee.vn/product/1806348695/45364504028'], '17335480149', $slots, $settings);
        $this->assertTrue($success['ok']);
        $this->assertTrue($success['data'][0]['ok']);
        $this->assertSame('https://s.shopee.vn/ShortHarness1', $success['data'][0]['short_link']);
        $this->assertSame('campaign_2026', $requests[0]['sub2']);
        $this->assertSame('u1', $requests[0]['sub1']);

        $wrongProduct = $client->createShortLinks(['https://shopee.vn/product/1806348695/45364504028'], '17335480149', $slots, $settings);
        $this->assertFalse($wrongProduct['data'][0]['ok']);
        $this->assertNull($wrongProduct['data'][0]['short_link']);

        $missingTracking = $client->createShortLinks(['https://shopee.vn/product/1806348695/45364504028'], '17335480149', $slots, $settings);
        $this->assertFalse($missingTracking['data'][0]['ok']);

        $invalidSlot = $client->createShortLinks(['https://shopee.vn/product/1806348695/45364504028'], '17335480149', ['bad-slot'], $settings);
        $this->assertFalse($invalidSlot['ok']);
        $this->assertStringContainsString('không hợp lệ', (string) $invalidSlot['error']);
    }

    public function test_product_history_hides_upstream_error_details(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'HISTORY_KEY']);
        Http::fake([
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::sequence()
                ->push(['status' => 'error', 'message' => 'SQLSTATE[HY000] [2002] Invalid API key'], 500)
                ->push(['error' => 'internal provider detail'], 429),
        ]);

        $failed = $this->getJson(route('product.history', ['itemId' => '123456789']))
            ->assertStatus(502)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'Không tải được lịch sử giá sản phẩm. Vui lòng thử lại sau.');
        $this->assertStringNotContainsString('SQLSTATE', (string) $failed->json('error'));

        $limited = $this->getJson(route('product.history', ['itemId' => '123456789']))
            ->assertStatus(429)
            ->assertJsonPath('ok', false);
        $this->assertStringNotContainsString('internal provider detail', (string) $limited->json('error'));
    }

    public function test_metadata_api_failure_surfaces_friendly_warning_in_lookup(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'META_KEY']);
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'error',
                'message' => 'Invalid API key',
            ], 401),
        ]);

        $metadata = app(ShopeeProductMetadataService::class)->resolveMetadata('vn', '123456', '987654321', null, null, 70);
        $this->assertNull($metadata['product_price_vnd']);
        $this->assertSame('Tạm thời chưa lấy được dữ liệu giá, vui lòng thử lại sau ít phút.', $metadata['data_warning']);

        $this->post(route('seo.check-price'), ['input' => 'https://shopee.vn/product/123456/987654321'])
            ->assertOk()
            ->assertSee('Tạm thời chưa lấy được dữ liệu giá, vui lòng thử lại sau ít phút.')
            ->assertSee('Chưa có dữ liệu giá');
    }

    public function test_voucher_catalog_deduplicates_addlivetag_code_when_accesstrade_state_is_unknown(): void
    {
        config([
            'vouchers.accesstrade_token' => 'token',
            'vouchers.addlivetag_enabled' => true,
        ]);
        AppSetting::current(fresh: true);

        VoucherFeed::query()->create([
            'source' => 'accesstrade',
            'synced_at' => now(),
            'items' => [[
                'id' => 'at-save50',
                'code' => 'SAVE50',
                'title' => 'Giảm 50.000đ toàn sàn',
                'description' => '',
                'starts_at' => null,
                'ends_at' => null,
            ]],
        ]);
        VoucherFeed::query()->create([
            'source' => 'addlivetag',
            'synced_at' => now(),
            'items' => [[
                'id' => 'alt-save50',
                'code' => 'save50',
                'title' => 'Mã Shopee',
                'description' => '',
                'starts_at' => null,
                'ends_at' => null,
            ]],
        ]);

        $snapshot = app(VoucherCatalog::class)->snapshot(app(VoucherSyncService::class));
        $matching = $snapshot['items']->filter(fn (array $item): bool => strcasecmp((string) $item['code'], 'SAVE50') === 0)->values();

        $this->assertCount(1, $matching);
        $this->assertSame('accesstrade', $matching[0]['source']);
        $this->get(route('vouchers.index'))->assertOk()->assertSee('Giảm 50.000đ toàn sàn');
    }

    public function test_seo_origin_setting_controls_share_links_schema_and_robots(): void
    {
        $this->app->instance('env', 'production');
        AppSetting::current(fresh: true)->applySectionPayload('seo', [
            'seo_origin' => 'https://new.example.test',
        ]);
        Article::factory()->published()->create(['slug' => 'share-origin', 'title' => 'Bài chia sẻ origin']);
        $product = ProductSeoSnapshot::factory()->create(['slug' => 'origin-item', 'name' => 'Sản phẩm chia sẻ origin']);

        $this->get('https://new.example.test/huong-dan/share-origin')->assertOk()
            ->assertSee('data-copy-text="https://new.example.test/huong-dan/share-origin"', false);
        $this->get('https://new.example.test/huong-dan')->assertOk()
            ->assertSee('https://new.example.test/huong-dan/share-origin', false);
        $this->get('https://new.example.test/lich-su-gia-san-pham/'.$product->publicSlug())->assertOk()
            ->assertSee('data-copy-text="https://new.example.test/lich-su-gia-san-pham/'.$product->publicSlug().'"', false);
        $this->get('https://new.example.test/lich-su-gia-san-pham')->assertOk()
            ->assertSee('https://new.example.test/lich-su-gia-san-pham/'.$product->publicSlug(), false);

        $robots = app(SeoController::class)->robots(app(SeoManager::class));
        $this->assertSame(200, $robots->getStatusCode());
        $robotsBody = (string) $robots->getContent();
        $this->assertStringContainsString('Allow: /', $robotsBody);
        $this->assertStringNotContainsString('Disallow:', $robotsBody);
        $this->assertStringContainsString('Sitemap: https://new.example.test/sitemap.xml', $robotsBody);
    }

    public function test_sitemap_group_entries_are_cached(): void
    {
        Article::factory()->published()->create(['slug' => 'cached-guide']);
        $seo = app(SeoManager::class);

        DB::enableQueryLog();
        $first = $seo->sitemapGroupEntries('articles', []);
        $firstQueries = DB::getQueryLog();
        $this->assertNotEmpty($first);

        DB::flushQueryLog();
        $second = $seo->sitemapGroupEntries('articles', []);
        $secondQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertLessThan(count($firstQueries), count($secondQueries));
        $this->assertEmpty(array_filter($secondQueries, static fn (array $query): bool => str_contains(strtolower($query['query']), 'slug')));
    }

    public function test_home_trust_strip_reflects_withdrawal_fee_setting(): void
    {
        AppSetting::current(fresh: true)->update(['withdrawal_fee_vnd' => 5000]);
        AppSetting::current(fresh: true);

        $this->get(route('converter.index'))->assertOk()
            ->assertSee('Rút về ngân hàng phí 5.000đ')
            ->assertDontSee('Rút về ngân hàng 0đ phí');

        AppSetting::current(fresh: true)->update(['withdrawal_fee_vnd' => 0]);
        AppSetting::current(fresh: true);
        $this->get(route('converter.index'))->assertOk()
            ->assertSee('Rút về ngân hàng 0đ phí');
    }

    public function test_product_prefill_accepts_supported_storefronts_and_slug_links(): void
    {
        $this->get(route('seo.check-price', ['product' => 'https://shopee.sg/Ten-San-Pham-i.123456.789012']))
            ->assertOk()
            ->assertSee('value="https://shopee.sg/product/123456/789012"', false);

        $this->get(route('converter.index', ['product' => 'https://shopee.sg/product/123456/789012']))
            ->assertOk()
            ->assertSee('value="https://shopee.sg/product/123456/789012"', false);

        $this->get(route('converter.index', ['product' => 'https://evil.example/product/1/2']))
            ->assertOk()
            ->assertDontSee('evil.example');
    }

    public function test_internal_analytics_requires_signed_token_and_limits_per_session_and_ip(): void
    {
        config(['internal-analytics.enabled' => true]);
        $payload = ['metric' => 'page_view', 'dimension' => 'converter'];
        $service = app(InternalAnalyticsService::class);
        $token = $service->issueToken($service->requestBinding(HttpRequest::create('/', 'POST')));

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 browser'])
            ->postJson(route('analytics.internal'), $payload)
            ->assertForbidden();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 browser', 'Sec-Fetch-Site' => 'same-origin'])
            ->postJson(route('analytics.internal'), $payload)
            ->assertForbidden();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 browser', 'X-Internal-Analytics-Token' => $token.'tampered'])
            ->postJson(route('analytics.internal'), $payload)
            ->assertForbidden();
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 browser',
            'X-Internal-Analytics-Token' => $service->issueToken('ip:203.0.113.9'),
        ])->postJson(route('analytics.internal'), $payload)->assertForbidden();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 browser', 'X-Internal-Analytics-Token' => $token])
            ->postJson(route('analytics.internal'), $payload)
            ->assertNoContent();

        $limited = false;
        for ($i = 0; $i < 650; $i++) {
            $response = $this->withHeaders([
                'User-Agent' => 'Mozilla/5.0 browser',
                'X-Internal-Analytics-Token' => $token,
            ])->postJson(route('analytics.internal'), $payload);
            if ($response->status() === 429) {
                $limited = true;
                break;
            }
        }
        $this->assertTrue($limited);
    }

    public function test_paste_icon_renders_svg_shape_on_lookup_tools(): void
    {
        $this->get(route('seo.check-price'))->assertOk()
            ->assertSee('M9 14h6', false);
    }

    public function test_price_history_index_uses_stored_eligibility_columns_for_sql_pagination(): void
    {
        $eligible = ProductSeoSnapshot::factory()->create(['name' => 'Sản phẩm tốt 1']);
        $invalid = ProductSeoSnapshot::factory()->create([
            'name' => 'Lỗi',
            'price_points' => [now()->subDay()->toDateString() => 100000],
        ]);
        ProductSeoSnapshot::factory()->count(51)->create();
        $lastEligible = ProductSeoSnapshot::factory()->create(['name' => 'Sản phẩm cuối trang hai']);

        $eligible->refresh();
        $invalid->refresh();
        $this->assertTrue($eligible->seo_eligible);
        $this->assertGreaterThanOrEqual(80, $eligible->seo_quality_score);
        $this->assertFalse($invalid->seo_eligible);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route('seo.price.index', ['page' => 1]))->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $response->assertSee('Sản phẩm tốt 1')->assertSee('?page=2', false)->assertDontSee('Lỗi');
        $snapshotQueries = $queries->filter(fn (string $query): bool => str_contains($query, 'product_seo_snapshots'));
        $this->assertTrue($snapshotQueries->contains(fn (string $query): bool => str_contains($query, 'seo_eligible')));
        $this->assertTrue($snapshotQueries->contains(fn (string $query): bool => str_contains(strtolower($query), 'limit 50')));

        $this->get(route('seo.price.index', ['page' => 2]))->assertOk()->assertSee($lastEligible->name);
    }

    public function test_general_affiliate_links_cache_short_url_resolution(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17335480149',
            'is_active' => true,
        ]);
        Http::fake([
            'https://s.shopee.vn/cached1' => Http::response('', 302, [
                'Location' => 'https://shopee.vn/product/1806348695/45364504028',
            ]),
        ]);

        $service = app(ShopeeAffiliateService::class);
        $first = $service->buildGeneralAffiliateUrl('https://s.shopee.vn/cached1', null, 'deals_campaign');
        $second = $service->buildGeneralAffiliateUrl('https://s.shopee.vn/cached1', null, 'deals_campaign');

        foreach ([$first, $second] as $built) {
            $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $built);
            $query = [];
            parse_str((string) parse_url($built, PHP_URL_QUERY), $query);
            $this->assertSame('https://shopee.vn/product/1806348695/45364504028', $query['origin_link']);
            $this->assertSame('17335480149', $query['affiliate_id']);
            $this->assertStringContainsString('deals_campaign', (string) $query['sub_id']);
        }
        Http::assertSentCount(1);
    }

    public function test_missing_affiliate_configuration_fails_closed_and_notifies_admins_once(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(ShopeeAffiliateService::class);

        $this->assertSame('', $service->buildGeneralAffiliateUrl('https://shopee.vn/m/12-12', null, 'deals_campaign'));
        $this->assertSame('', $service->buildGeneralAffiliateUrl('https://shopee.vn/shop/123', null, 'deals_shop'));
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_voucher_catalog_dedupe_keeps_higher_priority_status_for_same_code(): void
    {
        config([
            'vouchers.accesstrade_token' => 'token',
            'vouchers.addlivetag_enabled' => true,
        ]);
        $now = now();
        VoucherFeed::query()->create([
            'source' => 'accesstrade',
            'synced_at' => $now,
            'items' => [
                [
                    'id' => 'at-expired',
                    'code' => 'PRIORITY50',
                    'title' => 'Mã hết hạn từ Accesstrade',
                    'description' => '',
                    'starts_at' => $now->copy()->subDays(2)->timestamp,
                    'ends_at' => $now->copy()->subHour()->timestamp,
                ],
                [
                    'id' => 'at-active',
                    'code' => 'KEEPACTIVE',
                    'title' => 'Mã đang chạy từ Accesstrade',
                    'description' => '',
                    'starts_at' => $now->copy()->subHour()->timestamp,
                    'ends_at' => $now->copy()->addHour()->timestamp,
                ],
            ],
        ]);
        VoucherFeed::query()->create([
            'source' => 'addlivetag',
            'synced_at' => $now,
            'items' => [
                [
                    'id' => 'alt-active',
                    'code' => 'priority50',
                    'title' => 'Mã đang chạy từ AddLiveTag',
                    'description' => '',
                    'starts_at' => $now->copy()->subHour()->timestamp,
                    'ends_at' => $now->copy()->addHour()->timestamp,
                ],
                [
                    'id' => 'alt-expired',
                    'code' => 'keepactive',
                    'title' => 'Mã hết hạn từ AddLiveTag',
                    'description' => '',
                    'starts_at' => $now->copy()->subDays(2)->timestamp,
                    'ends_at' => $now->copy()->subHour()->timestamp,
                ],
            ],
        ]);

        $snapshot = app(VoucherCatalog::class)->snapshot(app(VoucherSyncService::class));

        $priority = $snapshot['items']->filter(fn (array $item): bool => strcasecmp((string) $item['code'], 'PRIORITY50') === 0)->values();
        $this->assertCount(1, $priority);
        $this->assertSame('addlivetag', $priority[0]['source']);
        $this->assertSame('active', $priority[0]['status']);
        $this->assertSame('alt-active', $priority[0]['id']);

        $kept = $snapshot['items']->filter(fn (array $item): bool => strcasecmp((string) $item['code'], 'KEEPACTIVE') === 0)->values();
        $this->assertCount(1, $kept);
        $this->assertSame('accesstrade', $kept[0]['source']);
        $this->assertSame('active', $kept[0]['status']);
        $this->assertSame('at-active', $kept[0]['id']);
    }

    public function test_seo_search_insights_uses_dynamic_seo_origin(): void
    {
        AppSetting::current(fresh: true)->applySectionPayload('seo', [
            'seo_origin' => 'https://new.example.test',
        ]);
        config(['seo.google_reporting_enabled' => false]);
        $today = now()->toDateString();
        $insights = app(SeoSearchInsights::class);
        $insights->import([
            'property' => 'https://new.example.test/',
            'from' => $today,
            'to' => $today,
            'daily' => [['date' => $today, 'clicks' => 1, 'impressions' => 2, 'position' => 1, 'ctr' => 50]],
            'query_pages' => [['query' => 'test', 'page' => 'https://new.example.test/a', 'clicks' => 1, 'impressions' => 2, 'position' => 1, 'ctr' => 50]],
        ]);

        $this->assertSame('manual_google_snapshot', $insights->report()['source']);
        $this->assertSame('https://new.example.test/', $insights->report()['data']['property']);
    }
}

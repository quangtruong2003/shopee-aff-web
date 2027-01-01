<?php

namespace Tests\Feature;

use App\Filament\Pages\AddLiveTagTools;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeProductMetadataService;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AddLiveTagIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_telegram_preview_routes_are_removed(): void
    {
        $this->get('/admin/telegram-preview')->assertNotFound();
        $this->post('/admin/telegram-preview/send')->assertNotFound();
        $this->get('/product-previews/telegram/'.str_repeat('a', 64).'.png')->assertNotFound();
    }

    public function test_admin_can_probe_each_key_without_saving_or_rotating(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $setting = AppSetting::current(fresh: true);
        $setting->update([
            'shopee_data_api_key' => 'SAVED_MAIN',
            'shopee_data_api_extra_keys' => ['EXTRA_KEY'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::sequence()
                ->push(['status' => 'success', 'productInfo' => ['itemId' => 1589295236, 'productName' => 'Probe product']])
                ->pushStatus(429)
                ->pushStatus(401),
        ]);

        $page = Livewire::test(ManageSettings::class, ['section' => 'shopee'])
            ->set('data.shopee_data_api_key', 'UNSAVED_MAIN')
            ->set('data.shopee_data_api_extra_keys', [['key' => 'EXTRA_KEY']])
            ->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'))
            ->assertSee('Kết nối thành công');
        $extraId = array_key_first($page->get('data.shopee_data_api_extra_keys'));
        $page->callAction(TestAction::make('testDataKey')->schemaComponent("shopee_data_api_extra_keys.{$extraId}.key"))
            ->assertSee('Đã chạm giới hạn API')
            ->callAction(TestAction::make('testDataKey')->schemaComponent("shopee_data_api_extra_keys.{$extraId}.key"))
            ->assertSee('Key không hợp lệ hoặc thiếu quyền');

        $keys = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->header('X-API-Key'))->all();
        $this->assertSame([['UNSAVED_MAIN'], ['EXTRA_KEY'], ['EXTRA_KEY']], $keys);
        $this->assertSame('SAVED_MAIN', $setting->fresh()->shopee_data_api_key);
        $this->assertSame(['EXTRA_KEY'], $setting->fresh()->shopee_data_api_extra_keys);
        $this->assertNull(Cache::get('addlivetag.data.key_cursor.data.addlivetag.com'));
    }

    public function test_credential_actions_keep_native_field_parent_and_task_order(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Http::preventStrayRequests();
        // Clear is available only for a persisted credential, while the blank-keep form stays masked.
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'stored-native-main-fixture', 'shopee_data_api_extra_keys' => ['stored-native-extra-fixture']]);

        $page = Livewire::test(ManageSettings::class, ['section' => 'shopee'])
            ->set('data.shopee_data_api_extra_keys', [['key' => '']]);
        $extraId = array_key_first($page->get('data.shopee_data_api_extra_keys'));
        $form = $page->instance()->getSchema('form');

        $cases = [
            ['shopee_data_api_key', TextInput::class, ['testDataKey', 'clear_shopee_data_api_key']],
            ["shopee_data_api_extra_keys.{$extraId}.key", TextInput::class, ['testDataKey']],
            ['shopee_data_api_extra_keys', Repeater::class, ['clear_shopee_data_api_extra_keys']],
        ];

        foreach ($cases as [$path, $type, $expected]) {
            $field = $form->getComponentByStatePath($path);
            $this->assertInstanceOf($type, $field);
            $slot = $field->getChildSchema(Field::AFTER_CONTENT_SCHEMA_KEY);
            $this->assertNotNull($slot);
            $actions = $slot->getComponents();
            $this->assertSame($expected, array_map(static fn ($action): string => $action->getName(), $actions));
            foreach ($actions as $action) {
                $this->assertSame($field, $action->getSchemaComponent());
            }
        }
    }

    public function test_fresh_retry_replaces_stale_product_before_display(): void
    {
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['productInfo' => ['price' => 44011000, 'warning' => 'Using cached data - API fetch failed']])
            ->push(['productInfo' => ['price' => 43211000]]);

        $service = app(ShopeeProductMetadataService::class);
        $fresh = $service->resolveMetadata('vn', '1', '123');
        $this->assertSame(43211000, $fresh['product_price_vnd']);
        $this->assertNull($fresh['data_warning']);
        $this->assertSame($fresh, $service->resolveMetadata('vn', '1', '123'));
        Http::assertSentCount(2);
    }

    public function test_stale_product_retries_once_and_recovers_after_a_short_cache_window(): void
    {
        $this->freezeTime();
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['warning' => 'Using cached data - API fetch failed', 'productInfo' => ['price' => 44011000]])
            ->pushStatus(503)
            ->push(['productInfo' => ['price' => 43211000]]);

        $service = app(ShopeeProductMetadataService::class);
        $old = $service->resolveMetadata('vn', '1', '123');
        $this->assertSame(44011000, $old['product_price_vnd']);
        $this->assertStringContainsString('lần cập nhật trước', $old['data_warning']);
        $this->assertSame($old, $service->resolveMetadata('vn', '1', '123'));
        Http::assertSentCount(2);

        $this->travel(61)->seconds();
        $fresh = $service->resolveMetadata('vn', '1', '123');
        $this->assertSame(43211000, $fresh['product_price_vnd']);
        $this->assertNull($fresh['data_warning']);
        $this->travel(2)->minutes();
        $this->assertSame($fresh, $service->resolveMetadata('vn', '1', '123'));
        Http::assertSentCount(3);
    }

    public function test_stale_batch_product_refreshes_on_the_next_lookup_after_one_minute(): void
    {
        $this->freezeTime();
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['products' => [['itemId' => 123, 'status' => 'stale', 'productInfo' => ['price' => 10000]]]])
            ->push(['productInfo' => ['price' => 12000]]);

        $service = app(ShopeeProductMetadataService::class);
        $service->prewarmBatchCache(['123', '456']);
        $this->assertNotNull($service->resolveMetadata('vn', '1', '123')['data_warning']);
        $this->travel(61)->seconds();
        $this->assertSame(12000, $service->resolveMetadata('vn', '1', '123')['product_price_vnd']);
    }

    public function test_data_requests_rotate_distinct_addlivetag_keys_across_endpoints(): void
    {
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_extra_keys' => ['ALT_ENV_KEY', 'ALT_EXTRA_KEY'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'success',
                'productInfo' => ['itemId' => 123, 'productName' => 'Sản phẩm mẫu'],
            ]),
            'https://data.addlivetag.com/product-data/product-data-batch.php' => Http::response([
                'status' => 'success',
                'products' => [],
            ]),
        ]);

        $this->assertTrue(app(AddLiveTagClient::class)->getProductData('123')['ok']);
        $this->assertTrue(app(AddLiveTagClient::class)->getProductData('123')['ok']);
        $this->assertTrue(app(AddLiveTagClient::class)->getProductDataBatch(['123'])['ok']);
        $this->assertTrue(app(AddLiveTagClient::class)->getProductData('123', bypassCache: true)['ok']);

        $keys = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->header('X-API-Key'))->all();
        $this->assertSame([['ALT_ENV_KEY'], ['ALT_EXTRA_KEY'], ['ALT_ENV_KEY']], $keys);
    }

    public function test_data_requests_are_balanced_over_all_available_keys(): void
    {
        config(['shopee.data_api_key' => null]);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'KEY_A',
            'shopee_data_api_extra_keys' => ['KEY_B', 'KEY_C', 'KEY_D', 'KEY_A'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'success',
                'productInfo' => ['itemId' => 123, 'productName' => 'Probe product'],
            ]),
        ]);

        for ($i = 0; $i < 12; $i++) {
            $this->assertTrue(app(AddLiveTagClient::class)->getProductData('123', bypassCache: true)['ok']);
        }

        $keys = Http::recorded()->map(fn (array $exchange): string => $exchange[0]->header('X-API-Key')[0])->all();
        $this->assertSame(array_merge(...array_fill(0, 3, ['KEY_A', 'KEY_B', 'KEY_C', 'KEY_D'])), $keys);
    }

    public function test_healthy_keys_remain_balanced_while_another_key_cools_down(): void
    {
        $this->freezeTime();
        config(['shopee.data_api_key' => null]);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'KEY_A',
            'shopee_data_api_extra_keys' => ['KEY_B', 'KEY_C'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => function (Request $request) {
                if ($request->hasHeader('X-API-Key', 'KEY_A')) {
                    return Http::response([], 429, ['Retry-After' => '120']);
                }

                return Http::response([
                    'status' => 'success',
                    'productInfo' => ['itemId' => 123, 'productName' => 'Probe product'],
                ]);
            },
        ]);

        $client = app(AddLiveTagClient::class);
        $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);
        }

        $keys = Http::recorded()->map(fn (array $exchange): string => $exchange[0]->header('X-API-Key')[0])->all();
        $this->assertSame(['KEY_A', 'KEY_B'], array_slice($keys, 0, 2));
        $this->assertSame(array_merge(...array_fill(0, 5, ['KEY_C', 'KEY_B'])), array_slice($keys, 2));
    }

    public function test_data_requests_skip_limited_keys_until_each_retry_after_expires(): void
    {
        $this->freezeTime();
        config(['shopee.data_api_key' => null]);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_extra_keys' => ['ALT_FIRST_KEY', 'ALT_SECOND_KEY'],
        ]);

        $product = ['status' => 'success', 'productInfo' => ['itemId' => 123, 'productName' => 'Sản phẩm mẫu']];
        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::sequence()
                ->pushStatus(429, ['Retry-After' => '120'])
                ->push($product)
                ->pushStatus(429, ['Retry-After' => now('UTC')->addSeconds(240)->toRfc7231String()])
                ->push($product)
                ->push($product)
                ->push($product),
        ]);

        $client = app(AddLiveTagClient::class);
        $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);
        $this->assertSame(429, $client->getProductData('123', bypassCache: true)['http_status']);
        $this->assertSame(429, $client->getProductData('123', bypassCache: true)['http_status']);
        Http::assertSentCount(3);

        $this->travel(121)->seconds();
        $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);
        $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);
        $this->travel(120)->seconds();
        $this->assertTrue($client->getProductData('123', bypassCache: true)['ok']);

        $keys = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->header('X-API-Key'))->all();
        $this->assertSame([
            ['ALT_FIRST_KEY'], ['ALT_SECOND_KEY'], ['ALT_SECOND_KEY'],
            ['ALT_FIRST_KEY'], ['ALT_FIRST_KEY'], ['ALT_SECOND_KEY'],
        ], $keys);
    }

    public function test_product_history_endpoint_restricts_commission_history_to_admins(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_KEY_123',
            'shopee_data_api_base_rate' => 8.0,
            'shopee_data_api_cap_vnd' => 20000,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'status' => 'success',
                'type' => 'both',
                'normalized' => true,
                'range' => ['from' => '2026-09-12', 'to' => '2026-12-10', 'days' => 90],
                'items' => [[
                    'input' => '1589295236',
                    'itemId' => 1589295236,
                    'status' => 'success',
                    'price' => [
                        'count' => 2,
                        'chart' => [
                            'labels' => ['2026-10-01', '2026-11-15'],
                            'price' => [199000, 149000],
                            'originalPrice' => [220000, 220000],
                            'discountPercent' => [10, 32],
                        ],
                        'stats' => [
                            'min' => 149000,
                            'max' => 199000,
                            'avg' => 174000,
                            'minDate' => '2026-11-15',
                            'maxDate' => '2026-10-01',
                            'isLowest' => true,
                            'changeCount' => 1,
                        ],
                        'allTime' => ['minPrice' => 145000, 'maxPrice' => 220000],
                    ],
                    'commission' => [
                        'count' => 2,
                        'chart' => [
                            'labels' => ['2026-10-01', '2026-11-15'],
                            'totalRatePercent' => [6, 10],
                            'sellerRatePercent' => [2, 6],
                            'shopeeRatePercent' => [4, 4],
                            'commission' => [11940, 14900],
                        ],
                        'stats' => [
                            'minTotalRatePercent' => 6,
                            'maxTotalRatePercent' => 10,
                            'lastTotalRatePercent' => 10,
                        ],
                    ],
                ]],
            ], 200),
        ]);

        // Guest requesting type=both only receives price history; commission is hidden.
        $this->getJson(route('product.history', ['itemId' => '1589295236', 'days' => 90, 'type' => 'both']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('price.stats.isLowest', true)
            ->assertJsonPath('commission', null);

        // Admin receives both price and normalized commission history with base_rate & cap sent.
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->getJson(route('product.history', ['itemId' => '1589295236', 'days' => 90, 'type' => 'both']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('normalized', true)
            ->assertJsonPath('commission.stats.maxTotalRatePercent', 10);

        Http::assertSent(fn ($req) => str_contains($req->url(), 'price-tracking/history.php')
            && ($req['type'] ?? null) === 'both'
            && (string) ($req['base_rate'] ?? '') === '8'
            && (string) ($req['cap'] ?? '') === '20000');
    }

    public function test_deals_shell_renders_real_controls_without_calling_external_api(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'SHELL_TEST_KEY']);
        Http::preventStrayRequests();
        Http::fake();

        $this->get(route('deals.index'), ['X-Deals-Shell' => '1'])
            ->assertOk()
            ->assertSee('data-deferred-deals', false)
            ->assertSee('Bộ lọc')
            ->assertSee('Sắp xếp')
            ->assertSee('data-skeleton-variant="products"', false);
        $this->get(route('deals.index', ['tab' => 'campaigns', 'partial' => 1]), [
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Deals-Shell' => '1',
        ])->assertOk()->assertSee('data-skeleton-variant="campaigns"', false)->assertSee('sp-search-input', false);
        $this->get(route('deals.index', ['tab' => 'shops']), ['Sec-Fetch-Mode' => 'navigate'])
            ->assertOk()->assertSee('data-deferred-deals', false)->assertSee('data-skeleton-variant="shops"', false);

        Http::assertNothingSent();
    }

    public function test_deals_refreshes_stale_offer_feed_before_display(): void
    {
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['products' => [['name' => 'Old offer', 'price' => 100000]], 'stale' => true, 'warning' => 'Using cached data - API fetch failed'])
            ->push(['products' => [['name' => 'Fresh offer', 'price' => 90000]]]);

        $client = app(AddLiveTagClient::class);
        $feed = $client->getOffers('product', ['limit' => 25]);
        $this->assertTrue($feed['ok']);
        $this->assertFalse($feed['stale']);
        $this->assertNull($feed['warning']);
        $this->assertSame($feed, $client->getOffers('product', ['limit' => 25], cacheOnly: true));
        $this->get(route('deals.index', ['partial' => 1]))
            ->assertOk()->assertDontSee('Đang hiển thị dữ liệu lưu gần đây');
        Http::assertSentCount(2);
    }

    public function test_deals_retains_stale_offer_fallback_briefly_and_recovers(): void
    {
        $this->freezeTime();
        config(['shopee.data_api_key' => 'ALT_ENV_KEY']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['products' => [['name' => 'Old offer', 'price' => 100000]], 'warning' => 'Using cached data - API fetch failed'])
            ->pushStatus(503)
            ->push(['products' => [['name' => 'Fresh offer', 'price' => 90000]]]);

        $client = app(AddLiveTagClient::class);
        $feed = $client->getOffers('product', ['limit' => 25]);
        $this->assertTrue($feed['ok']);
        $this->assertNotNull($feed['warning']);
        $this->get(route('deals.index', ['partial' => 1]))
            ->assertOk()->assertSee('Đang hiển thị dữ liệu lưu gần đây');
        Http::assertSentCount(2);

        $this->travel(61)->seconds();
        $this->assertFalse($client->getOffers('product', ['limit' => 25], cacheOnly: true)['ok']);
        $this->get(route('deals.index', ['partial' => 1]))
            ->assertOk()->assertDontSee('Đang hiển thị dữ liệu lưu gần đây');
        $this->assertNull($client->getOffers('product', ['limit' => 25])['warning']);
        Http::assertSentCount(3);
    }

    public function test_deals_page_handles_unconfigured_and_all_four_offers_endpoints(): void
    {
        // Unconfigured key renders clean empty state without outbound HTTP.
        Http::preventStrayRequests();
        $this->get(route('deals.index'))
            ->assertOk()
            ->assertSee('Tính năng Săn deal chưa được kích hoạt');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'shopee_data_api_key' => 'ALT_DEALS_KEY',
        ]);

        Http::fake([
            'https://data.addlivetag.com/offers/product-offer.php*' => Http::response([
                'status' => 'success',
                'dataSource' => 'db',
                'page' => 1,
                'limit' => 18,
                'hasNextPage' => true,
                'count' => 1,
                'products' => [[
                    'itemId' => 45364504028,
                    'shopId' => 1806348695,
                    'name' => 'Bình Giữ Nhiệt Inox 316 Cao Cấp',
                    'shopName' => 'Home Official',
                    'image' => 'https://cf.shopee.vn/file/sample-deal',
                    'link' => 'https://shopee.vn/product/1806348695/45364504028',
                    'commissionRate' => 0.15,
                    'price' => 200000,
                    'sales' => 1250,
                    'rating' => 4.9,
                ]],
            ], 200),
            'https://data.addlivetag.com/offers/shopee-offer.php*' => Http::response([
                'status' => 'success',
                'page' => 1,
                'limit' => 18,
                'hasNextPage' => false,
                'count' => 1,
                'offers' => [
                    [
                        'name' => 'Siêu Sale 12.12 Hoàn Tiền Cực Sốc',
                        'commissionRate' => 0.12,
                        'image' => 'https://cf.shopee.vn/file/banner-1212',
                        'link' => 'https://shopee.vn/m/12-12',
                        'endTime' => time() + 86400,
                    ],
                    [
                        'name' => 'Social media - Special commission rate during 01.12.2026 - 31.12.2026 - Health',
                        'commissionRate' => 0.025,
                        'image' => 'https://cf.shopee.vn/file/health-icon',
                        'link' => 'https://shopee.vn/m/health',
                        'endTime' => time() + 86400,
                    ],
                ],
            ], 200),
            'https://data.addlivetag.com/offers/shop-offer.php*' => Http::response([
                'status' => 'success',
                'page' => 1,
                'limit' => 18,
                'hasNextPage' => false,
                'count' => 1,
                'shops' => [[
                    'shopId' => 1608621545,
                    'name' => 'Coolmate Official Store',
                    'commissionRate' => 0.14,
                    'rating' => 4.95,
                    'remainingBudget' => 50000000,
                    'image' => 'https://cf.shopee.vn/file/shop-logo',
                    'link' => 'https://shopee.vn/shop/1608621545',
                ]],
            ], 200),
            'https://data.addlivetag.com/offers/shop-products.php*' => Http::response([
                'status' => 'success',
                'shopId' => 1608621545,
                'shopName' => 'Coolmate Official Store',
                'page' => 1,
                'limit' => 24,
                'hasNextPage' => false,
                'count' => 1,
                'products' => [[
                    'itemId' => 999888777,
                    'shopId' => 1608621545,
                    'name' => 'Áo Thun Cotton Compact Coolmate',
                    'image' => 'https://cf.shopee.vn/file/coolmate-tee',
                    'link' => 'https://shopee.vn/product/1608621545/999888777',
                    'commissionRate' => 0.14,
                    'price' => 199000,
                    'sales' => 5200,
                    'rating' => 4.9,
                ]],
            ], 200),
        ]);

        // Product offers tab: floor(200,000 * 15% * 70%) = 21,000đ, direct "Mở Shopee" link via /deals/go (DANH MỤC hidden)
        $products = $this->get(route('deals.index', ['tab' => 'products', 'q' => 'binh giu nhiet']))
            ->assertOk()
            ->assertDontSee('DANH MỤC')
            ->assertSee('Tất cả danh mục')
            ->assertSee('Bộ lọc')
            ->assertSee('Bình Giữ Nhiệt Inox 316 Cao Cấp')
            ->assertSee('Hoàn ~21.000đ')
            ->assertDontSee('data-commission=', false)
            ->assertDontSee('HH 15%')
            ->assertSee('Đã bán 1,2k')
            ->assertSee('Mở Shopee')
            ->assertDontSee('id="convertForm"', false)
            ->assertSee(route('deals.go', ['shop_id' => '1806348695', 'item_id' => '45364504028']))
            ->assertSee('Xem thêm sản phẩm');
        // Other routes' loading shells live in inert templates outside the visible main.
        $main = explode('</main>', explode('<main ', $products->getContent(), 2)[1] ?? '', 2)[0];
        $this->assertStringNotContainsString('Tạo link hoàn tiền', $main);

        $this->get(route('deals.index', ['tab' => 'products', 'q' => 'binh giu nhiet']), ['Sec-Fetch-Mode' => 'navigate'])
            ->assertOk()
            ->assertSee('Bình Giữ Nhiệt Inox 316 Cao Cấp')
            ->assertDontSee('data-deferred-deals', false);
        Http::assertSentCount(1);

        // Local price/commission filters + price sort
        $this->get(route('deals.index', [
            'q' => 'binh giu nhiet',
            'price_min' => 100000,
            'price_max' => 300000,
            'comm_min' => 10,
            'sort' => 'price_asc',
        ]))
            ->assertOk()
            ->assertSee('Bình Giữ Nhiệt Inox 316 Cao Cấp');

        $this->get(route('deals.index', ['cashback_min' => 10]))
            ->assertOk()->assertSee('Bình Giữ Nhiệt Inox 316 Cao Cấp');
        $this->get(route('deals.index', ['cashback_min' => 11]))
            ->assertOk()->assertSee('Bình Giữ Nhiệt Inox 316 Cao Cấp')->assertDontSee('Tỷ lệ hoàn dự kiến');

        // Filtering out of price range returns clean filtered empty state
        $this->get(route('deals.index', ['price_min' => 500000]))
            ->assertOk()
            ->assertSee('Không tìm thấy sản phẩm phù hợp')
            ->assertDontSee('Bình Giữ Nhiệt Inox 316 Cao Cấp');

        // Campaigns tab: voucher ticket renders clean badge + affiliate tracking when account is active
        AffiliateAccount::create(['name' => 'Campaign Aff', 'affiliate_id' => '17335480149', 'is_active' => true]);
        $this->get(route('deals.index', ['tab' => 'campaigns']))
            ->assertOk()
            ->assertSee('Siêu Sale 12.12 Hoàn Tiền Cực Sốc')
            ->assertSee('Ưu đãi hoa hồng đặc biệt ngành Sức khỏe')
            ->assertSee('Mở Shopee')
            ->assertSee('https://s.shopee.vn/an_redir?');

        // Shops tab
        $this->get(route('deals.index', ['tab' => 'shops']))
            ->assertOk()
            ->assertSee('Coolmate Official Store')
            ->assertSee('Xem sản phẩm shop');

        // Shop products drill-down (AJAX partial)
        $this->get(route('deals.index', ['tab' => 'shops', 'shop_id' => 1608621545, 'partial' => 1]), [
            'X-Requested-With' => 'XMLHttpRequest',
        ])
            ->assertOk()
            ->assertSee('Áo Thun Cotton Compact Coolmate')
            ->assertSee('Coolmate Official Store')
            ->assertSee('Mở Shopee');
    }

    public function test_deals_go_converts_and_redirects_directly_to_shopee_and_rejects_invalid_ids(): void
    {
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => '17335480149', 'is_active' => true]);
        $member = User::factory()->acceptedTerms()->create();

        Http::preventStrayRequests();

        // Direct browser click -> 302 redirect to affiliate link + persists ConvertedLink with user tracking code
        $response = $this->actingAs($member)->get(route('deals.go', [
            'shop_id' => '1806348695',
            'item_id' => '45364504028',
        ]));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $location);
        $this->assertStringContainsString('17335480149', $location);
        $this->assertStringContainsString($member->attribution_code, $location);
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));

        $this->assertDatabaseHas('converted_links', [
            'user_id' => $member->id,
            'shop_id' => '1806348695',
            'item_id' => '45364504028',
        ]);

        // JSON mode (used by 1-tap copy icon on card) returns the affiliate_link directly
        $this->actingAs($member)
            ->getJson(route('deals.go', ['shop_id' => '1806348695', 'item_id' => '45364504028']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('shop_id', '1806348695')
            ->assertJsonPath('item_id', '45364504028')
            ->assertJsonMissingPath('cashback_rate_percent');

        // Anti open-redirect / injection: non-numeric IDs are strictly rejected
        $this->getJson(route('deals.go', ['shop_id' => 'https://evil.test', 'item_id' => '123']))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->get(route('deals.go', ['shop_id' => '0', 'item_id' => 'abc']))
            ->assertRedirect(route('deals.index'))
            ->assertSessionHas('error');
    }

    public function test_shortlink_api_generates_short_url_when_enabled_and_falls_back_on_error_or_429(): void
    {
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => '17335480149', 'is_active' => true]);
        $user = User::factory()->acceptedTerms()->create();

        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_SHORT_KEY',
            'shopee_data_api_extra_keys' => ['ALT_SHORT_EXTRA_KEY'],
            'shopee_shortlink_enabled' => true,
            'shopee_shortlink_aff_id' => null,
        ]);
        AppSetting::current(fresh: true)->saveShortlinkFallbackChain([
            ['key' => AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER, 'enabled' => true],
            ['key' => AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG, 'enabled' => true],
            ['key' => AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO, 'enabled' => true],
            ['key' => AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR, 'enabled' => true],
        ]);

        $shortlinkAttempt = 0;
        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'success',
                'productInfo' => ['itemId' => 45364504028, 'productName' => 'Sản phẩm Test Short', 'price' => 100000],
            ], 200),
            'https://addlivetag.com/api/v1/shopee-link.php*' => function (Request $request) use (&$shortlinkAttempt) {
                $shortlinkAttempt++;
                $payload = $request->data();
                $slots = [];
                foreach (range(1, 5) as $slot) {
                    $slots[] = (string) ($payload['sub'.$slot] ?? '');
                }
                while ($slots !== [] && end($slots) === '') {
                    array_pop($slots);
                }
                $utmContent = implode('-', $slots);
                $productUrl = (string) ($payload['urls'][0] ?? '');
                $longLink = static fn (string $affiliateId, ?string $content): string => 'https://shopee.vn/universal-link/product/1806348695/45364504028?utm_source=an_'.$affiliateId
                    .($content !== null && $content !== '' ? '&utm_content='.$content : '');

                return match ($shortlinkAttempt) {
                    1 => Http::response([
                        'ok' => true,
                        'account' => ['id' => 1, 'aff_id' => '17335480149'],
                        'data' => [[
                            'input' => $productUrl,
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/ShortTest99',
                            'long_link' => $longLink('17335480149', $utmContent),
                            'error' => '',
                        ]],
                    ], 200),
                    2 => Http::response([
                        'ok' => true,
                        'account' => ['id' => 2, 'aff_id' => '99999999999'],
                        'data' => [[
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/OtherAccount',
                            'long_link' => $longLink('99999999999', $utmContent),
                        ]],
                    ], 200),
                    3 => Http::response([
                        'ok' => true,
                        'account' => ['id' => 1, 'aff_id' => '17335480149'],
                        'data' => [[
                            'ok' => true,
                            'short_link' => 'https://s.shopee.vn/WrongTracking',
                            'long_link' => $longLink('17335480149', 'wrong_tracking'),
                        ]],
                    ], 200),
                    default => Http::response(['ok' => false, 'error' => 'rate_limited'], 429, ['Retry-After' => '60']),
                };
            },
        ]);

        // 1. Success -> returns short link
        $this->actingAs($user)
            ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/1806348695/45364504028'])
            ->assertOk()
            ->assertJsonPath('affiliate_link', 'https://s.shopee.vn/ShortTest99')
            ->assertJsonPath('is_short_affiliate_link', true);

        foreach (range(1, 2) as $attempt) {
            $response = $this->actingAs($user)
                ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/1806348695/45364504028'])
                ->assertOk()
                ->assertJsonPath('is_short_affiliate_link', false);
            $this->assertStringContainsString('affiliate_id=17335480149', $response->json('affiliate_link'));
        }

        // 429 -> gracefully falls back to an_redir and sets cooldown
        $this->actingAs($user)
            ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/1806348695/45364504028'])
            ->assertOk()
            ->assertJsonPath('is_short_affiliate_link', false);

        $this->assertGreaterThan(0, app(AddLiveTagClient::class)->shortlinkCooldownRemainingSeconds());
        Cache::forget(AddLiveTagClient::SHORTLINK_COOLDOWN_CACHE_KEY);

        AppSetting::current(fresh: true)->update(['shopee_shortlink_enabled' => false]);
        $response = $this->actingAs($user)
            ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/1806348695/45364504028'])
            ->assertOk()
            ->assertJsonPath('is_short_affiliate_link', false);
        $this->assertStringContainsString('affiliate_id=17335480149', $response->json('affiliate_link'));

        AppSetting::current(fresh: true)->update(['shopee_shortlink_enabled' => true, 'shopee_shortlink_aff_id' => '99999999999']);
        $this->actingAs($user)
            ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/1806348695/45364504028'])
            ->assertOk()
            ->assertJsonPath('is_short_affiliate_link', false);

        $shortlinkRequests = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/shopee-link.php'));
        $this->assertCount(4, $shortlinkRequests);
        $this->assertSame(array_fill(0, 4, '17335480149'), $shortlinkRequests
            ->map(fn (array $exchange): string => $exchange[0]['aff_id'])->values()->all());
        $this->assertSame(array_fill(0, 4, ['ALT_SHORT_KEY']), $shortlinkRequests
            ->map(fn (array $exchange): array => $exchange[0]->header('X-API-Key'))->values()->all());
    }

    public function test_conversion_api_sync_calculates_net_commission_keeps_paid_pending_and_commits_cleanly(): void
    {
        $member = User::factory()->create();
        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
            'shopee_data_api_key' => 'ALT_CONV_KEY',
            'shopee_data_api_extra_keys' => ['ALT_CONV_EXTRA_KEY'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response([
                'ok' => true,
                'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => 2],
                'summary' => [
                    'orders' => 2,
                    'gmv' => 500000,
                    'estimated_total_commission' => 45000,
                    'clicks' => 25,
                    'conversion_rate' => 8.0,
                ],
                'data' => [
                    [
                        'order_sn' => 'ORD_PAID_01',
                        'checkout_id' => 'CHK1',
                        'item_id' => '111222',
                        'item_name' => 'Đơn đã thanh toán chưa hoàn thành',
                        'price' => '200000',
                        'order_value' => '200000',
                        'commission' => '25000',
                        'mcn_fee' => '5000', // net = 20,000 -> cashback 70% = 14,000 (MUST stay pending!)
                        'status_code' => 'paid',
                        'utm' => "{$member->attribution_code}-cb-web",
                        'purchase_time' => 1796870400,
                    ],
                    [
                        'order_sn' => 'ORD_DONE_02',
                        'checkout_id' => 'CHK2',
                        'item_id' => '333444',
                        'item_name' => 'Đơn đã hoàn thành',
                        'price' => '300000',
                        'order_value' => '300000',
                        'commission' => '30000',
                        'mcn_fee' => '5000', // net = 25,000 -> cashback 70% = 17,500 (auto-unlocked!)
                        'status_code' => 'completed',
                        'utm' => "{$member->attribution_code}-cb-web",
                        'purchase_time' => 1796874000,
                    ],
                ],
            ], 200),
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);

        $dry = $sync->dryRun(['from' => '2026-12-01', 'to' => '2026-12-10']);
        $this->assertTrue($dry['ok']);
        $this->assertSame(2, $dry['preview']['inserted_rows']);
        $this->assertSame(45000, $dry['preview']['total_net_commission_vnd']);
        $this->assertSame(31500, $dry['preview']['total_cashback_vnd']);

        $committed = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-10']);
        $this->assertTrue($committed['ok']);
        $this->assertNotNull($committed['batch']);

        $member->refresh();
        $this->assertSame(14000, (int) $member->pending_balance);
        $this->assertSame(17500, (int) $member->available_balance);

        $this->assertDatabaseHas('cashback_orders', [
            'order_id' => 'ORD_PAID_01',
            'net_commission_vnd' => 20000,
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        $this->assertDatabaseHas('cashback_orders', [
            'order_id' => 'ORD_DONE_02',
            'net_commission_vnd' => 25000,
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
        ]);

        // Artisan command dry-run succeeds cleanly
        $this->artisan('addlivetag:sync-conversions', ['--from' => '2026-12-01', '--to' => '2026-12-10', '--dry-run' => true])
            ->assertExitCode(0);

        $keys = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->header('X-API-Key'))->all();
        $this->assertSame([['ALT_CONV_KEY'], ['ALT_CONV_KEY'], ['ALT_CONV_KEY']], $keys);
    }

    public function test_filament_admin_pages_manage_addlivetag_settings_sync_and_tools(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);

        // 1. ManageSettings saves tier, cap, shortlink toggle & preserves Open API Option 3
        Livewire::test(ManageSettings::class, ['section' => 'shopee'])
            ->fillForm([
                'brand_name' => 'Shopee Cashback',
                'default_cashback_rate' => 70,
                'first_withdrawal_min_vnd' => 50000,
                'subsequent_withdrawal_min_vnd' => 10000,
                'withdrawal_fee_vnd' => 0,
                'shopee_data_api_key' => 'ALT_ADMIN_KEY',
                'shopee_data_api_extra_keys' => [
                    ['key' => ' ALT_ADMIN_EXTRA_KEY '],
                    ['key' => 'ALT_ADMIN_EXTRA_KEY'],
                ],
                'shopee_data_api_base_rate' => 8,
                'shopee_data_api_cap_vnd' => 20000,
                'shopee_shortlink_enabled' => true,
                'shopee_shortlink_aff_id' => '17335480149',
                'shopee_open_api_app_id' => '173888999',
                'shopee_open_api_secret' => 'OPEN_SECRET',
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $saved = AppSetting::current(fresh: true);
        $this->assertSame(['ALT_ADMIN_KEY', 'ALT_ADMIN_EXTRA_KEY'], $saved->effectiveShopeeDataApiKeys());
        $storedExtraKeys = DB::table('app_settings')->value('shopee_data_api_extra_keys');
        $this->assertIsString($storedExtraKeys);
        $this->assertStringNotContainsString('ALT_ADMIN_EXTRA_KEY', $storedExtraKeys);
        $this->assertSame(8.0, $saved->effectiveShopeeDataApiBaseRate());
        $this->assertSame(20000, $saved->effectiveShopeeDataApiCapVnd());
        $this->assertTrue($saved->isShopeeShortlinkEnabled());
        $this->assertSame('17335480149', $saved->effectiveShopeeShortlinkAffId());
        $this->assertTrue($saved->isShopeeOpenApiConfigured());

        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/search/market.php*' => Http::response([
                'status' => 'success',
                'query' => ['raw' => 'áo mưa', 'matchMode' => 'phrase'],
                'market' => ['totalProducts' => 1200, 'totalShops' => 300, 'totalRevenue' => 500000000, 'avgPrice' => 150000, 'avgCommissionRate' => 0.12, 'maxCommissionRate' => 0.3, 'hhi' => 0.04, 'blueOceanScore' => 42.5, 'sellThroughRate' => 0.2],
                'products' => [[
                    'itemId' => 25171045245,
                    'productName' => 'Áo mưa cánh dơi cao cấp',
                    'shopName' => 'RainShop',
                    'price' => 145000,
                    'commissionRate' => 0.16,
                    'sold7d' => 120,
                    'sold30d' => 450,
                    'growth' => 1.4,
                    'revenue30d' => 65250000,
                ]],
            ], 200),
            'https://data.addlivetag.com/live/cart-suggest.php*' => Http::response([
                'status' => 'success',
                'mode' => 'hot',
                'count' => 1,
                'shops' => 1,
                'poolSize' => 1000,
                'dataAsOf' => '2026-12-10',
                'items' => [[
                    'itemId' => 123456789,
                    'name' => 'Khăn giấy treo tường Top Gia',
                    'price' => 99000,
                    'commissionRate' => 0.15,
                    'estCommission' => 14850,
                    'sold7d' => 500,
                    'sold30d' => 2000,
                    'score' => 95.2,
                    'link' => 'https://shopee.vn/product/1/123456789',
                ]],
                'chunks' => [['https://shopee.vn/product/1/123456789']],
            ], 200),
            'https://data.addlivetag.com/product-data/product-data-batch.php*' => Http::response([
                'status' => 'success',
                'requested' => 2,
                'returned' => 2,
                'summary' => ['fromCache' => 1, 'fromApi' => 0, 'stale' => 1, 'skipped' => 0, 'notFound' => 0, 'invalid' => 0],
                'limits' => ['apiRemaining' => 299, 'dbRemaining' => 1998, 'sourceRateLimited' => false, 'sourceCooldownSeconds' => 0],
                'products' => [
                    [
                        'input' => '1589295236',
                        'itemId' => 1589295236,
                        'status' => 'success',
                        'dataSource' => 'db',
                        'productInfo' => ['productName' => 'SP Batch 1', 'price' => 120000, 'totalRatePercent' => 10, 'commission' => 12000, 'isXtra' => true],
                    ],
                    [
                        'input' => '45364504028',
                        'itemId' => 45364504028,
                        'status' => 'stale',
                        'reason' => 'cache_expired',
                        'productInfo' => ['productName' => 'SP Batch 2', 'price' => 90000],
                    ],
                ],
            ], 200),
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response([
                'ok' => true,
                'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => 1],
                'summary' => ['orders' => 1, 'gmv' => 100000, 'estimated_total_commission' => 10000, 'clicks' => 5, 'conversion_rate' => 20.0],
                'data' => [[
                    'order_sn' => 'ORD_UI_SYNC',
                    'item_id' => '999',
                    'item_name' => 'SP Sync UI',
                    'order_value' => '100000',
                    'commission' => '10000',
                    'mcn_fee' => '0',
                    'status_code' => 'pending',
                    'purchase_time' => 1796870400,
                ]],
            ], 200),
        ]);

        // 2. AddLiveTagTools: Market Search + Live Cart + Batch Lookup
        Livewire::test(AddLiveTagTools::class)
            ->set('marketQuery', 'áo mưa')
            ->call('runMarketSearch')
            ->assertSee('Áo mưa cánh dơi cao cấp')
            ->assertSee('42.5 / 100')
            ->call('setTab', 'live')
            ->call('runLiveCartSuggest')
            ->assertSee('Khăn giấy treo tường Top Gia')
            ->assertSee('Sao chép cụm 1 (1 link)')
            ->call('setTab', 'batch')
            ->set('batchInput', "1589295236\n45364504028")
            ->call('runBatchLookup')
            ->assertSee('SP Batch 1')
            ->assertSee('Quét lại 1 mục cần làm mới');

        // 3. ImportShopeeReport: API Sync Dry-run + Commit
        Livewire::test(ImportShopeeReport::class)
            ->call('runApiSyncDryRun')
            ->assertSet('previewSource', 'api')
            ->assertSee('ORD_UI_SYNC')
            ->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertNotSet('lastBatchSummary', null);

        $this->assertDatabaseHas('cashback_orders', ['order_id' => 'ORD_UI_SYNC']);
    }
}

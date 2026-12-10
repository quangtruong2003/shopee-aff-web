<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeProductCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_extracts_vietnamese_product_title_from_slug_url_and_returns_product_card_metadata(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17335480149',
            'is_active' => true,
        ]);

        $url = 'https://shopee.vn/T%E1%BB%A7-Nh%E1%BB%B1a-Duy-T%C3%A2n-Wing-2-C%C3%A1nh-3-Ng%C4%83n-Treo-Qu%E1%BA%A7n-%C3%81o-Cao-C%E1%BA%A5p-(70x50x160cm)-T%E1%BA%B7ng-K%C3%A8m-M%C3%B3c-%C3%81o--i.571893264.17447805763';

        $res = $this->postJson(route('converter.convert'), ['input' => $url]);
        $res->assertOk()
            ->assertJson([
                'ok' => true,
                'shop_id' => '571893264',
                'item_id' => '17447805763',
                'product_name' => 'Tủ Nhựa Duy Tân Wing 2 Cánh 3 Ngăn Treo Quần Áo Cao Cấp (70x50x160cm) Tặng Kèm Móc Áo',
                'metadata_source' => 'slug',
            ]);

        $this->assertDatabaseHas('converted_links', [
            'item_id' => '17447805763',
            'product_name' => 'Tủ Nhựa Duy Tân Wing 2 Cánh 3 Ngăn Treo Quần Áo Cao Cấp (70x50x160cm) Tặng Kèm Móc Áo',
        ]);
    }

    public function test_open_api_enriches_product_card_with_image_price_rating_and_estimated_cashback(): void
    {
        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'shopee_open_api_app_id' => '173999000',
            'shopee_open_api_secret' => 'SECRET_KEY_123',
        ]);

        Http::fake([
            'https://open-api.affiliate.shopee.vn/graphql' => Http::response([
                'data' => [
                    'productOfferV2' => [
                        'nodes' => [[
                            'productName' => 'Tủ Nhựa Duy Tân Wing 2 Cánh Chính Hãng',
                            'imageUrl' => 'https://cf.shopee.vn/file/vn-11134207-sample',
                            'priceMin' => '1250000',
                            'ratingStar' => '4.9',
                            'sales' => 1420,
                            'shopName' => 'Duy Tân Official Store',
                            'commissionRate' => '0.05',
                        ]],
                    ],
                ],
            ], 200),
        ]);

        $meta = app(ShopeeProductMetadataService::class)->resolveMetadata(
            country: 'vn',
            shopId: '571893264',
            itemId: '17447805763',
            userCashbackRate: 70,
        );

        $this->assertSame('open_api', $meta['metadata_source']);
        $this->assertSame('Tủ Nhựa Duy Tân Wing 2 Cánh Chính Hãng', $meta['product_name']);
        $this->assertSame('https://cf.shopee.vn/file/vn-11134207-sample', $meta['product_image']);
        $this->assertSame(1250000, $meta['product_price_vnd']);
        $this->assertSame(4.9, $meta['product_rating']);
        $this->assertSame(1420, $meta['product_sales']);
        $this->assertSame('Duy Tân Official Store', $meta['shop_name']);
        $this->assertSame(5.0, $meta['estimated_commission_rate']);
        // floor(1,250,000 * 5% * 70%) = 43,750
        $this->assertSame(43750, $meta['estimated_cashback_vnd']);
    }

    public function test_data_api_enriches_bare_short_link_with_real_product_name_price_and_cashback(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17335480149',
            'is_active' => true,
        ]);

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'shopee_data_api_key' => 'ADDLIVETAG_KEY_SECRET_999',
        ]);

        // Verify encrypted storage in DB.
        $rawKey = DB::table('app_settings')->value('shopee_data_api_key');
        $this->assertNotSame('ADDLIVETAG_KEY_SECRET_999', $rawKey);

        Http::fake([
            'https://s.shopee.vn/5VXYfhicoc' => Http::response('', 301, [
                'Location' => 'https://shopee.vn/opaanlp/1806348695/45364504028?uls_trackid=abc',
            ]),
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'success',
                'productInfo' => [
                    'itemId' => 45364504028,
                    'productName' => 'Tai Nghe Bluetooth Chống Ồn Chủ Động ANC Chính Hãng',
                    'image' => 'vn-11134207-7r98o-samplehash123',
                    'price' => 122200,
                    'sales' => 990,
                    'rating' => 4.8,
                    'shopName' => 'Audio Official Mall',
                    'commission' => 21996,
                    'sellerComFinal' => 16497,
                    'shopeeComFinal' => 5499,
                    'dataSource' => 'db',
                ],
            ], 200),
        ]);

        $res = $this->postJson(route('converter.convert'), [
            'input' => 'https://s.shopee.vn/5VXYfhicoc',
        ]);

        $res->assertOk()
            ->assertJson([
                'ok' => true,
                'shop_id' => '1806348695',
                'item_id' => '45364504028',
                'product_name' => 'Tai Nghe Bluetooth Chống Ồn Chủ Động ANC Chính Hãng',
                'product_image' => 'https://cf.shopee.vn/file/vn-11134207-7r98o-samplehash123',
                'product_price_vnd' => 122200,
                'product_rating' => 4.8,
                'product_sales' => 990,
                'shop_name' => 'Audio Official Mall',
                'estimated_commission_rate' => 18.0,
                // floor(21996 * 70%) = 15397
                'estimated_cashback_vnd' => 15397,
                'metadata_source' => 'data_api',
            ]);

        Http::assertSent(function ($request): bool {
            return str_starts_with($request->url(), 'https://data.addlivetag.com/product-data/product-data.php')
                && $request->hasHeader('X-API-Key', 'ADDLIVETAG_KEY_SECRET_999')
                && ($request['item_id'] ?? null) === '45364504028';
        });

        $this->assertDatabaseHas('converted_links', [
            'item_id' => '45364504028',
            'product_name' => 'Tai Nghe Bluetooth Chống Ồn Chủ Động ANC Chính Hãng',
            'product_price_vnd' => 122200,
        ]);
    }

    public function test_hub_commission_rate_is_already_a_percentage(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_url' => 'https://hub.example.test/api/v1/product',
            'shopee_data_api_key' => 'hub-test-read-key',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://hub.example.test/api/v1/product*' => Http::response([
                'status' => 'success',
                'productInfo' => [
                    'itemId' => 45364504028,
                    'shopId' => 1806348695,
                    'productName' => 'Sản phẩm từ Hub',
                    'price' => 100000,
                    'commissionRate' => 0.5,
                    'commission' => null,
                    'dataSource' => 'cache',
                    'stale' => false,
                    'updatedAt' => '2026-12-10T16:30:00+07:00',
                ],
            ]),
        ]);

        $metadata = app(ShopeeProductMetadataService::class)->resolveMetadata('vn', '1806348695', '45364504028');

        $this->assertSame('Sản phẩm từ Hub', $metadata['product_name']);
        $this->assertSame(0.5, $metadata['estimated_commission_rate']);
        $this->assertSame(350, $metadata['estimated_cashback_vnd']);
        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'hub-test-read-key')
            && ($request['item_id'] ?? null) === '45364504028');
    }

    public function test_data_api_connection_tester_handles_success_and_invalid_key(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->update([
            'shopee_data_api_key' => 'BAD_KEY',
        ]);

        Http::fake([
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::sequence()
                ->push(['status' => 'error', 'message' => 'Invalid API key'], 401)
                ->push([
                    'status' => 'success',
                    'productInfo' => [
                        'itemId' => 1589295236,
                        'productName' => 'Sản phẩm mẫu kiểm tra kết nối',
                        'price' => 199000,
                        'rating' => 4.9,
                        'sales' => 500,
                    ],
                ], 200),
        ]);

        $service = app(ShopeeProductMetadataService::class);

        $fail = $service->testDataApiConnection('1589295236', $setting->fresh());
        $this->assertFalse($fail['ok']);
        $this->assertSame(401, $fail['http_status']);
        $this->assertStringContainsString('Invalid API key', $fail['message']);

        $pass = $service->testDataApiConnection('1589295236', $setting->fresh());
        $this->assertTrue($pass['ok']);
        $this->assertSame('Sản phẩm mẫu kiểm tra kết nối', $pass['data']['product_name']);
        $this->assertSame(199000, $pass['data']['product_price_vnd']);
    }
}

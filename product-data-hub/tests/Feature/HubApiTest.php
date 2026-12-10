<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\HubSetting;
use App\Models\Product;
use App\Services\ShopeeDns;
use App\Services\ShopeeOpenApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HubApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_keys_have_independent_limits_and_explicit_scopes(): void
    {
        $limited = $this->key(['read'], 2);
        $other = $this->key(['read']);
        $path = '/api/v1/product?item_id=1';

        $this->get($path)->assertUnauthorized()->assertJsonPath('status', 'error');
        $this->get($path, ['X-API-Key' => 'not-a-key'])->assertUnauthorized();
        $this->postJson('/api/v1/products/ingest', [], $limited)->assertForbidden();
        $this->get($path, $limited)->assertNotFound();
        $this->get($path, $limited)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->get($path, $other)->assertNotFound();

        $this->travel(61)->seconds();
        $this->get($path, $limited)->assertNotFound();
        $key = ApiKey::where('key_hash', hash('sha256', $limited['X-API-Key']))->firstOrFail();
        $this->assertSame(2, (int) $key->total_requests);
        $this->assertNotNull($key->last_used_at);
        $this->assertDatabaseHas('hub_usage_daily', ['api_key_id' => $key->id, 'requests' => 2, 'lookups' => 2, 'cache_hits' => 0]);

        $key->update(['is_active' => false]);
        $this->get($path, $limited)->assertUnauthorized();
    }

    public function test_fresh_database_record_warms_cache_in_required_response_format(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(16, 30));
        $product = Product::factory()->create([
            'item_id' => 45364504028,
            'shop_id' => 1806348695,
            'product_name' => 'Bình giữ nhiệt',
            'image_url' => 'https://cf.shopee.vn/file/sample',
            'price_vnd' => 122200,
            'rating' => 4.8,
            'sales' => 990,
            'shop_name' => 'Gian hàng',
            'commission_rate' => 12.5,
            'commission_vnd' => 15275,
        ]);
        $headers = $this->key(['read']);
        $path = '/api/v1/product?item_id='.$product->item_id;

        $this->getJson($path, $headers)->assertOk()->assertExactJson([
            'status' => 'success',
            'productInfo' => [
                'itemId' => 45364504028,
                'shopId' => 1806348695,
                'productName' => 'Bình giữ nhiệt',
                'imageUrl' => 'https://cf.shopee.vn/file/sample',
                'price' => 122200,
                'rating' => 4.8,
                'sales' => 990,
                'shopName' => 'Gian hàng',
                'commissionRate' => 12.5,
                'commission' => 15275,
                'dataSource' => 'db',
                'stale' => false,
                'updatedAt' => '2026-12-10T16:30:00+07:00',
            ],
        ]);
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('productInfo.dataSource', 'cache');
        $this->getJson($path.'&shop_id=19', $headers)->assertNotFound();
        $this->getJson($path.'&country=sg', $headers)->assertNotFound();
        $this->assertDatabaseHas('hub_usage_daily', ['requests' => 4, 'lookups' => 4, 'cache_hits' => 1]);
        Http::assertNothingSent();
    }

    public function test_a_late_database_read_only_caches_the_remaining_ttl(): void
    {
        Http::preventStrayRequests();
        $product = Product::factory()->create(['last_synced_at' => now()->subHours(11)->subMinutes(59)]);
        $headers = $this->key(['read']);
        $path = '/api/v1/product?item_id='.$product->item_id;

        $this->getJson($path, $headers)->assertJsonPath('productInfo.dataSource', 'db')
            ->assertJsonPath('productInfo.stale', false);
        $this->getJson($path, $headers)->assertJsonPath('productInfo.dataSource', 'cache');
        $this->travel(61)->seconds();
        $this->getJson($path, $headers)->assertJsonPath('productInfo.dataSource', 'db')
            ->assertJsonPath('productInfo.stale', true);
        Http::assertNothingSent();
    }

    public function test_open_api_is_signed_and_replaces_expired_data_then_serves_cache(): void
    {
        $this->freezeTime();
        $product = Product::factory()->create(['last_synced_at' => now()->subDay(), 'shop_name' => 'Giữ lại']);
        HubSetting::current()->update(['open_api_app_id' => 'hub-test', 'open_api_secret' => 'test-signing-secret']);
        Http::preventStrayRequests();
        Http::fake([
            ShopeeOpenApi::ENDPOINT => Http::response(['data' => ['productOfferV2' => ['nodes' => [[
                'itemId' => (string) $product->item_id,
                'shopId' => $product->shop_id,
                'productName' => 'Sản phẩm mới',
                'imageUrl' => 'https://cf.shopee.vn/file/sample',
                'priceMin' => '122200.00',
                'ratingStar' => '4.80',
                'sales' => 0,
                'commissionRate' => '0.125',
            ]]]]]),
        ]);
        $headers = $this->key(['read']);
        $path = '/api/v1/product?item_id='.$product->item_id;

        $this->getJson($path, $headers)->assertOk()
            ->assertJsonPath('productInfo.dataSource', 'open_api')
            ->assertJsonPath('productInfo.stale', false)
            ->assertJsonPath('productInfo.productName', 'Sản phẩm mới')
            ->assertJsonPath('productInfo.shopName', 'Giữ lại')
            ->assertJsonPath('productInfo.sales', 0)
            ->assertJsonPath('productInfo.commissionRate', 12.5)
            ->assertJsonPath('productInfo.commission', 15275);
        $this->getJson($path, $headers)->assertJsonPath('productInfo.dataSource', 'cache');
        Http::assertSentCount(1);
        Http::assertSent(function (OutboundRequest $request) use ($product): bool {
            $timestamp = now()->timestamp;
            $signature = hash('sha256', 'hub-test'.$timestamp.$request->body().'test-signing-secret');

            return $request->url() === ShopeeOpenApi::ENDPOINT
                && $request->method() === 'POST'
                && str_contains($request->body(), 'productOfferV2(itemId: '.$product->item_id)
                && $request->hasHeader('Authorization', "SHA256 Credential=hub-test, Timestamp={$timestamp}, Signature={$signature}");
        });
        $this->assertDatabaseHas('products', ['id' => $product->id, 'source' => 'open_api', 'price_vnd' => 122200]);
        $this->assertDatabaseHas('sync_logs', ['source' => 'open_api', 'status' => 'success', 'records_updated' => 1]);
    }

    public function test_upstream_http_and_graphql_failures_return_stale_without_refreshing_the_record(): void
    {
        $product = Product::factory()->create(['last_synced_at' => now()->subDay(), 'product_name' => 'Bản lưu']);
        HubSetting::current()->update(['open_api_app_id' => 'hub-test', 'open_api_secret' => 'test-secret']);
        Http::fake([ShopeeOpenApi::ENDPOINT => Http::sequence()
            ->push([], 503)
            ->push(['errors' => [['message' => 'upstream-private-detail']]])]);
        $headers = $this->key(['read']);
        $path = '/api/v1/product?item_id='.$product->item_id;

        foreach ([1, 2] as $attempt) {
            $this->getJson($path, $headers)->assertOk()
                ->assertJsonPath('productInfo.stale', true)
                ->assertJsonPath('productInfo.dataSource', 'db')
                ->assertJsonPath('productInfo.productName', 'Bản lưu');
        }

        $this->assertDatabaseCount('sync_logs', 2);
        $this->assertDatabaseHas('sync_logs', ['source' => 'open_api', 'status' => 'failed', 'records_updated' => 0]);
        $this->assertDatabaseMissing('sync_logs', ['error' => 'upstream-private-detail']);
        $this->assertSame($product->last_synced_at->timestamp, $product->fresh()->last_synced_at->timestamp);
        $this->assertNull(Cache::get('product:vn:'.$product->item_id));
    }

    public function test_short_link_resolves_relative_and_absolute_hops_then_stores_slug(): void
    {
        $this->publicShopeeDns();
        Http::preventStrayRequests();
        Http::fake([
            'https://s.shopee.vn/start' => Http::response('', 302, ['Location' => '/next']),
            'https://s.shopee.vn/next' => Http::response('', 307, ['Location' => 'https://vn.shp.ee/final']),
            'https://vn.shp.ee/final' => Http::response('', 301, ['Location' => 'https://shopee.vn/B%C3%ACnh-gi%E1%BB%AF-nhi%E1%BB%87t-i.1806348695.45364504028?tracking=1']),
        ]);
        $path = '/api/v1/product?'.http_build_query(['url' => 'https://s.shopee.vn/start']);

        $this->getJson($path, $this->key(['read']))->assertOk()
            ->assertJsonPath('productInfo.shopId', 1806348695)
            ->assertJsonPath('productInfo.itemId', 45364504028)
            ->assertJsonPath('productInfo.productName', 'Bình giữ nhiệt')
            ->assertJsonPath('productInfo.dataSource', 'slug')
            ->assertJsonPath('productInfo.stale', true);
        Http::assertSentCount(3);
        $this->assertDatabaseHas('products', ['item_id' => 45364504028, 'source' => 'slug']);
    }

    #[DataProvider('invalidLinkProvider')]
    public function test_rejects_an_invalid_shopee_url_before_sending_any_request(string $url): void
    {
        Http::preventStrayRequests();
        $path = '/api/v1/product?'.http_build_query(['url' => $url]);

        $this->get($path, $this->key(['read']))->assertUnprocessable()->assertJsonValidationErrors('url');
        Http::assertNothingSent();
    }

    public static function invalidLinkProvider(): array
    {
        return [
            'non-shopee host' => ['https://example.test/product/1/2'],
            'http' => ['http://shopee.vn/product/1/2'],
            'port' => ['https://shopee.vn:8443/product/1/2'],
            'credentials' => ['https://example@shopee.vn/product/1/2'],
            'similar domain' => ['https://shopee.vn.example.test/product/1/2'],
            'identifier overflow' => ['https://shopee.vn/product/1/9223372036854775808'],
        ];
    }

    public function test_rejects_a_redirect_outside_allowlist_and_never_calls_its_host(): void
    {
        $this->publicShopeeDns();
        Http::preventStrayRequests();
        Http::fake(['https://s.shopee.vn/x' => Http::response('', 302, ['Location' => 'https://example.test/item'])]);
        $path = '/api/v1/product?'.http_build_query(['url' => 'https://s.shopee.vn/x']);

        $this->getJson($path, $this->key(['read']))->assertUnprocessable()->assertJsonValidationErrors('url');
        Http::assertSentCount(1);
    }

    public function test_rejects_nonpublic_dns_results_before_connecting(): void
    {
        $this->mock(ShopeeDns::class)->shouldReceive('addresses')->once()->with('vn.shp.ee')->andReturn(['127.0.0.1']);
        Http::preventStrayRequests();
        $path = '/api/v1/product?'.http_build_query(['url' => 'https://vn.shp.ee/x']);

        $this->getJson($path, $this->key(['read']))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_accepts_eight_redirects_but_never_sends_a_ninth_request(): void
    {
        $this->publicShopeeDns();
        Http::preventStrayRequests();
        Http::fake(function (OutboundRequest $request) {
            preg_match('~/([ab])/(\d+)$~', $request->url(), $match);
            $location = $match[1] === 'a' && $match[2] === '7'
                ? 'https://shopee.vn/opaanlp/2/3'
                : '/'.$match[1].'/'.((int) $match[2] + 1);

            return Http::response('', 302, ['Location' => $location]);
        });

        Product::factory()->create(['shop_id' => 2, 'item_id' => 3]);
        $headers = $this->key(['read']);
        $this->getJson('/api/v1/product?'.http_build_query(['url' => 'https://s.shopee.vn/a/0']), $headers)->assertOk();
        $this->getJson('/api/v1/product?'.http_build_query(['url' => 'https://s.shopee.vn/b/0']), $headers)->assertUnprocessable();
        Http::assertSentCount(16);
    }

    public function test_ingest_handles_batch_and_partial_update_then_refreshes_cache(): void
    {
        $headers = $this->key(['ingest', 'read']);
        $path = '/api/v1/products/ingest';
        $this->postJson($path, ['products' => [
            ['shop_id' => 901, 'item_id' => 501, 'product_name' => 'Bản gốc', 'image_url' => 'https://cf.shopee.vn/file/sample', 'price_vnd' => 110000, 'shop_name' => 'Shop'],
            ['shop_id' => 902, 'item_id' => 502, 'product_name' => 'Bản hai'],
        ]], $headers)->assertOk()->assertJsonPath('updated', 2);

        $this->postJson($path, [
            'item_id' => 501,
            'product_name' => '  ',
            'image_url' => null,
            'shop_name' => '',
            'price_vnd' => 0,
            'sales' => 0,
        ], $headers)->assertOk()->assertJsonPath('updated', 1);

        $this->getJson('/api/v1/product?item_id=501', $headers)->assertOk()
            ->assertJsonPath('productInfo.dataSource', 'cache')
            ->assertJsonPath('productInfo.productName', 'Bản gốc')
            ->assertJsonPath('productInfo.imageUrl', 'https://cf.shopee.vn/file/sample')
            ->assertJsonPath('productInfo.shopName', 'Shop')
            ->assertJsonPath('productInfo.price', 0)
            ->assertJsonPath('productInfo.sales', 0);
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseHas('sync_logs', ['source' => 'extension_sync', 'status' => 'success', 'records_updated' => 2]);
    }

    public function test_ingest_rejects_invalid_batch_before_writing_any_row(): void
    {
        $headers = $this->key(['ingest']);
        $path = '/api/v1/products/ingest';
        $this->postJson($path, [
            ['item_id' => 501, 'shop_id' => 901, 'product_name' => 'OK'],
            ['item_id' => 502, 'shop_id' => 902, 'product_name' => 'Invalid', 'price_vnd' => -1, 'rating' => 9],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['products.1.price_vnd', 'products.1.rating']);
        $this->postJson($path, ['item_id' => 503], $headers)->assertUnprocessable();
        $this->postJson($path, ['item_id' => true, 'shop_id' => 901, 'product_name' => 'Invalid'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('products.0.item_id');
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseHas('sync_logs', ['source' => 'extension_sync', 'status' => 'failed', 'records_updated' => 0]);
    }

    public function test_empty_ingest_does_not_mark_stale_data_fresh(): void
    {
        $product = Product::factory()->create(['last_synced_at' => now()->subDay()]);
        $headers = $this->key(['ingest', 'read']);

        $this->postJson('/api/v1/products/ingest', [
            'item_id' => $product->item_id, 'product_name' => '', 'price_vnd' => null,
        ], $headers)->assertUnprocessable();
        $this->getJson('/api/v1/product?item_id='.$product->item_id, $headers)
            ->assertOk()->assertJsonPath('productInfo.stale', true);
    }

    public function test_import_reads_affiliate_columns_and_preserves_existing_details(): void
    {
        $product = Product::factory()->create(['item_id' => 501, 'shop_name' => 'Gian hàng', 'price_vnd' => 45000]);
        $path = '/api/v1/products/import-csv';
        $file = fn () => UploadedFile::fake()->createWithContent(
            'conversion.csv',
            "\xEF\xBB\xBFMã sản phẩm;Tên sản phẩm;Tên Shop\r\n501;Tên mới;\r\n502;\"Tên; có chấm phẩy\";Shop Hai\r\nbad;Bỏ qua;X\r\n",
        );
        $this->post($path, ['file' => $file()], $this->key(['ingest']))->assertForbidden();
        $headers = $this->key(['admin', 'read']);
        $this->getJson('/api/v1/product?item_id=501', $headers)->assertOk()->assertJsonPath('productInfo.dataSource', 'db');
        $this->post($path, ['file' => $file()], $headers)->assertOk()->assertJsonPath('updated', 2)->assertJsonPath('skipped', 1);
        $this->getJson('/api/v1/product?item_id=501', $headers)->assertOk()
            ->assertJsonPath('productInfo.dataSource', 'cache')
            ->assertJsonPath('productInfo.productName', 'Tên mới')
            ->assertJsonPath('productInfo.price', 45000)
            ->assertJsonPath('productInfo.shopId', $product->shop_id)
            ->assertJsonPath('productInfo.shopName', 'Gian hàng');
        $this->assertDatabaseHas('products', ['item_id' => 502, 'shop_id' => null, 'product_name' => 'Tên; có chấm phẩy', 'source' => 'csv_import']);
        $this->assertDatabaseHas('sync_logs', ['source' => 'csv_import', 'status' => 'partial', 'records_updated' => 2]);
    }

    public function test_import_rejects_a_csv_without_required_headers_and_other_file_types(): void
    {
        $headers = $this->key(['admin']);
        $path = '/api/v1/products/import-csv';
        $this->post($path, ['file' => UploadedFile::fake()->createWithContent('invalid.csv', "shop_id,title\n10,Missing item\n")], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post($path, ['file' => UploadedFile::fake()->create('table.pdf', 1, 'application/pdf')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('sync_logs', 2);
        $this->assertDatabaseHas('sync_logs', ['source' => 'csv_import', 'status' => 'failed', 'records_updated' => 0]);
    }

    public function test_import_accepts_a_utf16_tab_delimited_feed(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'affiliate.tsv',
            "\xFF\xFE".mb_convert_encoding("Item ID\tItem Name\tShop ID\r\n501\tĐèn đọc sách\t902\r\n", 'UTF-16LE', 'UTF-8'),
        );

        $this->post('/api/v1/products/import-csv', ['file' => $file], $this->key(['admin']))
            ->assertOk()->assertJsonPath('updated', 1);
        $this->assertDatabaseHas('products', ['item_id' => 501, 'shop_id' => 902, 'product_name' => 'Đèn đọc sách']);
    }

    private function key(array $scopes, int $rate = 60): array
    {
        return ['X-API-Key' => ApiKey::issue(['name' => 'Client', 'scopes' => $scopes, 'rate_limit_per_minute' => $rate])];
    }

    private function publicShopeeDns(): void
    {
        $this->mock(ShopeeDns::class)->shouldReceive('addresses')->andReturn(['8.8.8.8']);
    }
}

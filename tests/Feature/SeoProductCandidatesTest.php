<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use App\Services\SeoProductCandidates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoProductCandidatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'SEO_TEST_KEY']);
        Http::preventStrayRequests();
    }

    public function test_lookup_collects_only_product_identity_and_deduplicates_without_history_requests(): void
    {
        Http::fake([
            'https://data.addlivetag.com/product-data/*' => Http::response([
                'productInfo' => ['productName' => 'Tên từ nhà cung cấp', 'shopId' => 123456, 'price' => 200000],
            ]),
        ]);
        $headers = ['User-Agent' => 'Mozilla/5.0', 'Sec-Fetch-Site' => 'same-origin'];
        $input = ['input' => 'https://shopee.vn/product/123456/987654321'];
        $this->withHeaders($headers)->post('/check-gia-shopee', $input)->assertOk();
        $this->withHeaders($headers)->post('/check-hoan-tien-shopee', $input)->assertOk();
        $this->assertDatabaseCount('product_seo_candidates', 1);
        $this->assertDatabaseHas('product_seo_candidates', ['shop_id' => '123456', 'item_id' => '987654321', 'attempts' => 0]);
        $this->assertDatabaseCount('product_seo_snapshots', 0);
        $this->assertDatabaseCount('converted_links', 0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/price-tracking/history.php'));
        $this->withHeaders(['User-Agent' => 'Googlebot'])->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/123456/987654322'])->assertOk();
        $this->assertDatabaseCount('product_seo_candidates', 1);
        $this->withHeaders($headers + ['Purpose' => 'prefetch'])->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/123456/987654323'])->assertOk();
        $this->assertDatabaseCount('product_seo_candidates', 1);
    }

    public function test_scheduler_promotes_verified_product_with_history_and_never_trusts_mismatched_shop(): void
    {
        Http::fake([
            'https://data.addlivetag.com/product-data/*' => Http::response([
                'productInfo' => ['productName' => 'Tên sản phẩm xác minh', 'shopId' => 123456, 'price' => 200000],
            ]),
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'items' => [[
                    'status' => 'success',
                    'price' => ['chart' => ['labels' => [now()->subDays(2)->toDateString(), now()->subDay()->toDateString()], 'price' => [200000, 180000]]],
                ]],
            ]),
        ]);
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0', 'Sec-Fetch-Site' => 'same-origin'])->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/123456/987654321'])->assertOk();
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseCount('product_seo_candidates', 0);
        $product = ProductSeoSnapshot::query()->firstOrFail();
        $this->assertSame('987654321', $product->item_id);
        $this->assertSame('123456', $product->shop_id);
        $this->assertTrue($product->isEligibleForSeo());

        $this->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/999999/987654322'])->assertOk();
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseCount('product_seo_snapshots', 1);
        $this->assertDatabaseHas('product_seo_candidates', ['item_id' => '987654322', 'attempts' => 1]);
        $this->assertTrue(now()->lt(DB::table('product_seo_candidates')->value('next_attempt_at')));
        Http::assertSentCount(3);
    }

    public function test_conversion_collects_candidate_without_changing_affiliate_attribution(): void
    {
        AffiliateAccount::create(['name' => 'Active', 'affiliate_id' => '17300001111', 'is_active' => true]);
        Http::fake([
            'https://data.addlivetag.com/product-data/*' => Http::response([
                'productInfo' => ['productName' => 'Verified product', 'shopId' => 123456, 'price' => 200000],
            ]),
        ]);
        $response = $this->withHeaders(['User-Agent' => 'Mozilla/5.0', 'Sec-Fetch-Site' => 'same-origin'])
            ->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/123456/987654321']);
        $response->assertOk()->assertJsonPath('affiliate_id', '17300001111');
        $this->assertDatabaseHas('product_seo_candidates', ['shop_id' => '123456', 'item_id' => '987654321']);
        $this->assertDatabaseCount('converted_links', 1);
        $this->assertDatabaseCount('product_seo_snapshots', 0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/price-tracking/history.php'));
    }

    public function test_admission_cap_and_retention_are_independent_of_publication(): void
    {
        Http::fake([
            'https://data.addlivetag.com/product-data/*' => Http::response([
                'productInfo' => ['productName' => 'Verified product', 'shopId' => 123456, 'price' => 200000],
            ]),
        ]);
        Cache::put('seo.candidate-admitted.'.now()->toDateString(), 500, now()->addDay());
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/123456/987654321'])->assertOk();
        $this->assertDatabaseCount('product_seo_candidates', 0);

        DB::table('product_seo_candidates')->insert([
            'shop_id' => '123456', 'item_id' => '987654321', 'last_seen_at' => now()->subDays(31),
            'next_attempt_at' => now(), 'attempts' => 0, 'created_at' => now()->subDays(31), 'updated_at' => now()->subDays(31),
        ]);
        app(SeoProductCandidates::class)->prune();
        $this->assertDatabaseCount('product_seo_candidates', 0);
    }

    public function test_lookup_handoff_prefills_only_clean_shopee_url_and_links_matching_verified_history(): void
    {
        $product = ProductSeoSnapshot::factory()->create(['item_id' => '987654321', 'shop_id' => '123456']);
        $url = 'https://shopee.vn/product/123456/987654321';
        $this->get(route('seo.check-cashback', ['product' => $url]))->assertOk()->assertSee('value="'.$url.'"', false);
        $this->get(route('seo.check-cashback', ['product' => 'https://example.org/']))->assertOk()->assertDontSee('value="https://example.org/"', false);
        Http::assertNothingSent();

        Http::fake([
            'https://data.addlivetag.com/product-data/*' => Http::response([
                'productInfo' => ['productName' => 'Verified product', 'shopId' => 123456, 'price' => 200000],
            ]),
        ]);
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])->post('/check-gia-shopee', ['input' => $url])
            ->assertOk()->assertSee(route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id]));
        $this->post('/check-gia-shopee', ['input' => 'https://shopee.vn/product/999999/987654321'])
            ->assertOk()->assertDontSee('Xem lịch sử giá sản phẩm');
        $this->assertDatabaseCount('converted_links', 0);
    }
}

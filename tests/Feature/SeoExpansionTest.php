<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Models\User;
use App\Models\VoucherFeed;
use App\Services\SeoManager;
use Database\Seeders\ArticleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoExpansionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::current(fresh: true);
        $this->app->instance('env', 'production');
    }

    public function test_override_controls_metadata_and_excludes_noindex_pages(): void
    {
        SeoMetadata::factory()->create(['title' => 'Tiêu đề quản trị', 'noindex' => true]);
        $this->get('https://hoantienshopee.online/')->assertOk()->assertSee('Tiêu đề quản trị')->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->get('https://hoantienshopee.online/sitemap-pages.xml')->assertOk()->assertDontSee('<loc>https://hoantienshopee.online/</loc>', false);
    }

    public function test_dynamic_sitemap_groups_respect_noindex_overrides(): void
    {
        $category = ArticleCategory::factory()->create();
        $article = Article::factory()->published()->create(['article_category_id' => $category->id]);
        ProductSeoSnapshot::factory()->create();
        $this->get('https://hoantienshopee.online/sitemap.xml')->assertOk()
            ->assertSee('sitemap-articles.xml')->assertSee('sitemap-categories.xml')->assertSee('sitemap-products.xml');
        foreach (['articles.show', 'articles.category', 'seo.price.show'] as $route) {
            SeoMetadata::factory()->create(['route_name' => $route, 'noindex' => true]);
        }
        $this->get('https://hoantienshopee.online/sitemap.xml')->assertOk()
            ->assertDontSee('sitemap-articles.xml')->assertDontSee('sitemap-categories.xml')->assertDontSee('sitemap-products.xml');
        $this->get('https://hoantienshopee.online/huong-dan/'.$article->slug)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->get('https://hoantienshopee.online/huong-dan/danh-muc/'.$category->slug)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        foreach (['articles', 'categories', 'products'] as $group) {
            $this->get('https://hoantienshopee.online/sitemap-'.$group.'.xml')->assertNotFound();
        }
    }

    public function test_redirects_are_limited_to_known_public_routes(): void
    {
        SeoRedirect::factory()->create(['source_path' => '/old-guide', 'target_route' => 'articles.index']);
        SeoRedirect::factory()->create(['source_path' => '/old-unsafe', 'target_route' => 'https://example.org']);
        $this->get('/old-guide')->assertStatus(301)->assertRedirect(route('articles.index'));
        $this->get('/old-unsafe')->assertNotFound();
    }

    public function test_verified_price_history_is_public_and_stale_products_are_excluded(): void
    {
        $p = ProductSeoSnapshot::factory()->create(['item_id' => '123456789', 'slug' => 'test-product']);
        ProductSeoSnapshot::factory()->create(['item_id' => '999999999', 'observed_at' => now()->subDays(8)]);
        $this->get('https://hoantienshopee.online/lich-su-gia-san-pham/test-product-123456789')->assertOk()->assertSee('180.000')->assertSee('200.000')->assertSee('rel="canonical" href="https://hoantienshopee.online/lich-su-gia-san-pham/test-product-123456789"', false);
        $this->get('https://hoantienshopee.online/lich-su-gia-san-pham/wrong-123456789')->assertStatus(301);
        $this->get('https://hoantienshopee.online/lich-su-gia-san-pham/test-product-999999999')->assertNotFound();
        $this->get('https://hoantienshopee.online/sitemap-products.xml')->assertOk()->assertSee($p->publicSlug())->assertDontSee('999999999');
    }

    public function test_invalid_price_history_is_not_linked_or_indexed(): void
    {
        $product = ProductSeoSnapshot::factory()->create(['price_points' => [now()->toDateString() => 100000]]);
        $url = 'https://hoantienshopee.online/lich-su-gia-san-pham/'.$product->publicSlug();
        $this->get($url)->assertNotFound();
        $this->get('https://hoantienshopee.online/lich-su-gia-san-pham')->assertOk()->assertDontSee($url);
        $this->get('https://hoantienshopee.online/sitemap.xml')->assertOk()->assertDontSee('sitemap-products.xml');
        $this->assertFalse($product->isEligibleForSeo());
    }

    public function test_price_catalog_pagination_is_crawlable_and_self_canonical(): void
    {
        ProductSeoSnapshot::factory()->count(51)->create();
        $url = 'https://hoantienshopee.online/lich-su-gia-san-pham';
        $this->get($url)->assertOk()->assertSee('?page=2');
        $this->get($url.'?page=2')->assertOk()->assertHeaderMissing('X-Robots-Tag')
            ->assertSee('rel="canonical" href="'.$url.'?page=2"', false);
        $this->get($url.'?page=3')->assertNotFound();
        $this->get($url.'?page[]=1')->assertNotFound();
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_product_discovery_rotates_offer_pages_within_request_budget(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'SEO_TEST_KEY']);
        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/offers/product-offer.php*' => fn ($request) => Http::response([
                'status' => 'success',
                'hasNextPage' => (int) $request['page'] === 1,
                'products' => [['itemId' => (int) $request['page'] + 100000, 'shopId' => 123456, 'name' => 'Sản phẩm xác minh', 'price' => 180000]],
            ]),
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'items' => [[
                    'status' => 'success',
                    'price' => ['chart' => ['labels' => [now()->subDays(2)->toDateString(), now()->subDay()->toDateString()], 'price' => [200000, 180000]]],
                ]],
            ]),
        ]);
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseHas('product_seo_snapshots', ['item_id' => '100001']);
        $this->assertDatabaseHas('product_seo_snapshots', ['item_id' => '100002']);
        Http::assertSentCount(4);
    }

    public function test_keyword_catalog_maps_unique_terms_to_real_public_routes(): void
    {
        $clusters = config('seo-keywords');
        $terms = collect($clusters)->flatMap(fn (array $cluster): array => $cluster['terms']);
        $this->assertGreaterThanOrEqual(100, $terms->count());
        $this->assertLessThanOrEqual(2000, $terms->count());
        foreach (collect($clusters)->flatMap(fn (array $cluster): array => $cluster['terms']) as $term) {
            $this->assertStringNotContainsStringIgnoringCase('shopee', $term);
        }
        $this->assertCount($terms->count(), $terms->map(fn (string $term): string => mb_strtolower($term))->unique());
        foreach ($clusters as $cluster) {
            $this->assertArrayHasKey($cluster['route'], config('seo.pages'));
        }
    }

    public function test_admin_can_access_seo_center_and_non_admin_cannot(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]), 'admin')->get('/admin/seo-center')->assertForbidden();
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]))->get('/admin/seo-center')->assertOk()->assertSee('URL sitemap');
    }

    public function test_article_changes_create_revision_and_require_review_again(): void
    {
        $category = ArticleCategory::factory()->create(['slug' => 'test-topic', 'name' => 'Chủ đề thực tế']);
        $article = Article::factory()->published()->create(['slug' => 'reviewed-guide', 'article_category_id' => $category->id, 'title' => 'Bài gốc đã duyệt']);
        $this->get('https://hoantienshopee.online/huong-dan/danh-muc/test-topic')->assertOk()->assertSee('Bài gốc đã duyệt');
        $this->get('https://hoantienshopee.online/sitemap-categories.xml')->assertOk()->assertSee('/huong-dan/danh-muc/test-topic');
        $this->get('https://hoantienshopee.online/rss.xml')->assertOk()->assertSee('Bài gốc đã duyệt');
        $article->update(['title' => 'Bản sửa mới']);
        $this->assertFalse($article->fresh()->reviewed);
        $this->assertSame('Bài gốc đã duyệt', $article->revisions()->firstOrFail()->snapshot['title']);
        $this->get('https://hoantienshopee.online/huong-dan/reviewed-guide')->assertNotFound();
        $this->get('https://hoantienshopee.online/huong-dan/danh-muc/test-topic')->assertNotFound();
        $article->update(['reviewed' => true]);
        $this->get('https://hoantienshopee.online/huong-dan/reviewed-guide')->assertOk()->assertSee('Bản sửa mới');
    }

    public function test_voucher_landing_is_indexable_only_with_fresh_active_data(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => false]);
        $url = 'https://hoantienshopee.online/ma-giam-gia/freeship';
        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        VoucherFeed::query()->create([
            'source' => 'accesstrade',
            'synced_at' => now(),
            'items' => [[
                'id' => 'ship-1', 'source' => 'accesstrade', 'title' => 'Freeship Shopee', 'description' => 'Giảm phí vận chuyển',
                'code' => 'TESTSHIP', 'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHour()->timestamp,
            ]],
        ]);
        $this->get($url)->assertOk()->assertSee('TESTSHIP')->assertHeaderMissing('X-Robots-Tag')->assertSee('rel="canonical" href="'.$url.'"', false);
        $this->get('https://hoantienshopee.online/sitemap-vouchers.xml')->assertOk()->assertSee($url);
        $this->get('https://hoantienshopee.online/ma-giam-gia')->assertOk()->assertSee('href="'.$url.'"', false);
        $this->travel(31)->minutes();
        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->get('https://hoantienshopee.online/sitemap-vouchers.xml')->assertNotFound();
    }

    public function test_sync_only_persists_verified_public_price_fields(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'SEO_TEST_KEY']);
        Http::preventStrayRequests();
        Http::fake([
            'https://data.addlivetag.com/offers/product-offer.php*' => Http::response(['status' => 'success', 'products' => [
                ['itemId' => 123456789, 'shopId' => 123456, 'name' => 'Sản phẩm có dữ liệu', 'price' => 180000, 'commissionRate' => 0.15],
                ['itemId' => 999999999, 'shopId' => 123456, 'name' => 'Sản phẩm thiếu lịch sử', 'price' => 180000],
            ]]),
            'https://data.addlivetag.com/price-tracking/history.php*' => fn ($request) => Http::response([
                'items' => [[
                    'status' => 'success',
                    'price' => ['chart' => ['labels' => [now()->subDays(2)->toDateString(), now()->subDay()->toDateString()], 'price' => ($request['item_ids'] ?? null) === '999999999' ? [180000] : [200000, 180000]]],
                    'commission' => ['confidential' => 'not-public'],
                ]],
            ]),
        ]);
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseCount('product_seo_snapshots', 1);
        $this->artisan('seo:refresh-products', ['--limit' => 1])->assertSuccessful();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/price-tracking/history.php') && ($request['item_ids'] ?? null) === '999999999');
        $this->assertDatabaseCount('product_seo_snapshots', 1);
        $product = ProductSeoSnapshot::query()->firstOrFail();
        $this->assertSame('123456789', $product->item_id);
        $this->assertSame([200000, 180000], array_values($product->price_points));
        $this->get('https://hoantienshopee.online/lich-su-gia-san-pham/'.$product->publicSlug())->assertOk()->assertDontSee('not-public');
    }

    public function test_analytics_is_opt_in_and_excludes_private_and_filtered_pages(): void
    {
        $origin = 'https://hoantienshopee.online';
        $this->get($origin.'/')->assertOk()->assertDontSee('name="analytics-id"', false);
        config(['seo.ga4_enabled' => true, 'seo.ga4_measurement_id' => 'G-SEO12345']);
        $this->get($origin.'/')->assertOk()
            ->assertSee('name="analytics-id" content="G-SEO12345"', false)
            ->assertSee('name="analytics-page" content="'.$origin.'/"', false)
            ->assertSee('data-analytics-consent hidden', false)
            ->assertDontSee('googletagmanager.com/gtag/js', false);
        $this->get($origin.'/login')->assertOk()->assertDontSee('name="analytics-page"', false);
        $this->get($origin.'/ma-giam-gia?q=private')->assertOk()->assertDontSee('name="analytics-page"', false);
        $this->get('https://preview.example.com/')->assertOk()->assertDontSee('name="analytics-id"', false);
        $this->actingAs(User::factory()->create())->get($origin.'/')->assertOk()->assertDontSee('name="analytics-page"', false);
        config(['seo.ga4_measurement_id' => 'not-a-measurement-id']);
        $this->get($origin.'/')->assertOk()->assertDontSee('name="analytics-id"', false);
    }

    public function test_public_html_is_not_shared_cached_and_sitemaps_are_crawlable(): void
    {
        $origin = 'https://hoantienshopee.online';
        $response = $this->get($origin.'/')->assertOk();
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get($origin.'/sitemap.xml')->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $this->get($origin.'/sitemap-pages.xml')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_indexnow_submits_public_changes_only_and_retries_failed_submissions(): void
    {
        $origin = 'https://hoantienshopee.online';
        $this->get($origin.'/indexnow-key.txt')->assertNotFound();
        config(['seo.indexnow_key' => 'seo-test-key-123']);
        $this->get($origin.'/indexnow-key.txt')->assertOk()->assertSee('seo-test-key-123');
        $this->get('https://preview.example.com/indexnow-key.txt')->assertNotFound();
        $article = Article::factory()->published()->create(['slug' => 'published-indexnow']);
        Article::factory()->create(['slug' => 'private-indexnow']);
        Http::preventStrayRequests();
        Http::fake(['https://api.indexnow.org/indexnow' => Http::sequence()->push('', 429)->push('', 200)->push('', 202)]);
        $this->artisan('seo:indexnow')->assertFailed();
        $this->artisan('seo:indexnow')->assertSuccessful();
        $this->artisan('seo:indexnow')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => in_array($origin.'/huong-dan/published-indexnow', $request['urlList'], true) && ! in_array($origin.'/huong-dan/private-indexnow', $request['urlList'], true) && $request['keyLocation'] === $origin.'/indexnow-key.txt');
        $article->update(['status' => 'archived']);
        $this->artisan('seo:indexnow')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame([$origin.'/huong-dan/published-indexnow'], Http::recorded()->last()[0]['urlList']);
    }

    public function test_seeded_guide_publishing_requires_apply_and_preserves_edited_or_archived_content(): void
    {
        $this->artisan('db:seed', ['--class' => ArticleSeeder::class, '--force' => true])->assertSuccessful();
        $edited = Article::query()->where('slug', 'hoan-tien-mua-sam-la-gi')->firstOrFail();
        $edited->update(['body' => 'Nội dung riêng của quản trị']);
        $archived = Article::query()->where('slug', 'cach-mua-hang-duoc-hoan-tien')->firstOrFail();
        $archived->update(['status' => 'archived']);
        $this->artisan('seo:publish-seeded-guides')->assertSuccessful();
        $this->assertSame(0, Article::query()->publiclyVisible()->count());
        $this->artisan('seo:publish-seeded-guides', ['--apply' => true])->assertSuccessful();
        $this->assertSame(12, Article::query()->publiclyVisible()->count());
        $this->assertSame('draft', $edited->fresh()->status);
        $this->assertSame('Nội dung riêng của quản trị', $edited->fresh()->body);
        $this->assertSame('archived', $archived->fresh()->status);
        $this->get('https://hoantienshopee.online/sitemap-articles.xml')->assertOk()
            ->assertSee('vi-sao-don-hang-khong-duoc-hoan-tien')->assertDontSee('hoan-tien-mua-sam-la-gi');
        $published = Article::query()->where('slug', 'vi-sao-don-hang-khong-duoc-hoan-tien')->firstOrFail();
        $this->assertTrue($published->reviewed);
        $publishedAt = $published->published_at;
        $this->travel(1)->hour();
        $this->artisan('seo:publish-seeded-guides', ['--apply' => true])->assertSuccessful();
        $this->assertSame(12, Article::query()->publiclyVisible()->count());
        $this->assertTrue($publishedAt->eq($published->fresh()->published_at));
    }

    public function test_deploy_article_seeder_is_idempotent_and_never_overwrites_reviewed_content(): void
    {
        $this->artisan('db:seed', ['--class' => ArticleSeeder::class, '--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('articles', 24);
        $this->assertDatabaseCount('article_categories', 3);
        $this->assertDatabaseHas('articles', ['slug' => 'check-gia-bang-link-rut-gon', 'status' => 'draft', 'reviewed' => false]);
        $this->assertSame(0, Article::query()->publiclyVisible()->count());
        $article = Article::query()->where('slug', 'cach-tao-link-hoan-tien')->firstOrFail();
        $article->update(['title' => 'Tiêu đề do quản trị chỉnh sửa', 'status' => 'published', 'reviewed' => true, 'published_at' => now()->subMinute()]);
        $this->artisan('db:seed', ['--class' => ArticleSeeder::class, '--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('articles', 24);
        $this->assertSame('Tiêu đề do quản trị chỉnh sửa', $article->fresh()->title);
        $this->assertSame(1, Article::query()->publiclyVisible()->count());
    }

    public function test_paginated_listing_has_unique_page_title_description_and_prev_next_links(): void
    {
        ProductSeoSnapshot::factory()->count(51)->create();
        $url = 'https://hoantienshopee.online/lich-su-gia-san-pham';

        $page2 = $this->get($url.'?page=2')->assertOk();
        $page2->assertSee('– Trang 2</title>', false)
            ->assertSee('(Trang 2)"', false)
            ->assertSee('rel="prev" href="'.$url.'"', false)
            ->assertSee('rel="alternate" hreflang="vi-VN" href="'.$url.'?page=2"', false);

        $request = Request::create($url.'?page=2', 'GET');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('seo.price.index'));
        $request->attributes->set('seo.pagination', [
            'prev' => $url.'?page=1',
            'next' => $url.'?page=3&utm_source=test',
        ]);
        $meta = app(SeoManager::class)->metadata($request, 'Brand', 'Fallback', 'Desc');
        $this->assertSame($url, $meta['prev']);
        $this->assertSame($url.'?page=3', $meta['next']);
    }

    public function test_product_price_page_emits_product_aggregate_offer_and_breadcrumb_schema(): void
    {
        $product = ProductSeoSnapshot::factory()->create([
            'item_id' => '234567890',
            'slug' => 'tai-nghe-bluetooth',
            'name' => '✅ Tai nghe Bluetooth không dây',
            'price_points' => [
                now()->subDays(5)->toDateString() => 220000,
                now()->subDays(2)->toDateString() => 150000,
                now()->subDay()->toDateString() => 180000,
            ],
        ]);

        $response = $this->get('https://hoantienshopee.online/lich-su-gia-san-pham/'.$product->publicSlug())->assertOk();
        preg_match('~<script data-seo type="application/ld\+json">(.*?)</script>~s', $response->getContent(), $match);
        $schema = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $nodes = collect($schema['@graph'])->keyBy('@type');

        $this->assertSame('234567890', $nodes['Product']['sku']);
        $this->assertStringContainsString('✅ Tai nghe', $nodes['Product']['name']);
        $this->assertSame('AggregateOffer', $nodes['Product']['offers']['@type']);
        $this->assertSame('VND', $nodes['Product']['offers']['priceCurrency']);
        $this->assertSame(150000, $nodes['Product']['offers']['lowPrice']);
        $this->assertSame(220000, $nodes['Product']['offers']['highPrice']);
        $this->assertSame(3, $nodes['Product']['offers']['offerCount']);
        $this->assertArrayNotHasKey('availability', $nodes['Product']['offers']);
        $this->assertCount(3, $nodes['BreadcrumbList']['itemListElement']);
    }

    public function test_sitemaps_and_rss_set_public_cache_control_lastmod_and_atom_metadata(): void
    {
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.accesstrade_merchant' => 'shop-id', 'vouchers.addlivetag_enabled' => false]);
        $category = ArticleCategory::factory()->create(['slug' => 'meo-mua-sam', 'name' => 'Mẹo mua sắm']);
        Article::factory()->published()->create(['slug' => 'bai-huong-dan-rss', 'article_category_id' => $category->id]);
        ProductSeoSnapshot::factory()->create();
        VoucherFeed::query()->create([
            'source' => 'accesstrade',
            'synced_at' => now(),
            'items' => [[
                'id' => 'ship-rss-1', 'source' => 'accesstrade', 'title' => 'Freeship Shopee', 'description' => 'Giảm phí vận chuyển',
                'code' => 'SHIPNOW', 'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHour()->timestamp,
            ]],
        ]);

        $index = $this->get('https://hoantienshopee.online/sitemap.xml')->assertOk();
        $this->assertStringContainsString('public', (string) $index->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', (string) $index->headers->get('Cache-Control'));
        $index->assertSee('<lastmod>', false);

        foreach (['categories', 'vouchers', 'articles', 'products'] as $group) {
            $groupRes = $this->get('https://hoantienshopee.online/sitemap-'.$group.'.xml')->assertOk();
            $this->assertStringContainsString('public', (string) $groupRes->headers->get('Cache-Control'));
            $groupRes->assertSee('<lastmod>', false);
        }

        $rss = $this->get('https://hoantienshopee.online/rss.xml')->assertOk();
        $rss->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->assertStringContainsString('public', (string) $rss->headers->get('Cache-Control'));
        $rss->assertSee('xmlns:atom="http://www.w3.org/2005/Atom"', false)
            ->assertSee('rel="self"', false)
            ->assertSee('<lastBuildDate>', false)
            ->assertSee('<category>Mẹo mua sắm</category>', false);
    }
}

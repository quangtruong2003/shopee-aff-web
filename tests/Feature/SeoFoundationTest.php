<?php

namespace Tests\Feature;

use App\Http\Controllers\SeoController;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\VoucherFeed;
use App\Services\SeoManager;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    private function production(): void
    {
        $this->app->instance('env', 'production');
    }

    public function test_public_home_has_canonical_social_metadata_and_safe_schema(): void
    {
        $this->production();

        $response = $this->get('https://hoantienshopee.online/?utm_source=facebook');

        $response->assertOk()
            ->assertSee('rel="canonical" href="https://hoantienshopee.online/"', false)
            ->assertSee('name="robots" content="index, follow, max-image-preview:large"', false)
            ->assertSee('property="og:title"', false)
            ->assertSee('application/ld+json', false)
            ->assertHeaderMissing('X-Robots-Tag');
        preg_match('~<script data-seo type="application/ld\\+json">(.*?)</script>~s', $response->getContent(), $match);
        $this->assertSame('https://schema.org', json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['@context']);
    }

    public function test_shopping_tools_are_public_indexable_and_lookup_does_not_create_affiliate_links(): void
    {
        $this->production();
        foreach (['check-gia-shopee', 'check-hoan-tien-shopee'] as $path) {
            $url = 'https://hoantienshopee.online/'.$path;
            $this->get($url)->assertOk()->assertHeaderMissing('X-Robots-Tag')
                ->assertSee('rel="canonical" href="'.$url.'"', false);
            $this->withHeader('Sec-Fetch-Site', 'same-origin')->post($url, ['input' => 'https://shopee.vn/product/123456/987654321'])
                ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')
                ->assertSee('Chưa có dữ liệu giá');
            $this->assertDatabaseCount('converted_links', 0);
        }
    }

    public function test_shopping_lookup_displays_public_amounts_without_exposing_commission_or_creating_links(): void
    {
        $this->mock(ShopeeProductMetadataService::class, function ($mock): void {
            $mock->shouldReceive('extractNameFromSlugUrl')->andReturn(null);
            $mock->shouldReceive('resolveMetadata')->twice()->andReturn([
                'product_name' => 'Sản phẩm kiểm thử',
                'product_price_vnd' => 120000,
                'estimated_cashback_vnd' => 6000,
                'estimated_commission_rate' => 15,
                'data_warning' => null,
            ]);
        });

        $input = ['input' => 'https://shopee.vn/product/123456/987654321'];
        $this->post('/check-gia-shopee', $input)->assertOk()
            ->assertSee('120.000 đ')->assertDontSee('6.000 đ');
        $this->post('/check-hoan-tien-shopee', $input)->assertOk()
            ->assertSee('120.000 đ')->assertSee('6.000 đ')->assertDontSee('estimated_commission_rate');
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_security_headers_protect_auth_and_preserve_local_http(): void
    {
        $this->get('/login')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Strict-Transport-Security');
        $loginCsp = $this->get('/login')->headers->get('Content-Security-Policy') ?? '';
        $this->assertStringContainsString("default-src 'self'", $loginCsp);
        $this->assertStringContainsString("object-src 'none'", $loginCsp);
        $this->production();
        $this->get('https://hoantienshopee.online/')->assertOk()
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response = $this->get('https://hoantienshopee.online/login')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy') ?? '');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_local_and_unrecognized_hosts_are_noindex(): void
    {
        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->production();

        $this->get('https://preview.example.com/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
    }

    public function test_filtered_vouchers_are_noindex_and_tracking_does_not_change_canonical(): void
    {
        $this->production();
        config(['vouchers.accesstrade_token' => 'test-key', 'vouchers.addlivetag_enabled' => false]);
        VoucherFeed::query()->create([
            'source' => 'accesstrade',
            'synced_at' => now(),
            'items' => array_map(fn (int $i): array => [
                'id' => 'voucher-'.$i,
                'code' => 'CODE'.$i,
                'title' => 'Ưu đãi Shopee '.$i,
                'starts_at' => now()->subHour()->timestamp,
                'ends_at' => now()->addHour()->timestamp,
                'source' => 'accesstrade',
            ], range(1, 30)),
        ]);

        $this->get('https://hoantienshopee.online/ma-giam-gia-shopee?q=abc&utm_source=test')
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertSee('rel="canonical" href="https://hoantienshopee.online/ma-giam-gia-shopee"', false);

        $this->get('https://hoantienshopee.online/ma-giam-gia-shopee?page=2')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertSee('name="robots" content="noindex, follow"', false)
            ->assertSee('rel="canonical" href="https://hoantienshopee.online/ma-giam-gia-shopee"', false);
    }

    public function test_out_of_range_voucher_pagination_returns_404(): void
    {
        $this->production();

        $this->get('https://hoantienshopee.online/ma-giam-gia-shopee?page=99')->assertNotFound();
    }

    public function test_authenticated_and_guest_private_pages_are_noindex(): void
    {
        $this->production();

        $this->get('https://hoantienshopee.online/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->actingAs(User::factory()->create())
            ->get('https://hoantienshopee.online/wallet')
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertDontSee('rel="canonical"', false);
    }

    public function test_legacy_public_routes_redirect_to_canonical_paths_preserving_query(): void
    {
        $this->get('/deals?q=phone')->assertStatus(301)->assertRedirect(route('deals.index', ['q' => 'phone']));
        $this->get('/vouchers?category=shipping')->assertStatus(301)->assertRedirect(route('vouchers.index', ['category' => 'shipping']));
    }

    public function test_sitemap_contains_only_public_canonical_urls_on_production(): void
    {
        $this->get('/sitemap.xml')->assertNotFound();
        $this->production();

        $this->get('https://hoantienshopee.online/sitemap.xml')->assertOk()->assertSee('https://hoantienshopee.online/sitemap-pages.xml')->assertDontSee('sitemap-products.xml');
        $response = $this->get('https://hoantienshopee.online/sitemap-pages.xml');
        $response->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertSame(['https://hoantienshopee.online/lich-su-gia-shopee', 'https://hoantienshopee.online/lien-he', 'https://hoantienshopee.online/gioi-thieu', 'https://hoantienshopee.online/chinh-sach-hoan-tien', 'https://hoantienshopee.online/huong-dan', 'https://hoantienshopee.online/', 'https://hoantienshopee.online/check-gia-shopee', 'https://hoantienshopee.online/check-hoan-tien-shopee', 'https://hoantienshopee.online/san-deal-shopee', 'https://hoantienshopee.online/ma-giam-gia-shopee'], array_map(fn ($node): string => (string) $node->loc, iterator_to_array($xml->url, false)));
    }

    public function test_home_emits_rich_graph_schema_hreflang_and_large_og_card(): void
    {
        $this->production();
        AppSetting::current()->update(['telegram_bot_username' => 'HoanTienShopeeBot']);

        $response = $this->get('https://hoantienshopee.online/');
        $response->assertOk()
            ->assertSee('rel="alternate" hreflang="vi-VN" href="https://hoantienshopee.online/"', false)
            ->assertSee('rel="alternate" hreflang="x-default" href="https://hoantienshopee.online/"', false)
            ->assertSee('property="og:image" content="https://hoantienshopee.online/brand/og-default.png"', false)
            ->assertSee('property="og:image:width" content="1200"', false)
            ->assertSee('property="og:image:height" content="630"', false)
            ->assertSee('name="twitter:card" content="summary_large_image"', false);

        $schema = $this->extractSchema($response->getContent());
        $this->assertSame('https://schema.org', $schema['@context']);
        $nodes = collect($schema['@graph'])->keyBy('@type');

        $this->assertSame('ImageObject', $nodes['Organization']['logo']['@type']);
        $this->assertContains('https://t.me/HoanTienShopeeBot', $nodes['Organization']['sameAs']);
        $this->assertSame('SearchAction', $nodes['WebSite']['potentialAction']['@type']);
        $this->assertSame('https://hoantienshopee.online/san-deal-shopee?q={search_term_string}', $nodes['WebSite']['potentialAction']['target']['urlTemplate']);
        $this->assertSame('ShoppingApplication', $nodes['WebApplication']['applicationCategory']);
        $this->assertSame('VND', $nodes['WebApplication']['offers']['priceCurrency']);
        $this->assertCount(3, $nodes['HowTo']['step']);
        $this->assertCount(4, $nodes['FAQPage']['mainEntity']);

        $this->get('https://hoantienshopee.online/login')
            ->assertOk()
            ->assertDontSee('hreflang="vi-VN"', false);
    }

    public function test_public_hubs_and_tools_emit_breadcrumbs_collections_and_faqs(): void
    {
        $this->production();

        foreach (['/check-gia-shopee', '/check-hoan-tien-shopee'] as $path) {
            $types = collect($this->extractSchema($this->get('https://hoantienshopee.online'.$path)->assertOk()->getContent())['@graph'])
                ->pluck('@type')
                ->all();
            $this->assertSame(['WebApplication', 'BreadcrumbList', 'FAQPage'], $types);
        }

        $voucherTypes = collect($this->extractSchema($this->get('https://hoantienshopee.online/ma-giam-gia-shopee')->assertOk()->getContent())['@graph'])
            ->pluck('@type')
            ->all();
        $this->assertSame(['CollectionPage', 'BreadcrumbList', 'FAQPage'], $voucherTypes);

        $dealGraph = collect($this->extractSchema($this->get('https://hoantienshopee.online/san-deal-shopee')->assertOk()->getContent())['@graph'])
            ->keyBy('@type');
        $this->assertSame('ItemList', $dealGraph['CollectionPage']['mainEntity']['@type']);
        $this->assertCount(2, $dealGraph['BreadcrumbList']['itemListElement']);

        $policyGraph = collect($this->extractSchema($this->get('https://hoantienshopee.online/chinh-sach-hoan-tien')->assertOk()->getContent())['@graph'])
            ->keyBy('@type');
        $this->assertArrayHasKey('WebPage', $policyGraph->all());
        $this->assertCount(2, $policyGraph['BreadcrumbList']['itemListElement']);
    }

    public function test_robots_txt_and_brand_favicon_and_og_assets_are_valid(): void
    {
        $robotsResponse = $this->get('/robots.txt');
        $robots = $robotsResponse->status() === 200
            ? (string) $robotsResponse->getContent()
            : (string) app(SeoController::class)->robots(app(SeoManager::class))->getContent();
        $this->assertNotSame('', $robots);
        foreach (['/admin', '/api/', '/auth/', '/deals/go', '/go/', '/product-history/', '/recent-links', '/analytics/', '/orders', '/wallet', '/profile', '/quyen-rieng-tu/', '/phap-ly/', '/san-deal-shopee?*', '/ma-giam-gia-shopee?*', '/ma-giam-gia-shopee/*?*'] as $disallowed) {
            $this->assertStringContainsString('Disallow: '.$disallowed, $robots);
        }
        $this->assertStringNotContainsString("Disallow: /san-deal-shopee\n", $robots);
        $this->assertStringNotContainsString("Disallow: /ma-giam-gia-shopee\n", $robots);
        $this->assertStringNotContainsString('Disallow: /login', $robots);
        $this->assertStringContainsString('Sitemap: https://hoantienshopee.online/sitemap.xml', $robots);

        $ico = file_get_contents(public_path('favicon.ico'));
        $this->assertIsString($ico);
        $this->assertGreaterThan(100, strlen($ico));
        $this->assertSame("\x00\x00\x01\x00", substr($ico, 0, 4));

        $fav48 = getimagesize(public_path('brand/favicon-48.png'));
        $this->assertSame([48, 48], [$fav48[0], $fav48[1]]);

        $fav192 = getimagesize(public_path('brand/favicon-192.png'));
        $this->assertSame([192, 192], [$fav192[0], $fav192[1]]);

        $ogPath = public_path('brand/og-default.png');
        $og = getimagesize($ogPath);
        $this->assertSame([1200, 630], [$og[0], $og[1]]);
        $this->assertLessThanOrEqual(153600, filesize($ogPath));
    }

    public function test_deals_page_anchors_are_crawlable_and_product_thumbnails_are_lcp_optimized(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'fixture-deals-key',
        ]);

        Http::fake([
            'https://data.addlivetag.com/offers/product-offer.php*' => Http::response([
                'status' => 'success',
                'dataSource' => 'db',
                'page' => 1,
                'limit' => 25,
                'hasNextPage' => false,
                'count' => 3,
                'products' => [
                    ['itemId' => 1001, 'shopId' => 2001, 'name' => 'Deal Một', 'shopName' => 'Shop A', 'image' => 'https://cf.shopee.vn/file/vn-img-one', 'link' => 'https://shopee.vn/product/2001/1001', 'commissionRate' => 0.1, 'price' => 150000, 'sales' => 50, 'rating' => 4.9],
                    ['itemId' => 1002, 'shopId' => 2001, 'name' => 'Deal Hai', 'shopName' => 'Shop A', 'image' => 'https://cf.shopee.vn/file/vn-img-two', 'link' => 'https://shopee.vn/product/2001/1002', 'commissionRate' => 0.1, 'price' => 180000, 'sales' => 40, 'rating' => 4.8],
                    ['itemId' => 1003, 'shopId' => 2001, 'name' => 'Deal Ba', 'shopName' => 'Shop A', 'image' => 'https://cf.shopee.vn/file/vn-img-three', 'link' => 'https://shopee.vn/product/2001/1003', 'commissionRate' => 0.1, 'price' => 210000, 'sales' => 30, 'rating' => 4.7],
                ],
            ], 200),
        ]);

        $html = $this->get(route('deals.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<main\b[^>]*>(.*?)</main>~s', $html, $mainMatch));

        $this->assertDoesNotMatchRegularExpression('/<a\b(?![^>]*\bhref=)[^>]*>/i', $mainMatch[1]);
        $this->assertStringNotContainsString('san-deal-shopee?tab=products', $mainMatch[1]);
        $this->assertStringContainsString('data-deals-tab="campaigns"', $mainMatch[1]);
        $this->assertStringContainsString('<link rel="preconnect" href="https://down-vn.img.susercontent.com">', $html);
        $this->assertStringContainsString('<link rel="preload" as="image" fetchpriority="high" href="https://down-vn.img.susercontent.com/file/vn-img-one@resize_w240_nl.webp">', $html);
        $this->assertStringContainsString('src="https://down-vn.img.susercontent.com/file/vn-img-one@resize_w240_nl.webp" alt="Deal Một" width="240" height="240"  fetchpriority="high"', $html);
        $this->assertStringContainsString('src="https://down-vn.img.susercontent.com/file/vn-img-three@resize_w240_nl.webp" alt="Deal Ba" width="240" height="240"  loading="lazy" decoding="async"', $html);
        $this->assertStringContainsString('<symbol id="sp-i-ext"', $html);
    }

    public function test_anonymous_public_html_compresses_with_gzip_when_accepted(): void
    {
        $response = $this->withHeaders(['Accept-Encoding' => 'gzip, deflate, br'])
            ->get(route('converter.index'))
            ->assertOk()
            ->assertHeader('Content-Encoding', 'gzip');

        $this->assertStringContainsString('Accept-Encoding', (string) $response->headers->get('Vary'));
        $decoded = gzdecode($response->getContent());
        $this->assertIsString($decoded);
        $this->assertStringContainsString('Đổi link Hoàn Tiền Shopee', $decoded);

        // Authenticated responses skip origin gzip compression (BREACH protection).
        $user = User::factory()->create();
        $authResponse = $this->actingAs($user)
            ->withHeaders(['Accept-Encoding' => 'gzip'])
            ->get(route('converter.index'))
            ->assertOk();
        $this->assertNull($authResponse->headers->get('Content-Encoding'));
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSchema(string $html): array
    {
        $matched = preg_match('~<script data-seo type="application/ld\+json">(.*?)</script>~s', $html, $match);
        $this->assertSame(1, $matched);

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}

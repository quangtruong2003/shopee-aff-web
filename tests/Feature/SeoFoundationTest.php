<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $this->get('https://hoantienshopee.online/ma-giam-gia-shopee?q=abc&utm_source=test')
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')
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
}

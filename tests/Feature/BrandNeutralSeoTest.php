<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ProductSeoSnapshot;
use Database\Seeders\ArticleSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandNeutralSeoTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://hoantienshopee.online';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'production');
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    /**
     * @return list<string>
     */
    private function publicCopy(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new DOMXPath($dom);
        $items = [];

        foreach ($xpath->query('//title | //meta[@name="description"]/@content | //meta[starts-with(@property,"og:")]/@content | //meta[starts-with(@name,"twitter:")]/@content') as $node) {
            $items[] = $node->nodeValue;
        }
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $node) {
            $items[] = $node->textContent;
        }
        foreach ($xpath->query('//*[@alt or @aria-label or @placeholder or @title]') as $node) {
            foreach (['alt', 'aria-label', 'placeholder', 'title'] as $attribute) {
                if ($node->hasAttribute($attribute)) {
                    $items[] = $node->getAttribute($attribute);
                }
            }
        }
        foreach ($xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style)]') as $node) {
            $items[] = $node->nodeValue;
        }

        return array_values(array_filter(array_map(static function (string $value): string {
            $value = str_replace(self::ORIGIN, '', $value);
            $value = str_replace(['Mở Shopee', 'mở Shopee'], '', $value);
            $value = preg_replace('~https?://[^\s"\'<>]*shopee\.vn[^\s"\'<>]*~i', '', $value) ?? $value;

            return trim($value);
        }, $items), static fn (string $value): bool => $value !== ''));
    }

    public function test_indexable_public_pages_contain_no_brand_keyword(): void
    {
        $category = ArticleCategory::factory()->create(['name' => 'Hoàn tiền mua sắm', 'slug' => 'hoan-tien']);
        Article::factory()->published()->create([
            'slug' => 'huong-dan-mua-sam',
            'title' => 'Hướng dẫn mua sắm online nhận hoàn tiền',
            'summary' => 'Cách tạo link hoàn tiền mua sắm và theo dõi đơn hàng.',
            'body' => "## Bắt đầu\n\nDán link sản phẩm và làm theo hướng dẫn.",
            'article_category_id' => $category->id,
        ]);
        $product = ProductSeoSnapshot::factory()->create([
            'item_id' => '123456789',
            'slug' => 'tai-nghe-test',
            'name' => 'Tai nghe Shopee Test',
        ]);

        $paths = [
            '/',
            '/check-gia',
            '/check-hoan-tien',
            '/lich-su-gia-san-pham',
            '/lich-su-gia-san-pham/'.$product->publicSlug(),
            '/ma-giam-gia',
            '/ma-giam-gia/freeship',
            '/san-deal',
            '/huong-dan',
            '/huong-dan/danh-muc/'.$category->slug,
            '/huong-dan/huong-dan-mua-sam',
            '/gioi-thieu',
            '/lien-he',
            '/chinh-sach-hoan-tien',
        ];

        foreach ($paths as $path) {
            $response = $this->get(self::ORIGIN.$path);
            $this->assertSame(200, $response->status(), 'Unexpected status for '.$path);
            $html = $response->getContent();
            $copy = implode("\n", $this->publicCopy($html));
            $this->assertStringNotContainsStringIgnoringCase('shopee', $copy, 'Brand keyword found on '.$path);

            preg_match_all('~(?:href|content)="([^"]+)"~i', $html, $matches);
            foreach ($matches[1] as $url) {
                $parsedPath = parse_url(html_entity_decode($url), PHP_URL_PATH);
                if (is_string($parsedPath)) {
                    $this->assertStringNotContainsStringIgnoringCase('shopee', $parsedPath, 'Brand keyword found in URL path on '.$path);
                }
            }
        }
    }

    public function test_sitemap_paths_and_seeded_guides_are_brand_free(): void
    {
        Article::factory()->published()->create(['slug' => 'mua-sam-hoan-tien']);
        ProductSeoSnapshot::factory()->create(['item_id' => '123456789', 'slug' => 'san-pham-test']);

        foreach (['sitemap.xml', 'sitemap-pages.xml', 'sitemap-articles.xml', 'sitemap-products.xml', 'sitemap-vouchers.xml', 'sitemap-categories.xml'] as $sitemap) {
            $response = $this->get(self::ORIGIN.'/'.$sitemap);
            if ($response->status() === 404) {
                continue;
            }
            $response->assertOk();
            preg_match_all('~<loc>([^<]+)</loc>~', $response->getContent(), $matches);
            foreach ($matches[1] as $url) {
                $path = (string) parse_url($url, PHP_URL_PATH);
                $this->assertStringNotContainsStringIgnoringCase('shopee', $path, 'Brand keyword found in sitemap path: '.$url);
            }
        }

        foreach (ArticleSeeder::drafts() as [$slug, $title, $summary, , $body]) {
            foreach ([$slug, $title, $summary, $body] as $value) {
                $this->assertStringNotContainsStringIgnoringCase('shopee', $value);
            }
        }
    }

    public function test_legacy_brand_urls_redirect_single_hop_to_new_paths(): void
    {
        Article::factory()->published()->create(['slug' => 'hoan-tien-mua-sam-la-gi', 'title' => 'Hoàn tiền mua sắm là gì?']);
        Article::factory()->published()->create(['slug' => 'huong-dan-mua-sam', 'title' => 'Hướng dẫn mua sắm']);
        $product = ProductSeoSnapshot::factory()->create(['item_id' => '123456789', 'slug' => 'san-pham-test']);

        $this->get('/lich-su-gia-shopee')->assertStatus(301)->assertRedirect(route('seo.price.index'));
        $this->get('/lich-su-gia-shopee/'.$product->publicSlug())->assertStatus(301)->assertRedirect(route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id]));
        $this->get('/ma-giam-gia-shopee')->assertStatus(301)->assertRedirect(route('vouchers.index'));
        $this->get('/ma-giam-gia-shopee/freeship')->assertStatus(301)->assertRedirect(route('vouchers.category', ['slug' => 'freeship']));
        $this->get('/san-deal-shopee?tab=products')->assertStatus(301)->assertRedirect(route('deals.index', ['tab' => 'products']));
        $this->get('/check-gia-shopee?product=abc')->assertStatus(301)->assertRedirect(route('seo.check-price', ['product' => 'abc']));
        $this->get('/check-hoan-tien-shopee?product=abc')->assertStatus(301)->assertRedirect(route('seo.check-cashback', ['product' => 'abc']));
        $this->get('/huong-dan/hoan-tien-shopee-la-gi')->assertStatus(301)->assertRedirect(route('articles.show', ['slug' => 'hoan-tien-mua-sam-la-gi']));
        $this->get('/huong-dan/hoan-tien-mua-sam-la-gi')->assertOk();
    }
}

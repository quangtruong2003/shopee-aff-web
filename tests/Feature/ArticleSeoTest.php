<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticleSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_only_reviewed_published_articles_appear_in_listing_and_sitemap(): void
    {
        $this->app->instance('env', 'production');
        $public = Article::factory()->published()->create(['slug' => 'public-guide', 'title' => 'Hướng dẫn đã duyệt']);
        $draft = Article::factory()->create(['slug' => 'private-draft', 'title' => 'Bài chưa duyệt']);
        $future = Article::factory()->published()->create(['slug' => 'future-guide', 'published_at' => now()->addDay()]);
        $unreviewed = Article::factory()->published()->create(['slug' => 'unreviewed-guide', 'reviewed' => false]);

        $this->get('https://hoantienshopee.online/huong-dan')->assertOk()
            ->assertSee($public->title)->assertDontSee($draft->title)
            ->assertDontSee($future->title)->assertDontSee($unreviewed->title);
        $this->get('https://hoantienshopee.online/sitemap-articles.xml')->assertOk()
            ->assertSee('/huong-dan/public-guide')
            ->assertDontSee('private-draft')->assertDontSee('future-guide')->assertDontSee('unreviewed-guide');
        foreach ([$draft, $future, $unreviewed] as $hidden) {
            $this->get('https://hoantienshopee.online/huong-dan/'.$hidden->slug)->assertNotFound();
        }
    }

    public function test_shared_article_url_is_canonical_and_excludes_tracking_parameters(): void
    {
        $article = Article::factory()->published()->create(['slug' => 'share-guide']);
        $url = 'https://hoantienshopee.online/huong-dan/'.$article->slug;
        $this->get($url.'?utm_source=example&ref=private')->assertOk()
            ->assertSee('data-copy-text="'.$url.'"', false)
            ->assertDontSee('data-copy-text="'.$url.'?', false);
    }

    public function test_article_has_escaped_content_canonical_and_seo_override(): void
    {
        $this->app->instance('env', 'production');
        Article::factory()->published()->create([
            'slug' => 'safe-guide',
            'title' => 'Bài viết thực tế',
            'seo_title' => 'Tiêu đề SEO riêng',
            'author_name' => 'Tác giả',
            'body' => "## Hướng dẫn\n\n<script>alert('xss')</script>\n\n[unsafe](javascript:alert(1))",
        ]);

        $this->get('https://hoantienshopee.online/huong-dan/safe-guide')->assertOk()
            ->assertSee('Tiêu đề SEO riêng')->assertSee('Bài viết thực tế')
            ->assertSee('rel="canonical" href="https://hoantienshopee.online/huong-dan/safe-guide"', false)
            ->assertSee('"@type":"Article"', false)
            ->assertDontSee("<script>alert('xss')</script>", false)
            ->assertDontSee('href="javascript:', false);
    }

    public function test_public_identity_and_contact_links_match_structured_data(): void
    {
        $this->app->instance('env', 'production');
        config(['seo.identity.operator' => 'Site operator', 'seo.identity.author' => 'Site author', 'seo.identity.email' => 'support@example.com', 'seo.identity.zalo_number' => '0900000000']);
        $origin = 'https://hoantienshopee.online';
        $this->get($origin.'/gioi-thieu')->assertOk()
            ->assertSee('Site operator')->assertSee('Site author')
            ->assertSee('id="nguoi-phu-trach"', false)
            ->assertSee('"@type":"AboutPage"', false);
        $this->get($origin.'/lien-he')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, no-transform, private')
            ->assertSee('mailto:support@example.com', false)
            ->assertSee('https://zalo.me/0900000000', false)
            ->assertSee('"@type":"ContactPage"', false);
        $this->get($origin.'/')->assertOk()
            ->assertSee('"contactPoint":', false)
            ->assertSee('"email":"support@example.com"', false);
    }

    public function test_unsigned_article_uses_site_author_but_explicit_author_is_preserved(): void
    {
        $this->app->instance('env', 'production');
        config(['seo.identity.author' => 'Site author']);
        Article::factory()->published()->create(['slug' => 'unsigned-guide', 'author_name' => null]);
        Article::factory()->published()->create(['slug' => 'guest-guide', 'author_name' => 'Guest author']);
        $origin = 'https://hoantienshopee.online';
        $this->get($origin.'/huong-dan/unsigned-guide')->assertOk()
            ->assertSee('Site author')->assertSee('#nguoi-phu-trach', false)
            ->assertSee('"author":{"@type":"Person"', false)
            ->assertSee('Xuất bản')->assertSee('Cập nhật');
        $this->get($origin.'/huong-dan/guest-guide')->assertOk()
            ->assertSee('Guest author')
            ->assertSee('"author":{"@type":"Person","name":"Guest author"}', false)
            ->assertDontSee('Site author');
    }

    public function test_article_admin_is_restricted_to_admin_users(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]), 'admin')
            ->get('/admin/articles')->assertForbidden();

        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]))
            ->get('/admin/articles/create')->assertOk()->assertSee('Nội dung Markdown');
    }

    public function test_article_and_category_emit_rich_schema_4_level_breadcrumb_and_article_og_tags(): void
    {
        $this->app->instance('env', 'production');
        $category = ArticleCategory::factory()->create(['slug' => 'hoan-tien', 'name' => 'Hoàn tiền Shopee']);
        $article = Article::factory()->published()->create([
            'slug' => 'chi-tiet-hoan-tien',
            'title' => 'Hướng dẫn chi tiết hoàn tiền Shopee',
            'article_category_id' => $category->id,
            'body' => "## Các bước thực hiện\n\nDán link sản phẩm Shopee và kiểm tra hoàn tiền trước khi đặt đơn hàng.",
        ]);

        $response = $this->get('https://hoantienshopee.online/huong-dan/'.$article->slug)->assertOk();
        $response->assertSee('property="article:published_time"', false)
            ->assertSee('property="article:modified_time"', false)
            ->assertSee('property="article:section" content="Hoàn tiền Shopee"', false);

        preg_match('~<script data-seo type="application/ld\+json">(.*?)</script>~s', $response->getContent(), $match);
        $schema = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $nodes = collect($schema['@graph'])->keyBy('@type');

        $this->assertSame('ImageObject', $nodes['Article']['image']['@type']);
        $this->assertSame(1200, $nodes['Article']['image']['width']);
        $this->assertSame('Hoàn tiền Shopee', $nodes['Article']['articleSection']);
        $this->assertGreaterThan(10, $nodes['Article']['wordCount']);
        $this->assertSame('ImageObject', $nodes['Article']['publisher']['logo']['@type']);
        $this->assertCount(4, $nodes['BreadcrumbList']['itemListElement']);
        $this->assertSame('Hoàn tiền Shopee', $nodes['BreadcrumbList']['itemListElement'][2]['name']);

        $catResponse = $this->get('https://hoantienshopee.online/huong-dan/danh-muc/'.$category->slug)->assertOk();
        preg_match('~<script data-seo type="application/ld\+json">(.*?)</script>~s', $catResponse->getContent(), $catMatch);
        $catNodes = collect(json_decode($catMatch[1], true, flags: JSON_THROW_ON_ERROR)['@graph'])->keyBy('@type');
        $this->assertSame('ItemList', $catNodes['CollectionPage']['mainEntity']['@type']);
        $this->assertCount(3, $catNodes['BreadcrumbList']['itemListElement']);
    }
}

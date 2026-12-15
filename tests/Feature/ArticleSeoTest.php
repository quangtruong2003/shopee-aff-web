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

    public function test_content_preparation_is_bounded_idempotent_and_never_publishes(): void
    {
        foreach (['hoan-tien', 'voucher', 'lich-su-gia'] as $slug) {
            ArticleCategory::query()->create(['slug' => $slug, 'name' => $slug]);
        }
        $this->artisan('seo:prepare-content')->assertSuccessful();
        $this->assertDatabaseCount('articles', 0);
        $this->artisan('seo:prepare-content', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('articles', 2);
        $first = Article::query()->where('slug', 'so-sanh-gia-shopee-theo-don-vi')->firstOrFail();
        $first->update(['body' => 'Nội dung biên tập riêng']);
        $this->artisan('seo:prepare-content', ['--apply' => true])->assertSuccessful();
        $this->artisan('seo:prepare-content', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('articles', 3);
        $this->assertSame('Nội dung biên tập riêng', $first->fresh()->body);
        $this->assertSame(3, Article::query()->where('status', 'draft')->where('reviewed', false)->whereNull('published_at')->count());
        $this->assertSame(0, Article::query()->publiclyVisible()->count());
    }

    public function test_lookup_links_only_to_reviewed_relevant_guides(): void
    {
        $category = ArticleCategory::query()->create(['slug' => 'lich-su-gia', 'name' => 'Lịch sử giá']);
        $other = ArticleCategory::query()->create(['slug' => 'hoan-tien', 'name' => 'Hoàn tiền']);
        $guide = Article::factory()->published()->create(['article_category_id' => $category->id, 'title' => 'Hướng dẫn giá đã duyệt']);
        $draft = Article::factory()->create(['article_category_id' => $category->id, 'title' => 'Bản nháp giá riêng']);
        $future = Article::factory()->published()->create(['article_category_id' => $category->id, 'published_at' => now()->addDay(), 'title' => 'Bài giá chưa xuất bản']);
        $unrelated = Article::factory()->published()->create(['article_category_id' => $other->id, 'title' => 'Hướng dẫn hoàn tiền riêng']);
        $this->get('/check-gia-shopee')->assertOk()->assertSee($guide->title)->assertSee(route('articles.show', ['slug' => $guide->slug]))
            ->assertDontSee($draft->title)->assertDontSee($future->title)->assertDontSee($unrelated->title);
        $this->get('/check-hoan-tien-shopee')->assertOk()->assertSee($unrelated->title)->assertDontSee($guide->title);
        $this->get('/lich-su-gia-shopee')->assertOk()->assertSee($guide->title);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Article;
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

    public function test_article_admin_is_restricted_to_admin_users(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get('/admin/articles')->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/admin/articles/create')->assertOk()->assertSee('Nội dung Markdown');
    }
}

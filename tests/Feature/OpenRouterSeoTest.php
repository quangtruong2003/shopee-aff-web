<?php

namespace Tests\Feature;

use App\Filament\Pages\SeoCenter;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\User;
use App\Services\OpenRouterSeo;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OpenRouterSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_select_and_remove_key_without_generating_content(): void
    {
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        Http::preventStrayRequests();
        Http::fake([
            'https://openrouter.ai/api/v1/models' => Http::response(['data' => [
                ['id' => 'vendor/text:free', 'architecture' => ['output_modalities' => ['text']], 'pricing' => ['prompt' => '0', 'completion' => '0']],
                ['id' => 'vendor/image', 'architecture' => ['output_modalities' => ['image']]],
            ]]),
            'https://openrouter.ai/api/v1/key' => Http::response(['data' => ['is_management_key' => false]]),
        ]);
        $page = Livewire::test(SeoCenter::class)
            ->callAction('configureOpenRouter', data: ['api_key' => 'sk-or-v1-test-secret', 'model' => 'vendor/text:free', 'confirmation_password' => 'password'])
            ->assertHasNoActionErrors();
        $settings = AppSetting::current(fresh: true);
        $this->assertSame('vendor/text:free', $settings->seo_openrouter_model);
        $this->assertSame('sk-or-v1-test-secret', $settings->seo_openrouter_key);
        $this->assertNotSame('sk-or-v1-test-secret', DB::table('app_settings')->value('seo_openrouter_key'));
        $this->assertArrayNotHasKey('seo_openrouter_key', $settings->toArray());
        Livewire::test(SeoCenter::class)->assertDontSee('sk-or-v1-test-secret');
        $page->callAction('testOpenRouter')->assertHasNoActionErrors();
        $page->callAction('generateSeoDraft', data: ['keyword' => 'check giá sản phẩm', 'confirm_cost' => false])->assertHasActionErrors(['confirm_cost']);
        $page->unmountAction();
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/chat/completions'));
        $this->assertArrayNotHasKey('vendor/image', app(OpenRouterSeo::class)->models());
        $page->callAction('disconnectOpenRouter', data: ['confirmation_password' => 'password'])->assertHasNoActionErrors();
        $this->assertNull(AppSetting::current(fresh: true)->seo_openrouter_key);
    }

    public function test_selected_model_generates_only_reviewable_drafts_and_deduplicates_before_calling(): void
    {
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        AppSetting::current(fresh: true)->update(['seo_openrouter_key' => 'test-secret', 'seo_openrouter_model' => 'vendor/text:free']);
        ArticleCategory::query()->create(['slug' => 'lich-su-gia', 'name' => 'Lịch sử giá']);
        $body = "## Kiểm tra giá\n\n".str_repeat('Đối chiếu đúng sản phẩm và phân loại trước khi mua. ', 20);
        Http::preventStrayRequests();
        Http::fake(['https://openrouter.ai/api/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'title' => 'Hướng dẫn check giá sản phẩm', 'summary' => 'Kiểm tra giá trước khi mua.', 'body' => $body,
            'seo_title' => 'Check giá sản phẩm', 'seo_description' => 'Cách đối chiếu giá sản phẩm.',
            'reviewed' => true, 'status' => 'published',
        ], JSON_THROW_ON_ERROR)]]]])]);
        $client = app(OpenRouterSeo::class);
        $article = $client->generate('check giá sản phẩm');
        $this->assertSame('draft', $article->status);
        $this->assertFalse($article->reviewed);
        $this->assertNull($article->published_at);
        $this->assertSame(0, Article::query()->publiclyVisible()->count());
        Http::assertSent(fn ($request) => $request['model'] === 'vendor/text:free' && $request['max_tokens'] === 3000 && $request->hasHeader('Authorization', 'Bearer test-secret'));
        try {
            $client->generate('check giá sản phẩm');
            $this->fail('Duplicate accepted.');
        } catch (DomainException) {
            Http::assertSentCount(1);
        }
    }

    public function test_failed_key_verification_preserves_existing_configuration(): void
    {
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        AppSetting::current(fresh: true)->update(['seo_openrouter_key' => 'old-key', 'seo_openrouter_model' => 'vendor/text']);
        Http::fake([
            'https://openrouter.ai/api/v1/models' => Http::response(['data' => [
                ['id' => 'vendor/text', 'architecture' => ['output_modalities' => ['text']]],
            ]]),
            'https://openrouter.ai/api/v1/key' => Http::response([], 401),
        ]);
        Livewire::test(SeoCenter::class)->callAction('configureOpenRouter', data: ['api_key' => 'bad-key', 'model' => 'vendor/text', 'confirmation_password' => 'password']);
        $this->assertSame('old-key', AppSetting::current(fresh: true)->seo_openrouter_key);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/chat/completions'));
    }

    public function test_invalid_ai_output_is_not_published_or_saved(): void
    {
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        AppSetting::current(fresh: true)->update(['seo_openrouter_key' => 'test-secret', 'seo_openrouter_model' => 'vendor/text']);
        ArticleCategory::query()->create(['slug' => 'lich-su-gia', 'name' => 'Lịch sử giá']);
        Http::fake(['https://openrouter.ai/api/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'not json']]]])]);
        try {
            app(OpenRouterSeo::class)->generate('check giá sản phẩm');
            $this->fail('Invalid output accepted.');
        } catch (DomainException) {
            $this->assertDatabaseCount('articles', 0);
        }
    }

    public function test_non_admin_cannot_generate_drafts(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        Http::fake();
        $this->expectException(HttpException::class);
        try {
            app(OpenRouterSeo::class)->generate('check giá sản phẩm');
        } finally {
            Http::assertNothingSent();
        }
    }
}

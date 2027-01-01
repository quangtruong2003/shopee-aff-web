<?php

namespace Tests\Feature;

use App\Filament\Resources\Articles\Pages\CreateArticle;
use App\Filament\Resources\Articles\Pages\EditArticle;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ArticleEditorUxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_scheduled_and_published_article_creation_require_publication_date_without_writing_a_record(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        foreach (['scheduled', 'published'] as $status) {
            Livewire::actingAs($admin, 'admin')
                ->test(CreateArticle::class)
                ->fillForm([
                    'title' => 'Bài thử của trình kiểm thử',
                    'slug' => 'editor-fixture-'.$status,
                    'summary' => 'Tóm tắt thử nghiệm.',
                    'body' => 'Nội dung thử nghiệm.',
                    'status' => $status,
                    'published_at' => null,
                    'reviewed' => true,
                ])
                ->call('create')
                ->assertHasFormErrors(['published_at' => 'required']);
        }

        $this->assertDatabaseCount('articles', 0);
    }

    public function test_missing_scheduled_publication_date_does_not_change_the_existing_record(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $record = Article::factory()->published()->create();
        $record = $record->fresh();
        $before = $record->getRawOriginal();

        Livewire::actingAs($admin, 'admin')
            ->test(EditArticle::class, ['record' => $record->getRouteKey()])
            ->fillForm([
                'status' => 'scheduled',
                'published_at' => null,
            ])
            ->call('save')
            ->assertHasFormErrors(['published_at' => 'required']);

        $this->assertSame($before, $record->fresh()->getRawOriginal());
    }

    public function test_editor_context_uses_persisted_status_after_native_save(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $record = Article::factory()->create();
        $page = Livewire::actingAs($admin, 'admin')
            ->test(EditArticle::class, ['record' => $record->getRouteKey()])
            ->assertSeeHtml('data-saved-status="draft"')
            ->fillForm(['status' => 'in_review']);

        $page->assertSeeHtml('data-saved-status="draft"');
        $this->assertSame('draft', $record->fresh()->status);

        $page->call('save')
            ->assertHasNoFormErrors()
            ->assertSeeHtml('data-saved-status="in_review"');

        $this->assertSame('in_review', $record->fresh()->status);
        $this->assertFalse($record->fresh()->reviewed);
    }
}

<?php

namespace App\Models;

use Database\Factories\ArticleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['title', 'slug', 'summary', 'body', 'author_name', 'status', 'reviewed', 'published_at', 'seo_title', 'seo_description', 'article_category_id'])]
class Article extends Model
{
    /** @use HasFactory<ArticleFactory> */
    use HasFactory;

    private const EDITABLE_CONTENT = ['title', 'summary', 'body', 'author_name', 'seo_title', 'seo_description', 'article_category_id'];

    protected static function booted(): void
    {
        static::updating(function (Article $article): void {
            if (! $article->isDirty(self::EDITABLE_CONTENT)) {
                return;
            }
            $article->revisions()->create([
                'editor_id' => auth()->id(),
                'snapshot' => array_intersect_key($article->getRawOriginal(), array_flip([...self::EDITABLE_CONTENT, 'status', 'reviewed', 'published_at'])),
            ]);
            if ($article->getOriginal('reviewed')) {
                $article->reviewed = false;
            }
        });
    }

    public function publicAuthorName(): string
    {
        return filled($this->author_name) ? $this->author_name : AppSetting::current()->effectiveContactAuthorName();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ArticleCategory::class, 'article_category_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ArticleRevision::class);
    }

    protected function casts(): array
    {
        return ['reviewed' => 'boolean', 'published_at' => 'datetime'];
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereIn('status', ['published', 'scheduled'])
            ->where('reviewed', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }
}

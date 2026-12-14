<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PrepareSeoContent extends Command
{
    protected $signature = 'seo:prepare-content {--apply : Create review-only drafts} {--limit=2 : Maximum new drafts}';

    protected $description = 'Prepare a bounded set of curated shopping guides without overwriting editorial content';

    public function handle(): int
    {
        $limit = max(1, min(5, (int) $this->option('limit')));
        $count = 0;
        foreach (config('seo-content-briefs', []) as $brief) {
            if ($count >= $limit) {
                break;
            }
            $category = ArticleCategory::query()->where('slug', $brief['category'])->first();
            if (! $category || Article::query()->where('slug', $brief['slug'])->orWhere('title', $brief['title'])->exists()) {
                continue;
            }
            if ($this->option('apply')) {
                Article::query()->firstOrCreate(['slug' => $brief['slug']], [
                    'title' => $brief['title'],
                    'summary' => $brief['summary'],
                    'body' => $brief['body'],
                    'article_category_id' => $category->id,
                    'status' => 'draft',
                    'reviewed' => false,
                    'seo_title' => Str::limit($brief['title'], 120, ''),
                    'seo_description' => Str::limit($brief['summary'], 160, ''),
                ]);
            }
            $count++;
            $this->line(($this->option('apply') ? 'Draft: ' : 'Eligible: ').$brief['slug']);
        }
        $this->info($count.' content briefs processed. Publication requires editorial review.');

        return self::SUCCESS;
    }
}

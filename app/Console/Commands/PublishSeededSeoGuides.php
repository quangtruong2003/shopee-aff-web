<?php

namespace App\Console\Commands;

use App\Models\Article;
use Database\Seeders\ArticleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PublishSeededSeoGuides extends Command
{
    protected $signature = 'seo:publish-seeded-guides {--apply : Publish the exact eligible built-in guides}';

    protected $description = 'Preview or publish a curated set of unchanged, verified built-in guides';

    private const GUIDE_SLUGS = [
        'hoan-tien-shopee-la-gi',
        'cach-mua-hang-shopee-duoc-hoan-tien',
        'vi-sao-don-hang-khong-duoc-hoan-tien',
        'bao-lau-nhan-tien-hoan-shopee',
        'cach-rut-tien-hoan-shopee',
        'cach-kiem-tra-lich-su-gia-shopee',
        'cach-nhan-biet-giam-gia-ao',
        'phan-biet-tien-hoan-va-voucher',
        'bao-mat-khi-dung-dich-vu-hoan-tien',
        'voucher-shopee-khong-ap-dung-duoc',
        'cach-tinh-giam-toi-da-voucher',
        'voucher-freeship-va-phi-van-chuyen',
        'so-sanh-gia-shopee-giua-cac-shop',
        'lap-ngan-sach-san-sale-shopee',
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $count = 0;
        foreach (ArticleSeeder::drafts() as [$slug, $title, $summary, $category, $body]) {
            if (! in_array($slug, self::GUIDE_SLUGS, true)) {
                continue;
            }

            $eligible = DB::transaction(function () use ($slug, $title, $summary, $category, $body, $apply): bool {
                $article = Article::query()->where('slug', $slug)->lockForUpdate()->first();
                if (! $article || $article->status !== 'draft' || $article->reviewed || $article->published_at !== null
                    || $article->title !== $title || $article->summary !== $summary || $article->body !== $body
                    || $article->category?->slug !== $category || filled($article->author_name)
                    || filled($article->seo_title) || filled($article->seo_description) || $article->revisions()->exists()) {
                    return false;
                }
                if ($apply) {
                    $article->update(['status' => 'published', 'reviewed' => true, 'published_at' => now()]);
                }

                return true;
            });
            if ($eligible) {
                $count++;
                $this->line(($apply ? 'Published: ' : 'Eligible: ').$slug);
            }
        }
        $this->info(($apply ? 'Published ' : 'Eligible ').$count.' unchanged built-in guides.');

        return self::SUCCESS;
    }
}

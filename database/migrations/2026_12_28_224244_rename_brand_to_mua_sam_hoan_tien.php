<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function replaceBrand(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return str_replace('Hoàn Tiền Mua Sắm', 'Mua Sắm Hoàn Tiền', $value);
    }

    private function normalizeHeroTitle(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        if (preg_match('/^(?:Tạo|Đổi) link (?:Hoàn Tiền Mua Sắm|Mua Sắm Hoàn Tiền)$/u', trim($value)) === 1) {
            return 'Tạo link Hoàn Tiền';
        }

        return $this->replaceBrand($value);
    }

    public function up(): void
    {
        if (! DB::table('legal_documents')->where('kind', 'terms')->where('version', '2.1')->exists()) {
            $documents = require database_path('legal/2026-12-mua-sam-hoan-tien.php');
            foreach (['privacy', 'terms'] as $kind) {
                if (DB::table('legal_documents')->where('kind', $kind)->where('version', '2.1')->exists()) {
                    continue;
                }
                $document = $documents[$kind];
                DB::table('legal_documents')->insert([
                    'kind' => $kind,
                    'version' => '2.1',
                    'title' => $document['title'],
                    'sections' => json_encode($document['sections'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'published_at' => now(),
                    'effective_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach (DB::table('articles')->orderBy('id')->get(['id', 'title', 'summary', 'body', 'seo_title', 'seo_description']) as $article) {
            $update = [];
            foreach (['title', 'summary', 'body', 'seo_title', 'seo_description'] as $column) {
                $cleaned = $this->replaceBrand($article->{$column});
                if ($cleaned !== $article->{$column}) {
                    $update[$column] = $cleaned;
                }
            }
            if ($update !== []) {
                DB::table('articles')->where('id', $article->id)->update($update);
            }
        }

        foreach (DB::table('article_categories')->orderBy('id')->get(['id', 'name', 'description']) as $category) {
            $update = [];
            foreach (['name', 'description'] as $column) {
                $cleaned = $this->replaceBrand($category->{$column});
                if ($cleaned !== $category->{$column}) {
                    $update[$column] = $cleaned;
                }
            }
            if ($update !== []) {
                DB::table('article_categories')->where('id', $category->id)->update($update);
            }
        }

        foreach (DB::table('seo_metadata')->orderBy('id')->get(['id', 'title', 'description']) as $meta) {
            $update = [];
            foreach (['title', 'description'] as $column) {
                $cleaned = $this->replaceBrand($meta->{$column});
                if ($cleaned !== $meta->{$column}) {
                    $update[$column] = $cleaned;
                }
            }
            if ($update !== []) {
                DB::table('seo_metadata')->where('id', $meta->id)->update($update);
            }
        }

        foreach (DB::table('app_settings')->orderBy('id')->get() as $settings) {
            $update = [];
            foreach (['brand_name', 'brand_slogan'] as $column) {
                $cleaned = $this->replaceBrand($settings->{$column} ?? null);
                if ($cleaned !== ($settings->{$column} ?? null)) {
                    $update[$column] = $cleaned;
                }
            }
            $extra = is_string($settings->extra_settings) ? json_decode($settings->extra_settings, true) : null;
            if (is_array($extra)) {
                $changed = false;
                foreach ($extra as $key => $value) {
                    if (! is_string($value)) {
                        continue;
                    }
                    $cleaned = $key === 'home_hero_title' ? $this->normalizeHeroTitle($value) : $this->replaceBrand($value);
                    if ($cleaned !== $value) {
                        $extra[$key] = $cleaned;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $update['extra_settings'] = json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
            }
            if ($update !== []) {
                DB::table('app_settings')->where('id', $settings->id)->update($update);
            }
        }

        AppSetting::clearCache();
    }

    public function down(): void
    {
        foreach (['privacy', 'terms'] as $kind) {
            $ids = DB::table('legal_documents')->where('kind', $kind)->where('version', '2.1')->pluck('id');
            if ($ids->isNotEmpty() && ! DB::table('legal_acceptances')->whereIn('legal_document_id', $ids)->exists()) {
                DB::table('legal_documents')->whereIn('id', $ids)->delete();
            }
        }
        AppSetting::clearCache();
    }
};

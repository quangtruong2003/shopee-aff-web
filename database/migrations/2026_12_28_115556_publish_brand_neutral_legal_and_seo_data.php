<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const TEXT_RULES = [
        'Hoàn Tiền Shopee Online' => 'Hoàn Tiền Mua Sắm',
        'Hoàn tiền Shopee Online' => 'Hoàn tiền mua sắm',
        'hoàn tiền Shopee Online' => 'hoàn tiền mua sắm',
        'Hoàn Tiền Shopee' => 'Hoàn Tiền Mua Sắm',
        'Hoàn tiền Shopee' => 'Hoàn tiền mua sắm',
        'hoàn tiền Shopee' => 'hoàn tiền mua sắm',
        'Shopee Cashback' => 'Hoàn Tiền Mua Sắm',
        'Shopee Hoàn Tiền' => 'Hoàn Tiền Mua Sắm',
        'mua sắm hoàn tiền Shopee' => 'mua sắm hoàn tiền',
        'ShopeeVIP' => 'VIP',
        'Shopee Xu' => 'xu thưởng',
        'Mã giảm giá Shopee' => 'Mã giảm giá',
        'mã giảm giá Shopee' => 'mã giảm giá',
        'mã freeship Shopee' => 'mã freeship',
        'Voucher Shopee' => 'Voucher mua sắm',
        'voucher Shopee' => 'voucher mua sắm',
        'Săn deal Shopee' => 'Săn deal',
        'săn deal Shopee' => 'săn deal',
        'Lịch sử giá Shopee' => 'Lịch sử giá sản phẩm',
        'lịch sử giá Shopee' => 'lịch sử giá sản phẩm',
        'Check hoàn tiền Shopee' => 'Check hoàn tiền mua sắm',
        'check hoàn tiền Shopee' => 'check hoàn tiền mua sắm',
        'Check giá Shopee' => 'Check giá sản phẩm',
        'check giá Shopee' => 'check giá sản phẩm',
        'kiểm tra giá Shopee' => 'kiểm tra giá online',
        'tiền hoàn Shopee' => 'tiền hoàn mua sắm',
        'Link sản phẩm Shopee' => 'Link sản phẩm',
        'link sản phẩm Shopee' => 'link sản phẩm',
        'Sản phẩm Shopee' => 'Sản phẩm',
        'sản phẩm Shopee' => 'sản phẩm',
        'đơn hàng Shopee' => 'đơn hàng mua sắm',
        'đơn Shopee' => 'đơn mua sắm',
        'hoa hồng Shopee' => 'hoa hồng đối tác',
        'Hoa hồng Shopee' => 'Hoa hồng đối tác',
        'đối soát từ Shopee' => 'đối soát từ sàn đối tác',
        'đối soát của Shopee' => 'đối soát của sàn đối tác',
        'ứng dụng Shopee' => 'ứng dụng mua sắm',
        'website chính thức của Shopee' => 'website chính thức của sàn đối tác',
        'độc lập với Shopee' => 'độc lập với sàn đối tác',
        'Mở Shopee' => 'Mở trang mua hàng',
        'mở Shopee' => 'mở trang mua hàng',
        'mua Shopee' => 'mua sắm online',
        'mua sắm Shopee' => 'mua sắm online',
        'trên Shopee' => 'trên sàn đối tác',
        'từ Shopee' => 'từ sàn đối tác',
        'của Shopee' => 'của sàn đối tác',
        'với Shopee' => 'với sàn đối tác',
        'tại Shopee' => 'tại sàn đối tác',
        'ưu đãi Shopee' => 'ưu đãi mua sắm',
        'chiến dịch Shopee' => 'chiến dịch mua sắm',
        'Chiến dịch Shopee' => 'Chiến dịch mua sắm',
        'lịch sử giá Shopee' => 'lịch sử giá sản phẩm',
        '/ma-giam-gia-shopee' => '/ma-giam-gia',
        '/san-deal-shopee' => '/san-deal',
        '/lich-su-gia-shopee' => '/lich-su-gia-san-pham',
        '/check-gia-shopee' => '/check-gia',
        '/check-hoan-tien-shopee' => '/check-hoan-tien',
    ];

    private function cleanText(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $value = strtr($value, self::TEXT_RULES);
        $value = preg_replace('/\[([^\]]+)\]\(https?:\/\/[^)]*shopee[^)]*\)/iu', '$1', $value) ?? $value;
        $value = preg_replace('/(?<![A-Za-z])Shopee(?![A-Za-z])/u', 'sàn đối tác', $value) ?? $value;

        return $value;
    }

    public function up(): void
    {
        foreach (['privacy', 'terms'] as $kind) {
            $exists = DB::table('legal_documents')->where('kind', $kind)->where('version', '2.0')->exists();
            if ($exists) {
                continue;
            }
            $documents = require database_path('legal/2026-12-brand-neutral.php');
            $document = $documents[$kind];
            DB::table('legal_documents')->insert([
                'kind' => $kind,
                'version' => '2.0',
                'title' => $document['title'],
                'sections' => json_encode($document['sections'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'published_at' => now(),
                'effective_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $legacySlugs = [];
        foreach (DB::table('articles')->orderBy('id')->get(['id', 'slug']) as $article) {
            if (! str_contains(strtolower((string) $article->slug), 'shopee')) {
                continue;
            }
            $oldSlug = (string) $article->slug;
            $newSlug = (string) (config('seo.legacy_article_slugs')[$oldSlug] ?? '');
            if ($newSlug === '') {
                $newSlug = trim((string) preg_replace('/-?shopee-?/i', '-', $oldSlug), '-');
                $newSlug = Str::slug($newSlug) ?: 'bai-viet-'.$article->id;
            }
            $candidate = $newSlug;
            $suffix = 2;
            while (DB::table('articles')->where('slug', $candidate)->where('id', '!=', $article->id)->exists()) {
                $candidate = $newSlug.'-'.$suffix;
                $suffix++;
            }
            DB::table('articles')->where('id', $article->id)->update(['slug' => $candidate]);
            $legacySlugs[$oldSlug] = $candidate;
        }

        foreach (DB::table('articles')->orderBy('id')->get(['id', 'title', 'summary', 'body', 'seo_title', 'seo_description']) as $article) {
            $update = [];
            foreach (['title', 'summary', 'body', 'seo_title', 'seo_description'] as $column) {
                $cleaned = $this->cleanText($article->{$column});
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
                $cleaned = $this->cleanText($category->{$column});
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
                $cleaned = $this->cleanText($meta->{$column});
                if ($cleaned !== $meta->{$column}) {
                    $update[$column] = $cleaned;
                }
            }
            if ($update !== []) {
                DB::table('seo_metadata')->where('id', $meta->id)->update($update);
            }
        }

        foreach (DB::table('cashback_orders')->orderBy('id')->get(['id', 'item_name', 'invalid_reason']) as $order) {
            $update = [];
            foreach (['item_name', 'invalid_reason'] as $column) {
                $cleaned = $this->cleanText($order->{$column});
                if ($cleaned !== $order->{$column}) {
                    $update[$column] = $cleaned;
                }
            }
            if ($update !== []) {
                DB::table('cashback_orders')->where('id', $order->id)->update($update);
            }
        }

        foreach (DB::table('cashback_order_events')->orderBy('id')->get(['id', 'note']) as $event) {
            $cleaned = $this->cleanText($event->note);
            if ($cleaned !== $event->note) {
                DB::table('cashback_order_events')->where('id', $event->id)->update(['note' => $cleaned]);
            }
        }

        foreach (DB::table('app_settings')->orderBy('id')->get() as $settings) {
            $update = [];
            foreach (['brand_name', 'brand_slogan'] as $column) {
                $cleaned = $this->cleanText($settings->{$column} ?? null);
                if ($cleaned !== ($settings->{$column} ?? null)) {
                    $update[$column] = $cleaned;
                }
            }
            $extra = is_string($settings->extra_settings) ? json_decode($settings->extra_settings, true) : null;
            if (is_array($extra)) {
                $changed = false;
                foreach ($extra as $key => $value) {
                    if (is_string($value)) {
                        $cleaned = $this->cleanText($value);
                        if ($cleaned !== $value) {
                            $extra[$key] = $cleaned;
                            $changed = true;
                        }
                    }
                }
                $merged = array_merge(is_array($extra['seo_legacy_article_slugs'] ?? null) ? $extra['seo_legacy_article_slugs'] : [], $legacySlugs);
                if ($legacySlugs !== [] && ($extra['seo_legacy_article_slugs'] ?? null) !== $merged) {
                    $extra['seo_legacy_article_slugs'] = $merged;
                    $changed = true;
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
            DB::table('legal_documents')->where('kind', $kind)->where('version', '2.0')->delete();
        }
        AppSetting::clearCache();
    }
};

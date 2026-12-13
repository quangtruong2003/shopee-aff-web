<?php

namespace App\Filament\Pages;

use App\Models\Article;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Services\SeoManager;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class SeoCenter extends Page
{
    protected string $view = 'filament.pages.seo-center';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Phân tích';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'SEO Center';

    protected static ?string $title = 'SEO Center';

    protected function getViewData(): array
    {
        $seo = app(SeoManager::class);

        return [
            'urls' => $seo->sitemapUrls(),
            'articles' => Article::query()->publiclyVisible()->count(),
            'drafts' => Article::query()->whereIn('status', ['draft', 'in_review'])->count(),
            'products' => ProductSeoSnapshot::query()->publiclyVisible()->count(),
            'overrides' => SeoMetadata::query()->count(),
            'redirects' => SeoRedirect::query()->count(),
            'integrations' => [
                'Google Search Console' => filled(config('seo.google_verification')),
                'Bing Webmaster Tools' => filled(config('seo.bing_verification')),
                'GA4' => (bool) config('seo.ga4_enabled') && preg_match('/^G-[A-Z0-9]{4,20}$/D', (string) config('seo.ga4_measurement_id')) === 1,
                'IndexNow' => $seo->indexNowKey() !== null,
                'Đồng bộ lịch sử giá' => (bool) config('seo.product_sync_enabled'),
            ],
        ];
    }
}

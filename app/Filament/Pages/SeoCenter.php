<?php

namespace App\Filament\Pages;

use App\Models\Article;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Services\GoogleSeoReporting;
use App\Services\SeoGrowthPlanner;
use App\Services\SeoHealthMonitor;
use App\Services\SeoManager;
use App\Services\SeoSearchInsights;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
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
        $googleReporting = app(GoogleSeoReporting::class);

        return [
            'urls' => $urls = $seo->sitemapUrls(),
            'healthReport' => app(SeoHealthMonitor::class)->report(),
            'opportunities' => app(SeoGrowthPlanner::class)->opportunities(),
            'priorityKeywords' => app(SeoGrowthPlanner::class)->priorityKeywords(),
            'searchInsights' => app(SeoSearchInsights::class)->report(),
            'editorialQueue' => app(SeoGrowthPlanner::class)->editorialQueue(),
            'googleReports' => ['gsc' => $googleReporting->report('gsc'), 'ga4' => $googleReporting->report('ga4')],
            'keywordClusters' => config('seo-keywords', []),
            'keywordCount' => collect(config('seo-keywords', []))->sum(fn (array $cluster): int => count($cluster['terms'])),
            'productCandidates' => ProductSeoSnapshot::query()->count(),
            'pendingCandidates' => DB::table('product_seo_candidates')->count(),
            'keywordResearchCount' => collect(config('seo-keywords', []))->sum(fn (array $cluster): int => $cluster['research_count'] ?? 0),
            'productSyncLimit' => max(1, min(10, (int) config('seo.product_sync_limit', 5))),
            'productSyncHours' => (int) config('seo.product_sync_interval_hours', 6),
            'articles' => Article::query()->publiclyVisible()->count(),
            'drafts' => Article::query()->whereIn('status', ['draft', 'in_review'])->count(),
            'products' => count(array_filter($urls, fn (string $url): bool => str_starts_with($url, $seo->origin().'/lich-su-gia-shopee/'))),
            'overrides' => SeoMetadata::query()->count(),
            'redirects' => SeoRedirect::query()->count(),
            'integrations' => [
                'Thẻ xác minh Google Search Console' => filled(config('seo.google_verification')),
                'Bing Webmaster Tools' => filled(config('seo.bing_verification')),
                'GA4' => (bool) config('seo.ga4_enabled') && preg_match('/^G-[A-Z0-9]{4,20}$/D', (string) config('seo.ga4_measurement_id')) === 1,
                'IndexNow' => $seo->indexNowKey() !== null,
                'Đồng bộ lịch sử giá' => (bool) config('seo.product_sync_enabled'),
            ],
        ];
    }
}

<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Articles\ArticleResource;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Services\GoogleSeoReporting;
use App\Services\OpenRouterSeo;
use App\Services\SeoGrowthPlanner;
use App\Services\SeoHealthMonitor;
use App\Services\SeoManager;
use App\Services\SeoSearchInsights;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;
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

    protected function getHeaderActions(): array
    {
        return [
            Action::make('configureOpenRouter')
                ->label('Cấu hình OpenRouter')
                ->modalHeading('API OpenRouter cho SEO')
                ->modalDescription('Lưu API key được mã hóa và chọn model văn bản. Kiểm tra key không tạo nội dung hay tiêu token.')
                ->fillForm(fn (): array => ['model' => AppSetting::current()->seo_openrouter_model])
                ->schema([
                    TextInput::make('api_key')->label('API key mới')->password()->revealable()->autocomplete('off')->maxLength(512)
                        ->helperText('Để trống để giữ key đã lưu. Key hiện có không được gửi lại trình duyệt.'),
                    Select::make('model')->label('Model')->searchable()->required()
                        ->options(function (): array {
                            $options = app(OpenRouterSeo::class)->models();
                            $current = AppSetting::current()->seo_openrouter_model;
                            if ($current && ! isset($options[$current])) {
                                $options[$current] = $current.' · Đã lưu';
                            }

                            return $options;
                        }),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $client = app(OpenRouterSeo::class);
                    $settings = AppSetting::current(fresh: true);
                    $model = (string) ($data['model'] ?? '');
                    $key = trim((string) ($data['api_key'] ?? ''));
                    if (! $client->validModel($model) || ! array_key_exists($model, $client->models())) {
                        throw ValidationException::withMessages(['data.model' => 'Model không có trong danh sách hiện tại.']);
                    }
                    if ($key === '' && ! $settings->seo_openrouter_key) {
                        throw ValidationException::withMessages(['data.api_key' => 'Nhập API key OpenRouter.']);
                    }
                    if ($key !== '') {
                        if (RateLimiter::tooManyAttempts('seo.openrouter.key-check', 5)) {
                            Notification::make()->title('Quá nhiều lần kiểm tra key. Thử lại sau.')->warning()->send();

                            return;
                        }
                        RateLimiter::hit('seo.openrouter.key-check', 60);
                        if (! $client->verifyKey($key)) {
                            Notification::make()->title('API key không hợp lệ hoặc OpenRouter không phản hồi.')->danger()->send();

                            return;
                        }
                        $settings->seo_openrouter_key = $key;
                    }
                    $settings->seo_openrouter_model = $model;
                    $settings->save();
                    Notification::make()->title('Đã lưu cấu hình OpenRouter')->success()->send();
                }),
            Action::make('testOpenRouter')
                ->label('Kiểm tra API')
                ->color('gray')
                ->visible(fn (): bool => filled(AppSetting::current()->seo_openrouter_model))
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    if (RateLimiter::tooManyAttempts('seo.openrouter.key-check', 5)) {
                        Notification::make()->title('Quá nhiều lần kiểm tra key. Thử lại sau.')->warning()->send();

                        return;
                    }
                    RateLimiter::hit('seo.openrouter.key-check', 60);
                    try {
                        $key = AppSetting::current(fresh: true)->seo_openrouter_key;
                        $ok = filled($key) && app(OpenRouterSeo::class)->verifyKey($key);
                    } catch (Throwable) {
                        $ok = false;
                    }
                    Notification::make()->title($ok ? 'API key hợp lệ; chưa gọi model' : 'Không xác minh được API key')->status($ok ? 'success' : 'danger')->send();
                }),
            Action::make('generateSeoDraft')
                ->label('AI tạo bài nháp')
                ->visible(fn (): bool => filled(AppSetting::current()->seo_openrouter_model))
                ->modalDescription('Mỗi lượt gửi một yêu cầu đến model đã chọn, tối đa 3.000 token đầu ra và có thể phát sinh phí. Không tự xuất bản.')
                ->schema([
                    Select::make('keyword')->label('Từ khóa mục tiêu')->options(fn (): array => app(OpenRouterSeo::class)->keywords())->searchable()->required(),
                    Checkbox::make('confirm_cost')->label('Tôi đồng ý gọi model đã chọn, có thể tiêu credits OpenRouter.')->rule('accepted')->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    if (! in_array($data['confirm_cost'] ?? false, [true, 1, '1'], true)) {
                        return;
                    }
                    try {
                        $article = app(OpenRouterSeo::class)->generate((string) $data['keyword']);
                    } catch (\DomainException $error) {
                        Notification::make()->title($error->getMessage())->danger()->send();

                        return;
                    } catch (Throwable) {
                        Notification::make()->title('Không lưu được bản nháp. Kiểm tra cấu hình.')->danger()->send();

                        return;
                    }
                    Notification::make()->title('Đã tạo bản nháp. Cần kiểm duyệt trước khi xuất bản.')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $article->id]));
                }),
            Action::make('disconnectOpenRouter')
                ->label('Gỡ OpenRouter')
                ->color('danger')
                ->visible(fn (): bool => filled(AppSetting::current()->seo_openrouter_model))
                ->requiresConfirmation()
                ->modalDescription('Xóa API key và model khỏi hệ thống, giữ nguyên các bài nháp.')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    AppSetting::current(fresh: true)->update(['seo_openrouter_key' => null, 'seo_openrouter_model' => null]);
                    Notification::make()->title('Đã gỡ cấu hình OpenRouter')->success()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $seo = app(SeoManager::class);
        $googleReporting = app(GoogleSeoReporting::class);

        return [
            'openRouterModel' => AppSetting::current()->seo_openrouter_model,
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

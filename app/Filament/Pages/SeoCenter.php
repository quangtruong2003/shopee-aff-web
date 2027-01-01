<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Articles\ArticleResource;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Services\AdminAuditLogService;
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
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class SeoCenter extends Page
{
    private const OVERVIEW_INTEGRATION_LABELS = [
        'Thẻ xác minh Google Search Console',
        'Bing Webmaster Tools',
        'GA4',
        'IndexNow',
        'Đồng bộ lịch sử giá',
    ];

    protected string $view = 'filament.pages.seo-center';

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Trung tâm SEO';

    protected static ?string $title = 'Trung tâm SEO';

    /** @var list<string> */
    private const ALLOWED_TABS = ['overview', 'google', 'audit', 'content'];

    #[Url(as: 'tab', except: 'overview', history: true)]
    public string $activeTab = 'overview';

    #[Locked]
    public bool $readyToLoad = false;

    public function mount(): void
    {
        if (! in_array($this->activeTab, self::ALLOWED_TABS, true)) {
            $this->activeTab = 'overview';
        }
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public function loadSeoCenter(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->readyToLoad = true;
    }

    public function getSubheading(): ?string
    {
        return 'Theo dõi chỉ mục, báo cáo GSC/GA4, kiểm toán SEO và nội dung AI.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'SEO & Tăng trưởng',
            $this->getTitle(),
        ];
    }

    public function setTab(string $tab): void
    {
        abort_unless(static::canAccess(), 403);

        if (in_array($tab, self::ALLOWED_TABS, true)) {
            $this->activeTab = $tab;
            $this->readyToLoad = true;
        }
    }

    public function syncGoogleReport(string $source): void
    {
        abort_unless(static::canAccess(), 403);

        if (! in_array($source, ['gsc', 'ga4'], true)) {
            return;
        }

        $this->activeTab = 'google';
        $this->readyToLoad = true;
        $label = $source === 'gsc' ? 'Google Search Console' : 'GA4 Organic Search';
        $throttleKey = 'seo.google-sync.'.$source.':'.auth()->id();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            Notification::make()
                ->title('Thử đồng bộ quá nhiều lần. Vui lòng thử lại sau ít phút.')
                ->warning()
                ->send();

            return;
        }

        RateLimiter::hit($throttleKey, 60);

        $ok = app(GoogleSeoReporting::class)->sync($source);

        Notification::make()
            ->title($ok ? "Đã đồng bộ lại {$label}" : "Đồng bộ {$label} thất bại")
            ->body($ok
                ? 'Dữ liệu báo cáo mới nhất đã được cập nhật.'
                : 'Kiểm tra tệp tài khoản dịch vụ JSON và quyền đọc property trong Cài đặt Đo lường.')
            ->status($ok ? 'success' : 'danger')
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openSeoSettings')
                ->label('Cài đặt SEO & AI')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->color('gray')
                ->url(ManageSettings::getUrl(['section' => 'seo'])),

            Action::make('configureOpenRouter')
                ->label('Cấu hình OpenRouter')
                ->modalHeading('API OpenRouter cho SEO')
                ->modalDescription('Lưu API key được mã hóa và chọn model văn bản. Kiểm tra key không tạo nội dung hay tiêu token.')
                ->fillForm(fn (): array => ['model' => AppSetting::current()->seo_openrouter_model])
                ->schema(fn (): array => [
                    ...(AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : []),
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
                    $storedKey = self::readOpenRouterKey($settings);
                    $oldModel = $settings->seo_openrouter_model;
                    $hadStoredKey = $storedKey !== '';

                    if (! $client->validModel($model) || ! array_key_exists($model, $client->models())) {
                        throw ValidationException::withMessages(['data.model' => 'Model không có trong danh sách hiện tại.']);
                    }
                    if ($key === '' && $storedKey === '') {
                        throw ValidationException::withMessages(['data.api_key' => 'Nhập API key OpenRouter.']);
                    }
                    $keyChanged = false;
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
                        $keyChanged = $key !== $storedKey;
                        $settings->seo_openrouter_key = $key;
                    }
                    $settings->seo_openrouter_model = $model;
                    $settings->save();

                    if ($keyChanged) {
                        Log::notice('admin.secret.saved', ['admin_id' => auth()->id(), 'fields' => ['seo_openrouter_key']]);
                    }

                    app(AdminAuditLogService::class)->record(
                        action: 'integration.openrouter_updated',
                        subject: $settings,
                        oldValues: ['model' => $oldModel, 'configured' => $hadStoredKey],
                        newValues: [
                            'model' => $model,
                            'configured' => $key !== '' || $hadStoredKey,
                            'replaced' => $keyChanged,
                        ],
                        reason: 'Cập nhật cấu hình OpenRouter',
                    );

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
                        $key = self::readOpenRouterKey(AppSetting::current(fresh: true));
                        $ok = $key !== '' && app(OpenRouterSeo::class)->verifyKey($key);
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
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $article->id]), navigate: true);
                }),

            Action::make('disconnectOpenRouter')
                ->label('Gỡ OpenRouter')
                ->color('danger')
                ->visible(fn (): bool => filled(AppSetting::current()->seo_openrouter_model))
                ->requiresConfirmation()
                ->modalDescription('Xóa API key và model khỏi hệ thống, giữ nguyên các bài nháp.')
                ->schema(fn (): array => AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : [])
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    $settings = AppSetting::current(fresh: true);
                    $oldModel = $settings->seo_openrouter_model;
                    $hadStoredKey = self::readOpenRouterKey($settings) !== '';
                    $settings->update(['seo_openrouter_key' => null, 'seo_openrouter_model' => null]);
                    Log::notice('admin.secret.cleared', ['field' => 'seo_openrouter_key', 'admin_id' => auth()->id()]);
                    app(AdminAuditLogService::class)->record(
                        action: 'integration.openrouter_cleared',
                        subject: $settings,
                        oldValues: ['model' => $oldModel, 'configured' => $hadStoredKey],
                        newValues: null,
                        reason: 'Gỡ cấu hình OpenRouter',
                    );
                    Notification::make()->title('Đã gỡ cấu hình OpenRouter')->success()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $tab = in_array($this->activeTab, self::ALLOWED_TABS, true) ? $this->activeTab : 'overview';
        $settings = AppSetting::current();

        $baseData = [
            'readyToLoad' => $this->readyToLoad,
            'openRouterModel' => $settings->seo_openrouter_model,
            'seoSettingsUrl' => ManageSettings::getUrl(['section' => 'seo']),
            'analyticsSettingsUrl' => ManageSettings::getUrl(['section' => 'analytics']),
            'aiSettingsUrl' => ManageSettings::getUrl(['section' => 'ai']),
            'articleIndexUrl' => ArticleResource::getUrl('index'),
            'articleCreateUrl' => ArticleResource::getUrl('create'),
            'urls' => [],
            'healthReport' => null,
            'opportunities' => ['period' => null, 'status' => 'pending', 'rows' => []],
            'priorityKeywords' => [],
            'searchInsights' => ['source' => 'manual', 'data' => null, 'overlaps' => []],
            'editorialQueue' => ['drafts' => collect(), 'review' => collect()],
            'googleReports' => [
                'gsc' => ['status' => 'pending', 'data' => null],
                'ga4' => ['status' => 'pending', 'data' => null],
            ],
            'keywordClusters' => [],
            'keywordCount' => 0,
            'productCandidates' => 0,
            'pendingCandidates' => 0,
            'keywordResearchCount' => 0,
            'productSyncLimit' => 0,
            'productSyncHours' => 0,
            'articles' => 0,
            'drafts' => 0,
            'products' => 0,
            'overrides' => 0,
            'redirects' => 0,
            'integrations' => [],
            'integrationLabels' => self::OVERVIEW_INTEGRATION_LABELS,
        ];

        if (! $this->readyToLoad) {
            return $baseData;
        }

        return match ($tab) {
            'google' => [...$baseData, ...$this->googleTabViewData()],
            'audit' => [...$baseData, ...$this->auditTabViewData($settings)],
            'content' => [...$baseData, ...$this->contentTabViewData()],
            default => [...$baseData, ...$this->overviewTabViewData($settings)],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function overviewTabViewData(AppSetting $settings): array
    {
        $seo = app(SeoManager::class);
        $urls = $seo->sitemapUrls();

        $googleVerification = method_exists($settings, 'effectiveSeoGoogleVerification')
            ? $settings->effectiveSeoGoogleVerification()
            : config('seo.google_verification');
        $bingVerification = method_exists($settings, 'effectiveSeoBingVerification')
            ? $settings->effectiveSeoBingVerification()
            : config('seo.bing_verification');
        $ga4Enabled = method_exists($settings, 'isGa4Enabled')
            ? $settings->isGa4Enabled()
            : (bool) config('seo.ga4_enabled');
        $ga4MeasurementId = method_exists($settings, 'effectiveGa4MeasurementId')
            ? $settings->effectiveGa4MeasurementId()
            : (string) config('seo.ga4_measurement_id');
        $productSyncEnabled = method_exists($settings, 'isSeoProductSyncEnabled')
            ? $settings->isSeoProductSyncEnabled()
            : (bool) config('seo.product_sync_enabled');

        return [
            'urls' => $urls,
            'articles' => Article::query()->publiclyVisible()->count(),
            'drafts' => Article::query()->whereIn('status', ['draft', 'in_review'])->count(),
            'products' => $this->countProductUrls($urls, $seo),
            'overrides' => SeoMetadata::query()->count(),
            'redirects' => SeoRedirect::query()->count(),
            'integrations' => array_combine(self::OVERVIEW_INTEGRATION_LABELS, [
                filled($googleVerification),
                filled($bingVerification),
                $ga4Enabled && preg_match('/^G-[A-Z0-9]{4,20}$/D', (string) $ga4MeasurementId) === 1,
                $seo->indexNowKey() !== null,
                $productSyncEnabled,
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function googleTabViewData(): array
    {
        $googleReporting = app(GoogleSeoReporting::class);

        return [
            'googleReports' => [
                'gsc' => $googleReporting->report('gsc'),
                'ga4' => $googleReporting->report('ga4'),
            ],
            'searchInsights' => app(SeoSearchInsights::class)->report(),
            'opportunities' => app(SeoGrowthPlanner::class)->opportunities(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditTabViewData(AppSetting $settings): array
    {
        $seo = app(SeoManager::class);
        $urls = $seo->sitemapUrls();

        $productSyncLimit = method_exists($settings, 'effectiveSeoProductSyncLimit')
            ? $settings->effectiveSeoProductSyncLimit()
            : max(1, min(10, (int) config('seo.product_sync_limit', 5)));
        $productSyncHours = method_exists($settings, 'effectiveSeoProductSyncIntervalHours')
            ? $settings->effectiveSeoProductSyncIntervalHours()
            : (int) config('seo.product_sync_interval_hours', 6);

        return [
            'urls' => $urls,
            'healthReport' => app(SeoHealthMonitor::class)->report(),
            'products' => $this->countProductUrls($urls, $seo),
            'productCandidates' => ProductSeoSnapshot::query()->count(),
            'pendingCandidates' => DB::table('product_seo_candidates')->count(),
            'productSyncLimit' => $productSyncLimit,
            'productSyncHours' => $productSyncHours,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentTabViewData(): array
    {
        $planner = app(SeoGrowthPlanner::class);
        $keywordClusters = config('seo-keywords', []);

        return [
            'editorialQueue' => $planner->editorialQueue(),
            'priorityKeywords' => $planner->priorityKeywords(),
            'keywordClusters' => $keywordClusters,
            'keywordCount' => collect($keywordClusters)->sum(fn (array $cluster): int => count($cluster['terms'])),
            'keywordResearchCount' => collect($keywordClusters)->sum(fn (array $cluster): int => $cluster['research_count'] ?? 0),
        ];
    }

    /**
     * @param  array<int, string>  $urls
     */
    private function countProductUrls(array $urls, SeoManager $seo): int
    {
        $prefix = $seo->origin().'/lich-su-gia-san-pham/';

        return count(array_filter($urls, fn (string $url): bool => str_starts_with($url, $prefix)));
    }

    private static function readOpenRouterKey(AppSetting $settings): string
    {
        try {
            if (method_exists($settings, 'safeDecrypted')) {
                return trim((string) ($settings->safeDecrypted('seo_openrouter_key') ?? ''));
            }

            return trim((string) ($settings->seo_openrouter_key ?? ''));
        } catch (Throwable) {
            return '';
        }
    }
}

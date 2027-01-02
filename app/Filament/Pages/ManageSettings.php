<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\Settings\Schemas\CommerceSettingsSchema;
use App\Filament\Pages\Settings\Schemas\GrowthSettingsSchema;
use App\Filament\Pages\Settings\Schemas\IntegrationsSettingsSchema;
use App\Filament\Pages\Settings\Schemas\MonetizationSettingsSchema;
use App\Filament\Pages\Settings\Schemas\SecuritySettingsSchema;
use App\Filament\Pages\Settings\Schemas\WebsiteSettingsSchema;
use App\Filament\Support\AdminLoadingRegion;
use App\Models\AppSetting;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\AdminAuditLogService;
use App\Services\OpenRouterSeo;
use App\Services\ShopeeBrowserConversionClient;
use App\Services\TelegramBotService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;
use UnitEnum;

class ManageSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Cài đặt & Hệ thống';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Cài đặt hệ thống';

    protected static ?string $title = 'Cài đặt hệ thống';

    protected static ?string $slug = 'manage-settings';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Start;

    protected string $view = 'filament.pages.manage-settings';

    /**
     * @var array<string, array{label: string, group: string, icon: Heroicon, subheading: string, keywords: string}>
     */
    private const SECTION_META = [
        'general' => [
            'label' => 'Thương hiệu',
            'group' => 'Website & Nội dung',
            'icon' => Heroicon::OutlinedSwatch,
            'subheading' => 'Tên thương hiệu, khẩu hiệu, logo, favicon, màu chủ đạo và thông tin liên hệ công khai.',
            'keywords' => 'thuong hieu brand logo favicon mau sac lien he zalo email cskh',
        ],
        'storefront' => [
            'label' => 'Hiển thị & Trang chủ',
            'group' => 'Website & Nội dung',
            'icon' => Heroicon::OutlinedWindow,
            'subheading' => 'Thanh thông báo đầu trang, tiêu đề trang chủ, chân trang và giới hạn phân trang công khai.',
            'keywords' => 'trang chu hero banner thong bao chan trang footer phan trang pagination deals',
        ],
        'cashback' => [
            'label' => 'Hoàn tiền',
            'group' => 'Hoàn tiền & Rút tiền',
            'icon' => Heroicon::OutlinedArrowsRightLeft,
            'subheading' => 'Tỷ lệ hoàn tiền mặc định, chế độ tự động mở khóa và nhãn Sub ID mặc định.',
            'keywords' => 'hoan tien cashback ty le rate sub2 sub3 tu dong mo khoa',
        ],
        'withdrawals' => [
            'label' => 'Rút tiền',
            'group' => 'Hoàn tiền & Rút tiền',
            'icon' => Heroicon::OutlinedBanknotes,
            'subheading' => 'Hạn mức rút 2 tầng, phí rút, tiền tố mã chuyển khoản VietQR và giới hạn mã OTP.',
            'keywords' => 'rut tien withdrawal han muc phi chuyen khoan vietqr prefix otp cooldown',
        ],
        'shopee' => [
            'label' => 'API Shopee',
            'group' => 'Tích hợp & API',
            'icon' => Heroicon::OutlinedShoppingBag,
            'subheading' => 'Khóa AddLiveTag (chia tải), đồng bộ đơn, link rút gọn s.shopee.vn và Shopee Open API.',
            'keywords' => 'shopee api addlivetag key shortlink open api cache timeout affiliate dong bo don tu dong sync',
        ],
        'telegram' => [
            'label' => 'Telegram',
            'group' => 'Tích hợp & API',
            'icon' => Heroicon::OutlinedPaperAirplane,
            'subheading' => 'Cấu hình Bot Telegram, Webhook, lời chào /start và tùy chọn thông báo tự động.',
            'keywords' => 'telegram bot token webhook polling thong bao',
        ],
        'google' => [
            'label' => 'Google OAuth',
            'group' => 'Tích hợp & API',
            'icon' => Heroicon::OutlinedUserCircle,
            'subheading' => 'Kết nối đăng nhập nhanh và xác minh rút tiền qua tài khoản Google.',
            'keywords' => 'google oauth client id secret redirect dang nhap',
        ],
        'vouchers' => [
            'label' => 'Voucher',
            'group' => 'Tích hợp & API',
            'icon' => Heroicon::OutlinedTicket,
            'subheading' => 'Nguồn dữ liệu kho voucher ACCESSTRADE / AddLiveTag và chu kỳ làm mới.',
            'keywords' => 'voucher ma giam gia accesstrade addlivetag cache',
        ],
        'seo' => [
            'label' => 'SEO & Tìm kiếm',
            'group' => 'SEO, AI & Phân tích',
            'icon' => Heroicon::OutlinedGlobeAlt,
            'subheading' => 'Tên miền canonical, mã xác minh Google/Bing, IndexNow, đồng bộ lịch sử giá và RSS.',
            'keywords' => 'seo sitemap canonical google bing indexnow rss dong bo lich su gia',
        ],
        'analytics' => [
            'label' => 'Đo lường & GA4',
            'group' => 'SEO, AI & Phân tích',
            'icon' => Heroicon::OutlinedChartBarSquare,
            'subheading' => 'Bộ đếm tăng trưởng nội bộ, thẻ Google Analytics 4 và đồng bộ báo cáo GSC / GA4.',
            'keywords' => 'analytics do luong ga4 gsc google search console bo dem noi bo',
        ],
        'ai' => [
            'label' => 'AI Nội dung',
            'group' => 'SEO, AI & Phân tích',
            'icon' => Heroicon::OutlinedSparkles,
            'subheading' => 'Khóa API OpenRouter, model văn bản, hạn mức tạo bài nháp mỗi ngày và chỉ dẫn hệ thống.',
            'keywords' => 'ai openrouter tao bai nhap model prompt token',
        ],
        'security' => [
            'label' => 'Bảo mật & xác minh',
            'group' => 'Bảo mật & Hệ thống',
            'icon' => Heroicon::OutlinedShieldCheck,
            'subheading' => 'Kênh xác minh tài chính thành viên, thời hạn đăng nhập, xác thực thao tác và thông báo Admin.',
            'keywords' => 'bao mat security xac minh otp phien dang nhap step up thong bao admin',
        ],
        'margin_guardrails' => [
            'label' => 'Biên lợi nhuận & Ngân sách',
            'group' => 'Tăng trưởng & Kiếm tiền',
            'icon' => Heroicon::OutlinedShieldExclamation,
            'subheading' => 'Đặt phần hoa hồng giữ lại, giới hạn thưởng và ngân sách khuyến mãi.',
            'keywords' => 'bien loi nhuan margin guardrail tran boost ngan sach khuyen mai budget canh bao',
        ],
        'referral' => [
            'label' => 'Giới thiệu & CTV',
            'group' => 'Tăng trưởng & Kiếm tiền',
            'icon' => Heroicon::OutlinedUsers,
            'subheading' => 'Chính sách giới thiệu, cookie, cửa sổ nhập mã, thưởng kích hoạt, bậc thang 4 hạng CTV và chống gian lận tự động.',
            'keywords' => 'gioi thieu referral affiliate cong tac vien ctv tier hang dong bac vang kim cuong anti fraud',
        ],
        'vip_membership' => [
            'label' => 'Gói VIP & VietQR',
            'group' => 'Tăng trưởng & Kiếm tiền',
            'icon' => Heroicon::OutlinedStar,
            'subheading' => 'Bật/tắt gói VIP, chiết khấu đổi số dư ví sang VIP và tài khoản ngân hàng mã hóa nhận thanh toán VietQR.',
            'keywords' => 'vip membership goi thanh vien vietqr chiet khau doi vi ngan hang nhan tien',
        ],
        'promotions_missions' => [
            'label' => 'Khuyến mãi & Nhiệm vụ',
            'group' => 'Tăng trưởng & Kiếm tiền',
            'icon' => Heroicon::OutlinedGift,
            'subheading' => 'Công tắc Mã khuyến mãi, Flash Sale, Thẻ chia sẻ, ngân sách nhiệm vụ ngày và bảng thưởng chuỗi điểm danh 7 ngày.',
            'keywords' => 'khuyen mai promo code flash sale nhiem vu mission diem danh checkin streak share card',
        ],
    ];

    #[Locked]
    public string $section = 'general';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public ?string $lastReconciledAt = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $telegramStatus = null;

    /** @var array<string, string> */
    #[Locked]
    public array $dataApiKeyChecks = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRoutePath(Panel $panel): string
    {
        return parent::getRoutePath($panel).'/{section?}';
    }

    public static function getNavigationItems(): array
    {
        return [
            NavigationItem::make(static::getNavigationLabel())
                ->key(static::class)
                ->group(static::getNavigationGroup())
                ->icon(static::getNavigationIcon())
                ->sort(static::getNavigationSort())
                ->url(static::getUrl())
                ->extraAttributes(AdminLoadingRegion::referenceAttributes('/admin/manage-settings'), merge: true)
                ->activeWhen(fn (): bool => request()->routeIs(static::getRouteName())),
        ];
    }

    /**
     * @return list<array{label: string, group: string, url: string, icon: Heroicon, keywords: string}>
     */
    public static function paletteEntries(): array
    {
        $entries = [];
        foreach (self::SECTION_META as $section => $meta) {
            $entries[] = [
                'label' => $meta['label'],
                'group' => 'Cài đặt · '.$meta['group'],
                'url' => static::getUrl(['section' => $section]),
                'icon' => $meta['icon'],
                'keywords' => 'cai dat settings cau hinh '.$meta['keywords'],
            ];
        }

        return $entries;
    }

    public function getSubNavigation(): array
    {
        $grouped = [];

        foreach (self::SECTION_META as $section => $meta) {
            $groupLabel = $meta['group'];
            $grouped[$groupLabel] ??= [];
            $item = NavigationItem::make($meta['label'])
                ->icon($meta['icon'])
                ->url(static::getUrl(['section' => $section]))
                ->isActiveWhen(fn (): bool => $this->section === $section);

            if (($region = self::loadingRegionFor($section)) !== null) {
                $item->extraAttributes($region->navigationAttributes(), merge: true);
            }

            $grouped[$groupLabel][] = $item;
        }

        $navigation = [];
        foreach ($grouped as $groupLabel => $items) {
            $navigation[] = NavigationGroup::make($groupLabel)
                ->collapsible(false)
                ->items($items);
        }

        return $navigation;
    }

    public static function loadingRegionFor(string $section): AdminLoadingRegion
    {
        return match ($section) {
            'general' => WebsiteSettingsSchema::generalLoadingRegion(),
            'storefront' => WebsiteSettingsSchema::storefrontLoadingRegion(),
            'cashback' => CommerceSettingsSchema::cashbackLoadingRegion(),
            'withdrawals' => CommerceSettingsSchema::withdrawalsLoadingRegion(),
            'shopee' => IntegrationsSettingsSchema::shopeeLoadingRegion(),
            'telegram' => IntegrationsSettingsSchema::telegramLoadingRegion(),
            'google' => IntegrationsSettingsSchema::googleLoadingRegion(),
            'vouchers' => IntegrationsSettingsSchema::vouchersLoadingRegion(),
            'seo' => GrowthSettingsSchema::seoLoadingRegion(),
            'analytics' => GrowthSettingsSchema::analyticsLoadingRegion(),
            'ai' => GrowthSettingsSchema::aiLoadingRegion(),
            'security' => SecuritySettingsSchema::securityLoadingRegion(),
            'margin_guardrails' => MonetizationSettingsSchema::marginGuardrailsLoadingRegion(),
            'referral' => MonetizationSettingsSchema::referralLoadingRegion(),
            'vip_membership' => MonetizationSettingsSchema::vipMembershipLoadingRegion(),
            'promotions_missions' => MonetizationSettingsSchema::promotionsMissionsLoadingRegion(),
        };
    }

    #[Unexposed]
    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'shopee-system-settings-page'];
    }

    public function getTitle(): string
    {
        return self::SECTION_META[$this->section]['label'] ?? 'Cài đặt hệ thống';
    }

    public function getSubheading(): ?string
    {
        return self::SECTION_META[$this->section]['subheading'] ?? null;
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Cài đặt & Hệ thống',
            static::getUrl() => 'Cài đặt hệ thống',
            $this->getTitle(),
        ];
    }

    public function mount(?string $section = null): void
    {
        $section ??= request()->query('section') ?? 'general';
        abort_unless(is_string($section) && isset(self::SECTION_META[$section]), 404);
        $this->section = $section;

        if (request()->routeIs(static::getRouteName()) && ! request()->route('section') && request()->query('section')) {
            $this->redirect(static::getUrl(['section' => $section]), navigate: true);
        }

        $setting = AppSetting::current(fresh: true);

        $this->lastReconciledAt = $setting->last_reconciled_at?->format('d/m/Y H:i:s');
        $this->fillFormFromSetting($setting);
    }

    protected function getViewData(): array
    {
        return [
            'sectionStatusBanner' => $this->buildSectionStatusBanner(AppSetting::current()),
        ];
    }

    /**
     * @return array{tone: string, title: string, detail?: string, meta?: string, error?: string, compactDetail?: bool}|null
     */
    private function buildSectionStatusBanner(AppSetting $setting): ?array
    {
        return match ($this->section) {
            'shopee' => $this->buildShopeeStatusBanner($setting),
            'telegram' => [
                'tone' => 'neutral',
                'title' => $setting->isTelegramConfigured()
                    ? 'Đã cấu hình Bot Telegram'.($setting->effectiveTelegramBotUsername() ? ' (@'.$setting->effectiveTelegramBotUsername().')' : '')
                    : 'Chưa cấu hình Bot Telegram',
                'detail' => 'Webhook mặc định: '.$setting->effectiveTelegramWebhookUrl(),
            ],
            'google' => [
                'tone' => 'neutral',
                'title' => $setting->isGoogleConfigured() ? 'Đã cấu hình Google OAuth' : 'Google OAuth chưa được kích hoạt',
                'detail' => 'Callback URI: '.$setting->effectiveGoogleRedirectUri(),
            ],
            'vouchers' => [
                'tone' => ($setting->effectiveAccessTradeToken() !== '' || $setting->effectiveAddLiveTagVouchersEnabled()) ? 'success' : 'neutral',
                'title' => 'Trạng thái nguồn kho Voucher',
                'detail' => 'ACCESSTRADE: '.($setting->effectiveAccessTradeToken() !== '' ? 'Đã có token' : 'Chưa cấu hình')
                    .' · AddLiveTag Voucher: '.($setting->effectiveAddLiveTagVouchersEnabled() ? 'Đang bật' : 'Đang tắt'),
            ],
            'ai' => [
                'tone' => 'neutral',
                'title' => $setting->isOpenRouterConfigured()
                    ? 'Đã cấu hình OpenRouter AI · Model: '.$setting->effectiveOpenRouterModel()
                    : 'Chưa cấu hình OpenRouter AI',
                'detail' => 'Giới hạn hiện tại: '.$setting->effectiveOpenRouterDailyLimit().' bài nháp / 24 giờ · tối đa '.number_format($setting->effectiveOpenRouterMaxTokens(), 0, ',', '.').' tokens.',
            ],
            'margin_guardrails' => [
                'tone' => ((int) $setting->default_cashback_rate <= (100 - $setting->effectiveMinPlatformMarginPercent())) ? 'neutral' : 'error',
                'title' => 'Trần chi trả tối đa '.(100 - $setting->effectiveMinPlatformMarginPercent()).'% · Biên lợi nhuận tối thiểu '.$setting->effectiveMinPlatformMarginPercent().'%',
                'detail' => 'Ngân sách khuyến mãi ngày: '.number_format($setting->effectivePromoDailyBudgetVnd(), 0, ',', '.').'đ · Tháng: '.number_format($setting->effectivePromoMonthlyBudgetVnd(), 0, ',', '.').'đ · Cảnh báo sớm khi biên lợi nhuận ròng < '.($setting->effectiveMinPlatformMarginPercent() + $setting->effectiveMarginAlertBufferPercent()).'%.',
            ],
            'referral' => [
                'tone' => $setting->isReferralEnabled() ? 'success' : 'neutral',
                'title' => $setting->isReferralEnabled()
                    ? 'Chương trình Giới thiệu đang bật ('.($setting->effectiveReferralAttributionMode() === 'last_touch' ? 'ưu tiên link nhấn gần nhất' : 'ưu tiên link nhấn đầu tiên').')'
                    : 'Chương trình Giới thiệu đang tạm tắt',
                'detail' => 'Ghi nhớ mã giới thiệu '.$setting->effectiveReferralCookieTtlDays().' ngày · Tạm giữ hoa hồng '.$setting->effectiveReferralHoldDays().' ngày · Chặn trùng số tài khoản: '.($setting->shouldReferralBlockSameBankAccount() ? 'Bật' : 'Tắt').'.',
            ],
            'vip_membership' => (static function () use ($setting): array {
                $vipEnabled = $setting->isVipEnabled();
                $vietQrEnabled = $setting->isVipVietQrEnabled();
                $vietQrConfigured = $setting->isVipVietQrConfigured();
                $vietQrMisconfigured = $vipEnabled && $vietQrEnabled && ! $vietQrConfigured;

                $tone = match (true) {
                    ! $vipEnabled => 'neutral',
                    $vietQrMisconfigured => 'warning',
                    $setting->isVipWalletConversionEnabled() || $vietQrConfigured => 'success',
                    default => 'warning',
                };

                $vietQrLabel = match (true) {
                    ! $vietQrEnabled => 'VietQR đang tắt',
                    $vietQrConfigured => 'VietQR đã cấu hình đầy đủ',
                    default => 'VietQR chưa đủ thông tin ngân hàng',
                };

                return [
                    'tone' => $tone,
                    'title' => $vipEnabled
                        ? "Thành viên VIP đang bật · {$vietQrLabel}"
                        : 'Tính năng thành viên VIP đang tạm tắt',
                    'detail' => $vietQrMisconfigured
                        ? 'Cảnh báo: Chuyển khoản VietQR VIP đang bật nhưng chưa nhập đủ Ngân hàng, Số tài khoản và Tên chủ tài khoản. Hãy hoàn tất bên dưới hoặc tắt thanh toán VietQR.'
                        : 'Đổi số dư ví: '.($setting->isVipWalletConversionEnabled() ? 'Bật (-'.$setting->effectiveVipWalletDiscountPercent().'%)' : 'Tắt').' · Tiền tố chuyển khoản: '.$setting->effectiveVipTransferPrefix().'.',
                ];
            })(),
            'promotions_missions' => [
                'tone' => ($setting->isPromoCodesEnabled() || $setting->isFlashDealsEnabled() || $setting->isMissionsEnabled()) ? 'success' : 'neutral',
                'title' => 'Trạng thái Khuyến mãi & Nhiệm vụ',
                'detail' => 'Mã ưu đãi: '.($setting->isPromoCodesEnabled() ? 'Bật' : 'Tắt')
                    .' · Giờ vàng: '.($setting->isFlashDealsEnabled() ? 'Bật' : 'Tắt')
                    .' · Nhiệm vụ: '.($setting->isMissionsEnabled() ? 'Bật' : 'Tắt')
                    .' · Thẻ chia sẻ: '.($setting->isShareCardsEnabled() ? 'Bật' : 'Tắt')
                    .' · Quỹ nhiệm vụ/ngày: '.number_format($setting->effectiveMissionsDailyBudgetVnd(), 0, ',', '.').'đ.',
            ],
            default => null,
        };
    }

    /**
     * @return array{tone: string, title: string, detail: string, meta: string, compactDetail: bool, error?: string}
     */
    private function buildShopeeStatusBanner(AppSetting $setting): array
    {
        $telemetry = $setting->orderSyncTelemetry();
        $hasLgWorker = app(ShopeeBrowserConversionClient::class)->isAvailable();
        $hasDataApi = $setting->isShopeeDataApiConfigured();
        $hasOpenApi = $setting->isShopeeOpenApiConfigured();
        $canAutoSync = $setting->canAutoSyncShopeeOrders();
        $syncEnabled = $setting->isShopeeOrderSyncEnabled();
        $intervalLabel = $setting->shopeeOrderSyncIntervalLabel();
        $provider = $setting->effectiveShopeeOrderSyncProvider();
        $providerLabel = $setting->shopeeOrderSyncProviderLabel($provider);

        $connectionTitle = match (true) {
            $hasOpenApi && $hasDataApi => 'Đã cấu hình Shopee Open API + AddLiveTag ('.count($setting->effectiveShopeeDataApiKeys()).' key)',
            $hasDataApi => 'Đã cấu hình AddLiveTag ('.count($setting->effectiveShopeeDataApiKeys()).' khóa API)',
            $hasOpenApi => 'Đã cấu hình Shopee Affiliate Open API',
            $hasLgWorker => 'Đã cấu hình LG Shopee Worker cục bộ',
            default => 'Chưa cấu hình khóa API dữ liệu Shopee',
        };

        $autoSyncState = ! $syncEnabled
            ? 'Tự động: Tạm dừng'
            : ($canAutoSync
                ? "Tự động: Bật ({$intervalLabel})"
                : 'Tự động: Thiếu khóa API cho nguồn đã chọn');

        $lastRunAt = $this->formatTelemetryTimestamp($telemetry['last_run_at'] ?? $telemetry['last_conversion_sync_at']);
        $meta = $lastRunAt !== null
            ? "Đồng bộ gần nhất: {$lastRunAt}"
            : 'Chưa chạy đồng bộ tự động';

        $providerReadyText = $canAutoSync ? 'Đã cấu hình' : 'Chưa đủ khóa API';
        $detailParts = [
            "Nguồn: {$providerLabel} ({$providerReadyText})",
            "Quét {$setting->effectiveShopeeOrderSyncLookbackDays()} ngày · Đối soát {$setting->effectiveShopeeOrderSyncReconcileDays()} ngày",
        ];

        $lastStatus = $telemetry['last_status'];
        $lastSummary = $telemetry['last_summary'];
        if ($lastStatus === 'ok') {
            $total = (int) ($lastSummary['total_rows'] ?? 0);
            $inserted = (int) ($lastSummary['inserted_rows'] ?? 0);
            $updated = (int) ($lastSummary['updated_rows'] ?? 0);
            $sourceName = $this->formatSyncSourceLabel($telemetry['last_source']);
            $detailParts[] = "Lần chạy gần nhất thành công ({$sourceName}): {$total} dòng · Mới {$inserted} · Cập nhật {$updated}";
        } elseif ($lastStatus === 'empty') {
            $sourceName = $this->formatSyncSourceLabel($telemetry['last_source']);
            $detailParts[] = "Lần chạy gần nhất thành công ({$sourceName}): 0 đơn mới trong cửa sổ quét";
        } elseif (! $hasDataApi && ! $hasOpenApi) {
            $detailParts[] = 'Dán ít nhất 1 X-API-Key AddLiveTag hoặc App ID/Secret Shopee Open API bên dưới để bật đồng bộ tự động.';
        }

        $tone = match (true) {
            $lastStatus === 'error' => 'error',
            $syncEnabled && $canAutoSync && in_array($lastStatus, ['ok', 'empty'], true) => 'success',
            $hasDataApi || $hasOpenApi => 'neutral',
            default => 'neutral',
        };

        $banner = [
            'tone' => $tone,
            'title' => "{$connectionTitle} · {$autoSyncState}",
            'meta' => $meta,
            'detail' => implode(' · ', $detailParts).'.',
            // Missing credentials and sync failures are immediately actionable,
            // not routine telemetry that can be collapsed.
            'compactDetail' => ($hasDataApi || $hasOpenApi) && (! $syncEnabled || $canAutoSync) && $lastStatus !== 'error',
        ];

        if ($lastStatus === 'error') {
            $errorCode = filled($telemetry['last_error_code']) ? "[{$telemetry['last_error_code']}] " : '';
            $errorText = filled($telemetry['last_error'])
                ? (string) $telemetry['last_error']
                : 'Không thể đồng bộ đơn hàng từ API.';
            $banner['error'] = "Lỗi đồng bộ gần nhất: {$errorCode}{$errorText}";
        }

        return $banner;
    }

    private function formatTelemetryTimestamp(?string $iso): ?string
    {
        if (! is_string($iso) || trim($iso) === '') {
            return null;
        }

        try {
            return Carbon::parse($iso)->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private function formatSyncSourceLabel(?string $source): string
    {
        return match ($source) {
            CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Shopee Worker',
            CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
            CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Shopee Open API',
            default => filled($source) ? (string) $source : 'API Shopee',
        };
    }

    private function secretStatus(string $field): string
    {
        $setting = AppSetting::current();
        $source = $setting->secretSource($field);

        if ($source === null) {
            return '';
        }

        if ($source['db'] === '' && $setting->hasPersistedSecret($field)) {
            return $source['env'] !== ''
                ? 'Không đọc được key đã lưu. Hiện đang dùng key từ .env; có thể xoá key lỗi và nhập lại.'
                : 'Không đọc được key đã lưu. Có thể xoá key lỗi và nhập lại.';
        }

        return $source['db'] !== ''
            ? 'Đã lưu tại admin'
            : ($source['env'] !== '' ? 'Đang dùng key từ .env' : 'Chưa cấu hình');
    }

    private function clearConsequence(string $field): string
    {
        if ($field === 'shopee_data_api_extra_keys') {
            return 'Sau khi xoá, hệ thống chỉ dùng key chính và key trong .env (nếu có).';
        }

        $source = AppSetting::current()->secretSource($field);

        return ($source !== null && $source['env'] !== '')
            ? 'Sau khi xoá, hệ thống sẽ dùng key trong .env.'
            : 'Sau khi xoá, tính năng này sẽ chưa được cấu hình.';
    }

    private function clearSecretAction(string $field): Action
    {
        return Action::make('clear_'.$field)
            ->label('Xoá key đã lưu')
            ->visible(fn (): bool => AppSetting::current()->hasPersistedSecret($field))
            ->color('danger')
            ->icon(Heroicon::OutlinedTrash)
            ->button()
            ->outlined()
            ->size('xs')
            ->requiresConfirmation()
            ->modalHeading('Xoá key đã lưu khỏi admin?')
            ->modalDescription(fn (): string => 'Key trong admin sẽ bị xoá. '.$this->clearConsequence($field))
            ->schema(fn (): array => AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : [])
            ->action(function () use ($field): void {
                abort_unless(static::canAccess(), 403);
                $setting = AppSetting::current(fresh: true);
                if (! $setting->hasPersistedSecret($field)) {
                    Notification::make()->title('Không còn key đã lưu để xoá.')->info()->send();

                    return;
                }
                $setting->forceFill([$field => null])->save();
                $fresh = AppSetting::current(fresh: true);
                $this->fillFormFromSetting($fresh);
                app(AdminAuditLogService::class)->record(
                    action: 'settings.updated',
                    subject: $fresh,
                    oldValues: ['section' => $this->section, $field => '[REDACTED]'],
                    newValues: ['section' => $this->section, $field => null],
                    reason: 'Xóa khóa bí mật đã lưu tại mục '.$this->getTitle(),
                );
                Notification::make()->title('Đã xoá key đã lưu.')->success()->send();
                Log::notice('admin.secret.cleared', ['field' => $field, 'admin_id' => auth()->id()]);
            });
    }

    /**
     * @return list<Action>
     */
    private function clearSecretActions(string $field): array
    {
        return [$this->clearSecretAction($field)];
    }

    private function vipBankAccountStatus(): string
    {
        $setting = AppSetting::current();
        if ($setting->hasVipReceivingBankAccount()) {
            return 'Đã lưu mã hóa tại admin. Để trống khi lưu để giữ nguyên số tài khoản hiện tại.';
        }

        return $setting->hasPersistedVipReceivingBankAccount()
            ? 'Không đọc được số tài khoản đã lưu. Có thể xoá dữ liệu lỗi và nhập lại.'
            : 'Chưa cấu hình số tài khoản ngân hàng nhận thanh toán VIP.';
    }

    /**
     * @return list<Action>
     */
    private function clearVipBankAccountActions(): array
    {
        return [
            Action::make('clear_vip_receiving_bank_account')
                ->label('Xoá STK đã lưu')
                ->visible(fn (): bool => AppSetting::current()->hasPersistedVipReceivingBankAccount())
                ->color('danger')
                ->icon(Heroicon::OutlinedTrash)
                ->button()
                ->outlined()
                ->size('xs')
                ->requiresConfirmation()
                ->modalHeading('Xoá số tài khoản nhận VIP đã lưu?')
                ->modalDescription('Số tài khoản ngân hàng nhận VietQR VIP sẽ bị xoá khỏi cơ sở dữ liệu. Thanh toán VietQR VIP sẽ tạm dừng cho đến khi bạn nhập số tài khoản mới.')
                ->schema(fn (): array => AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : [])
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);

                    $setting = AppSetting::current(fresh: true);
                    $hadAccount = $setting->hasPersistedVipReceivingBankAccount();
                    if (! $hadAccount) {
                        Notification::make()->title('Không còn số tài khoản đã lưu để xoá.')->info()->send();

                        return;
                    }
                    $setting->clearVipReceivingBankAccount();
                    $fresh = AppSetting::current(fresh: true);
                    $this->fillFormFromSetting($fresh);

                    app(AdminAuditLogService::class)->record(
                        action: 'settings.updated',
                        subject: $fresh,
                        oldValues: ['section' => 'vip_membership', 'vip_receiving_bank_account' => $hadAccount ? '[REDACTED]' : null],
                        newValues: ['section' => 'vip_membership', 'vip_receiving_bank_account' => null],
                        reason: 'Xóa số tài khoản ngân hàng nhận thanh toán VIP',
                    );

                    Notification::make()->title('Đã xoá số tài khoản nhận VIP đã lưu.')->success()->send();
                    Log::notice('admin.secret.cleared', ['field' => 'vip_receiving_bank_account', 'admin_id' => auth()->id()]);
                }),
        ];
    }

    private function generateWebhookSecretAction(): Action
    {
        return Action::make('generateWebhookSecret')
            ->label(IntegrationsSettingsSchema::TELEGRAM_WEBHOOK_GENERATE_CONTROL['label'])
            ->icon(Heroicon::OutlinedSparkles)
            ->button()
            ->outlined(IntegrationsSettingsSchema::TELEGRAM_WEBHOOK_GENERATE_CONTROL['keyline'])
            ->size(IntegrationsSettingsSchema::TELEGRAM_WEBHOOK_GENERATE_CONTROL['size'])
            ->requiresConfirmation()
            ->modalHeading('Tạo secret webhook mới?')
            ->modalDescription('Secret cũ sẽ ngừng hoạt động sau khi lưu. Sau khi lưu phải đăng ký lại webhook.')
            ->schema(fn (): array => AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : [])
            ->action(function (): void {
                $this->data['telegram_webhook_secret'] = Str::random(40);
                Notification::make()
                    ->title('Đã tạo Webhook Secret mới')
                    ->body('Bấm "Lưu cài đặt" để lưu và dùng khi đăng ký Webhook.')
                    ->info()
                    ->send();
            });
    }

    private function openRouterTestAction(): Action
    {
        return Action::make('testOpenRouterKey')
            ->label('Kiểm tra key')
            ->icon(Heroicon::OutlinedSignal)
            ->color('gray')
            ->button()
            ->outlined()
            ->size('xs')
            ->tooltip('Kiểm tra key vừa nhập; để trống để kiểm tra key đang dùng. Không lưu cấu hình và không tiêu token.')
            ->action(function (): void {
                abort_unless(static::canAccess(), 403);

                $formKey = trim((string) ($this->data['seo_openrouter_key'] ?? ''));
                $key = $formKey !== '' ? $formKey : AppSetting::current(fresh: true)->effectiveOpenRouterKey();

                if ($key === '') {
                    Notification::make()->title('Nhập OpenRouter API key trước khi kiểm tra.')->warning()->send();

                    return;
                }

                if (RateLimiter::tooManyAttempts('seo.openrouter.key-check', 5)) {
                    Notification::make()->title('Quá nhiều lần kiểm tra key. Vui lòng thử lại sau.')->warning()->send();

                    return;
                }
                RateLimiter::hit('seo.openrouter.key-check', 60);

                try {
                    $ok = app(OpenRouterSeo::class)->verifyKey($key);
                } catch (Throwable) {
                    $ok = false;
                }

                Notification::make()
                    ->title($ok ? 'API key OpenRouter hợp lệ' : 'API key OpenRouter không hợp lệ hoặc không phản hồi')
                    ->status($ok ? 'success' : 'danger')
                    ->send();
            });
    }

    public function resetSectionDefaultsAction(): Action
    {
        return Action::make('resetSectionDefaults')
            ->modalHeading('Khôi phục mặc định mục này?')
            ->modalDescription('Tất cả thông số thông thường trong mục "'.$this->getTitle().'" sẽ trở về giá trị mặc định. Các khóa API / secret đã lưu mã hóa sẽ KHÔNG bị xóa.')
            ->modalSubmitActionLabel('Khôi phục mặc định')
            ->color('warning')
            ->requiresConfirmation()
            ->schema(fn (): array => AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()] : [])
            ->action(function (): void {
                abort_unless(static::canAccess(), 403);

                $setting = AppSetting::current(fresh: true);
                $before = $this->auditSnapshotForSection($setting, $this->section);
                $setting->resetSectionToDefaults($this->section);
                $fresh = AppSetting::current(fresh: true);
                $after = $this->auditSnapshotForSection($fresh, $this->section);
                [$oldDiff, $newDiff] = $this->diffAuditSnapshots($before, $after);

                app(AdminAuditLogService::class)->record(
                    action: 'settings.reset',
                    subject: $fresh,
                    oldValues: ['section' => $this->section, ...$oldDiff],
                    newValues: ['section' => $this->section, ...$newDiff],
                    reason: 'Khôi phục mặc định mục '.$this->getTitle(),
                );

                $this->fillFormFromSetting($fresh);
                $this->dispatch('settings-saved');

                Notification::make()
                    ->title('Đã khôi phục mặc định mục '.$this->getTitle())
                    ->body('Các khóa bí mật đã lưu vẫn được giữ nguyên.')
                    ->success()
                    ->send();
            });
    }

    public function confirmSettingsAction(): Action
    {
        return Action::make('confirmSettings')
            ->modalHeading(fn (array $arguments): string => match ($arguments['operation'] ?? '') {
                'deleteTelegramWebhook' => 'Xóa Webhook Telegram',
                'registerTelegramWebhook' => 'Đăng ký Webhook Telegram',
                default => 'Xác nhận thao tác quản trị',
            })
            ->modalDescription(function (array $arguments): string {
                $operation = $arguments['operation'] ?? '';
                $description = 'Áp dụng các thay đổi trên trang cài đặt này.';

                return $this->settingsPasswordRequired($operation)
                    ? $description.' Xác minh mật khẩu quản trị để tiếp tục.'
                    : $description;
            })
            ->modalSubmitActionLabel('Xác nhận')
            ->requiresConfirmation()
            ->schema(fn (array $arguments): array => $this->settingsPasswordRequired($arguments['operation'] ?? '')
                ? [AdminStepUp::passwordField()->dehydrated(true)] : [])
            ->action(function (array $data, array $arguments): void {
                $operation = $arguments['operation'] ?? '';
                abort_unless($operation === 'save'
                    || ($this->section === 'telegram' && in_array($operation, [
                        'testTelegramBot', 'syncTelegramCommands', 'registerTelegramWebhook', 'checkTelegramWebhook', 'deleteTelegramWebhook',
                    ], true)), 403);
                $this->data['confirmation_password'] = $data['confirmation_password'] ?? null;
                try {
                    if ($operation !== 'save') {
                        $this->authorizeSettingsOperation($operation);
                    }
                    $this->{$operation}();
                } finally {
                    $this->data['confirmation_password'] = null;
                }
            });
    }

    private function settingsPasswordRequired(string $operation): bool
    {
        return AppSetting::current()->operationalReauthRequired();
    }

    private function authorizeSettingsOperation(string $operation): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->is_admin, 403);
        if (! $this->settingsPasswordRequired($operation)) {
            return;
        }

        $ip = (string) request()->ip();
        AdminStepUp::assertNotThrottled($user, $ip);
        $validation = Validator::make(['data' => $this->data ?? []], [
            'data.confirmation_password' => ['bail', 'required', 'string', 'max:4096', 'current_password:admin'],
        ], attributes: ['data.confirmation_password' => 'mật khẩu quản trị hiện tại']);
        if ($validation->fails()) {
            if (filled($this->data['confirmation_password'] ?? null)) {
                AdminStepUp::recordFailure($user, $ip);
            }
        }
        $validation->validate();
    }

    public function form(Schema $schema): Schema
    {
        $defaultWebhookUrl = rtrim((string) config('app.url', ''), '/').'/api/telegram/webhook';
        $defaultGoogleCallback = rtrim((string) config('app.url', ''), '/').'/auth/google/callback';

        $components = match ($this->section) {
            'general' => WebsiteSettingsSchema::general(),
            'storefront' => WebsiteSettingsSchema::storefront(),
            'cashback' => CommerceSettingsSchema::cashback(),
            'withdrawals' => CommerceSettingsSchema::withdrawals(),
            'shopee' => IntegrationsSettingsSchema::shopee(
                secretStatus: $this->secretStatus(...),
                clearSecretActions: $this->clearSecretActions(...),
                dataKeyTestAction: $this->dataKeyTestAction(...),
                dataKeyCheckText: $this->dataKeyCheckText(...),
            ),
            'telegram' => IntegrationsSettingsSchema::telegram(
                defaultWebhookUrl: $defaultWebhookUrl,
                secretStatus: $this->secretStatus(...),
                clearSecretAction: $this->clearSecretAction(...),
                generateWebhookSecretAction: $this->generateWebhookSecretAction(...),
            ),
            'google' => IntegrationsSettingsSchema::google(
                defaultGoogleCallback: $defaultGoogleCallback,
                secretStatus: $this->secretStatus(...),
                clearSecretActions: $this->clearSecretActions(...),
            ),
            'vouchers' => IntegrationsSettingsSchema::vouchers(
                secretStatus: $this->secretStatus(...),
                clearSecretActions: $this->clearSecretActions(...),
            ),
            'seo' => GrowthSettingsSchema::seo(),
            'analytics' => GrowthSettingsSchema::analytics(),
            'ai' => GrowthSettingsSchema::ai(
                secretStatus: $this->secretStatus(...),
                clearSecretActions: $this->clearSecretActions(...),
                openRouterTestAction: $this->openRouterTestAction(...),
            ),
            'security' => SecuritySettingsSchema::security(),
            'margin_guardrails' => MonetizationSettingsSchema::marginGuardrails(),
            'referral' => MonetizationSettingsSchema::referral(),
            'vip_membership' => MonetizationSettingsSchema::vipMembership(
                vipBankAccountStatus: $this->vipBankAccountStatus(...),
                clearVipBankAccountActions: $this->clearVipBankAccountActions(...),
            ),
            'promotions_missions' => MonetizationSettingsSchema::promotionsMissions(),
        };

        return $schema
            ->components($components)
            ->statePath('data');
    }

    /**
     * Optional, non-sensitive text fields have the same empty visual state for null and ''.
     *
     * @return list<string>
     */
    public function getNullableTextFields(): array
    {
        $sectionFields = AppSetting::sectionFields($this->section);
        $secretFields = AppSetting::secretAttributes();
        $fields = [];

        foreach ($this->form->getFlatFields() as $field) {
            if (! ($field instanceof TextInput || $field instanceof Textarea) || $field->isRequired()) {
                continue;
            }

            if ($field instanceof TextInput && ($field->isNumeric() || ! in_array($field->getType(), ['text', 'email', 'url', 'tel'], true))) {
                continue;
            }

            $name = $field->getName();
            if (! in_array($name, $sectionFields, true)
                || in_array($name, $secretFields, true)
                || Str::contains($name, ['password', 'secret', 'token', 'key', 'bank'])) {
                continue;
            }

            $fields[] = $name;
        }

        return $fields;
    }

    /**
     * Singleton secrets are blank in the form; either null or '' keeps the stored key.
     * Keep the narrower list separate from ordinary optional text and encrypted arrays.
     *
     * @return list<string>
     */
    public function getBlankKeepSecretFields(): array
    {
        return array_values(array_intersect(
            AppSetting::singletonSecretAttributes(),
            AppSetting::sectionFields($this->section),
        ));
    }

    private function dataKeyTestAction(): Action
    {
        return Action::make('testDataKey')
            ->label('Kiểm tra key')
            ->icon(Heroicon::OutlinedSignal)
            ->color('gray')
            ->button()
            ->outlined()
            ->size('xs')
            ->tooltip(fn (Action $action): string => $action->getSchemaComponent()?->getName() === 'shopee_data_api_key'
                ? 'Kiểm tra key vừa nhập; để trống để kiểm tra key đang dùng. Không lưu cấu hình.'
                : 'Kiểm tra riêng key vừa nhập, không lưu cấu hình.')
            ->action(function (Action $action): void {
                $component = $action->getSchemaComponent();

                if (! $component instanceof TextInput) {
                    return;
                }

                $key = trim((string) $component->getState());
                if ($key === '' && $component->getName() === 'shopee_data_api_key') {
                    // Stored secrets never enter form state; fall back to the effective saved key server-side.
                    $key = AppSetting::current(fresh: true)->effectiveShopeeDataApiKey();
                }

                $this->checkDataKey($key);
            });
    }

    private function dataKeyCheckText(string $key, string $fallback, bool $useSavedKeyWhenBlank = false): string
    {
        if ($useSavedKeyWhenBlank && trim($key) === '') {
            $key = AppSetting::current()->effectiveShopeeDataApiKey();
        }

        return $this->dataApiKeyChecks[$this->dataKeyCheckId($key)] ?? $fallback;
    }

    private function dataKeyCheckId(string $key): string
    {
        $saved = AppSetting::current();

        return hash('sha256', trim($key)."\0".trim($saved->effectiveShopeeDataApiUrl())."\0".(string) ($this->data['shopee_data_api_base_rate'] ?? '')."\0".(string) ($this->data['shopee_data_api_cap_vnd'] ?? ''));
    }

    private function checkDataKey(string $key): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        $key = trim($key);
        if ($key === '' || strlen($key) > 255 || ! preg_match('/\A[!-~]+\z/', $key)) {
            Notification::make()->title('Nhập API key hợp lệ trước khi kiểm tra.')->warning()->send();

            return;
        }

        $saved = AppSetting::current(fresh: true);
        $url = $saved->effectiveShopeeDataApiUrl();

        if (! str_starts_with(strtolower(trim($url)), 'https://')) {
            Notification::make()->title('URL API phải dùng https để kiểm tra key.')->warning()->send();

            return;
        }

        $throttleKey = 'addlivetag-probe:'.auth()->id();
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            Notification::make()->title('Kiểm tra key quá nhiều lần. Vui lòng thử lại sau.')->warning()->send();

            return;
        }
        RateLimiter::hit($throttleKey, 60);

        $settings = new AppSetting([
            'shopee_data_api_url' => $url,
            'shopee_data_api_base_rate' => $saved->shopee_data_api_base_rate,
            'shopee_data_api_cap_vnd' => $saved->shopee_data_api_cap_vnd,
        ]);

        $started = hrtime(true);
        $result = app(AddLiveTagClient::class)->getProductData($saved->effectiveShopeeProbeItemId(), $settings, onlyApiKey: $key);
        $elapsed = (int) round((hrtime(true) - $started) / 1_000_000);
        $status = $result['http_status'] ?? null;
        $message = $result['ok'] ? 'Kết nối thành công' : match ($status) {
            401, 403 => 'Key không hợp lệ hoặc thiếu quyền',
            429 => 'Đã chạm giới hạn API',
            200 => 'API phản hồi nhưng dữ liệu không hợp lệ',
            null => 'Không kết nối được API',
            default => 'API trả về lỗi',
        };
        $detail = $message.($status !== null ? " · HTTP {$status}" : '')." · {$elapsed} ms · ".now()->format('H:i:s d/m/Y');
        $this->dataApiKeyChecks = array_slice([...$this->dataApiKeyChecks, $this->dataKeyCheckId($key) => $detail], -20, preserve_keys: true);

        $notification = Notification::make()->title($message)->body($detail);
        if ($result['ok']) {
            $notification->success();
        } elseif ($status === 429) {
            $notification->warning();
        } else {
            $notification->danger();
        }
        $notification->send();
    }

    public function requestSave(): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->settingsPayload(shouldCallHooksBefore: false);
        try {
            AppSetting::currentForValidation()->assertSectionPayloadValid($this->section, $state);
        } catch (ValidationException $exception) {
            $this->reportSettingsDomainValidation($exception);

            throw $exception;
        }
        $this->mountAction('confirmSettings', ['operation' => 'save']);
    }

    private function reportSettingsDomainValidation(ValidationException $exception, bool $closeConfirmation = false): void
    {
        if ($closeConfirmation && $this->getMountedAction()?->getName() === 'confirmSettings') {
            $this->unmountAction(cancelParentActions: false);
        }

        $this->onValidationError($exception);
        $this->dispatch('form-validation-error', livewireId: $this->getId());
        $this->dispatch('settings-domain-validation-error', livewireId: $this->getId());
    }

    public function save(): void
    {
        try {
            $this->authorizeSettingsOperation('save');
            $setting = $this->persistSettings();
        } finally {
            $this->data['confirmation_password'] = null;
        }
        $this->fillFormFromSetting($setting);
        $this->dispatch('settings-saved');

        Notification::make()
            ->title('Đã lưu '.$this->getTitle())
            ->success()
            ->send();
    }

    private function testTelegramBot(): void
    {
        $botService = app(TelegramBotService::class);
        $formToken = trim((string) ($this->data['telegram_bot_token'] ?? ''));
        $token = $formToken !== '' ? $formToken : $botService->botToken();

        if ($token === '') {
            Notification::make()
                ->title('Chưa nhập Telegram Bot Token')
                ->body('Hãy dán Bot Token từ @BotFather vào ô Telegram Bot Token rồi thử lại.')
                ->warning()
                ->send();

            return;
        }

        try {
            $res = $botService->getMe($token);
        } catch (Throwable $e) {
            report(new \RuntimeException(str_replace($token, '***', $e->getMessage())));
            Notification::make()
                ->title('Không kết nối được Telegram API')
                ->body('Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (empty($res['ok']) || ! is_array($res['result'] ?? null)) {
            Notification::make()
                ->title('Bot Token không hợp lệ')
                ->body((string) ($res['description'] ?? 'Telegram API từ chối token này.'))
                ->danger()
                ->send();

            return;
        }

        $bot = $res['result'];
        $username = ltrim(trim((string) ($bot['username'] ?? '')), '@');
        $firstName = trim((string) ($bot['first_name'] ?? 'Telegram Bot'));

        if ($username !== '') {
            $this->data['telegram_bot_username'] = $username;
        }

        $this->telegramStatus = [
            'ok' => true,
            'bot_name' => $firstName,
            'bot_username' => $username !== '' ? '@'.$username : null,
            'bot_id' => $bot['id'] ?? null,
            'checked_at' => now()->format('H:i:s d/m/Y'),
        ];

        Notification::make()
            ->title("Kết nối thành công: {$firstName}")
            ->body($username !== '' ? "Đã điền Username @{$username} vào biểu mẫu (chưa lưu)." : 'Bot hoạt động bình thường.')
            ->success()
            ->send();
    }

    private function syncTelegramCommands(): void
    {
        $botService = app(TelegramBotService::class);

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa cấu hình Telegram Bot Token')
                ->warning()
                ->send();

            return;
        }

        try {
            $res = $botService->setMyCommands();
        } catch (Throwable $e) {
            report(new \RuntimeException(str_replace((string) $botService->botToken(), '***', $e->getMessage())));
            Notification::make()
                ->title('Lỗi đồng bộ Menu lệnh')
                ->body('Không kết nối được Telegram API. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (! empty($res['ok'])) {
            Notification::make()
                ->title('Đã đồng bộ Menu lệnh Telegram')
                ->body('Khách hàng đã có thể bấm nút Menu (/) để chọn nhanh /start, /deal, /gia, /vi, /don, /rut, /web, /myid.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Đồng bộ Menu lệnh thất bại')
            ->body((string) ($res['description'] ?? 'Lỗi không xác định từ Telegram API.'))
            ->danger()
            ->send();
    }

    private function registerTelegramWebhook(): void
    {
        $setting = AppSetting::current(fresh: true);
        $botService = app(TelegramBotService::class);

        $formToken = trim((string) ($this->data['telegram_bot_token'] ?? ''));
        $formSecret = trim((string) ($this->data['telegram_webhook_secret'] ?? ''));
        $savedToken = $setting->effectiveTelegramBotToken();
        $savedSecret = $setting->effectiveTelegramWebhookSecret();

        if (($formToken !== '' && ! hash_equals($savedToken, $formToken))
            || ($formSecret !== '' && ! hash_equals($savedSecret, $formSecret))
            || $savedSecret === '') {
            Notification::make()
                ->title('Lưu cấu hình trước khi đăng ký webhook.')
                ->danger()
                ->send();

            return;
        }

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa cấu hình Telegram Bot Token')
                ->warning()
                ->send();

            return;
        }

        $secret = $savedSecret;
        $webhookUrl = $setting->effectiveTelegramWebhookUrl();
        $host = strtolower((string) parse_url($webhookUrl, PHP_URL_HOST));

        if ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test') || str_ends_with($host, '.local')) {
            Notification::make()
                ->title('Domain local không dùng trực tiếp Webhook được')
                ->body("URL {$webhookUrl} chỉ truy cập được trên máy bạn. Trên Herd local hãy chạy lệnh `php artisan telegram:poll --drop-webhook` hoặc dán URL HTTPS công khai (VPS / Cloudflare Tunnel / herd share) vào ô URL Webhook.")
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        try {
            $res = $botService->setWebhook(url: $webhookUrl, secretToken: $secret, token: $botService->botToken());
        } catch (Throwable $e) {
            report(new \RuntimeException(str_replace((string) $botService->botToken(), '***', $e->getMessage())));
            Notification::make()
                ->title('Lỗi đăng ký Webhook')
                ->body('Không kết nối được Telegram API. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (! empty($res['ok'])) {
            $this->telegramStatus = [
                'ok' => true,
                'webhook_url' => $webhookUrl,
                'pending_update_count' => 0,
                'last_error_message' => null,
                'checked_at' => now()->format('H:i:s d/m/Y'),
            ];

            Notification::make()
                ->title('Đăng ký Webhook Telegram thành công')
                ->body("Webhook đang trỏ tới: {$webhookUrl} (đã bật xác thực Secret Token).")
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Đăng ký Webhook thất bại')
            ->body((string) ($res['description'] ?? 'Telegram từ chối đăng ký Webhook.'))
            ->danger()
            ->send();
    }

    private function checkTelegramWebhook(): void
    {
        $botService = app(TelegramBotService::class);

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa cấu hình Telegram Bot Token')
                ->warning()
                ->send();

            return;
        }

        try {
            $res = $botService->getWebhookInfo();
        } catch (Throwable $e) {
            report(new \RuntimeException(str_replace((string) $botService->botToken(), '***', $e->getMessage())));
            Notification::make()
                ->title('Không kiểm tra được Webhook')
                ->body('Không kết nối được Telegram API. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (empty($res['ok']) || ! is_array($res['result'] ?? null)) {
            Notification::make()
                ->title('Lỗi đọc trạng thái Webhook')
                ->body((string) ($res['description'] ?? 'Telegram API trả về lỗi.'))
                ->danger()
                ->send();

            return;
        }

        $info = $res['result'];
        $url = trim((string) ($info['url'] ?? ''));

        $this->telegramStatus = [
            'ok' => true,
            'webhook_url' => $url !== '' ? $url : '(Chưa gắn Webhook — sẵn sàng chạy php artisan telegram:poll)',
            'pending_update_count' => (int) ($info['pending_update_count'] ?? 0),
            'last_error_message' => $info['last_error_message'] ?? null,
            'checked_at' => now()->format('H:i:s d/m/Y'),
        ];

        Notification::make()
            ->title($url !== '' ? 'Webhook đang hoạt động' : 'Đang ở chế độ không Webhook (Polling)')
            ->body($url !== '' ? "URL: {$url}" : 'Bạn có thể chạy `php artisan telegram:poll` để nhận tin nhắn trên local Herd.')
            ->info()
            ->send();
    }

    private function deleteTelegramWebhook(): void
    {
        $botService = app(TelegramBotService::class);

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa cấu hình Telegram Bot Token')
                ->warning()
                ->send();

            return;
        }

        try {
            $res = $botService->deleteWebhook(false);
        } catch (Throwable $e) {
            report(new \RuntimeException(str_replace((string) $botService->botToken(), '***', $e->getMessage())));
            Notification::make()
                ->title('Lỗi xóa Webhook')
                ->body('Không kết nối được Telegram API. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (! empty($res['ok'])) {
            $this->telegramStatus = [
                'ok' => true,
                'webhook_url' => '(Đã xóa — sẵn sàng chạy php artisan telegram:poll)',
                'pending_update_count' => 0,
                'last_error_message' => null,
                'checked_at' => now()->format('H:i:s d/m/Y'),
            ];

            Notification::make()
                ->title('Đã xóa Webhook Telegram')
                ->body('Bạn có thể chạy `php artisan telegram:poll` để test bot ngay trên máy local.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Không thể xóa Webhook')
            ->body((string) ($res['description'] ?? 'Lỗi không xác định.'))
            ->danger()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        if ($this->section !== 'telegram') {
            return [];
        }

        return [
            Action::make('sendTestTelegram')
                ->label(IntegrationsSettingsSchema::TELEGRAM_HEADER_ACTION_LABEL)
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->requiresConfirmation()
                ->schema(fn (): array => [
                    ...(AppSetting::current()->operationalReauthRequired() ? [AdminStepUp::passwordField()->dehydrated(true)] : []),
                    TextInput::make('chat_id')
                        ->label('Telegram Chat ID nhận tin test')
                        ->helperText('Nhắn /myid cho bot của bạn để lấy số Telegram ID (hoặc tự điền nếu tài khoản Admin đã liên kết Telegram).')
                        ->default(fn () => auth()->user()?->telegram_id ? (string) auth()->user()->telegram_id : null)
                        ->required()
                        ->regex('/^-?\d+$/'),
                ])
                ->action(function (array $data): void {
                    /** @var User $user */
                    $user = auth()->user();
                    abort_unless($user instanceof User && $user->is_admin, 403);
                    if (AppSetting::current()->operationalReauthRequired()) {
                        AdminStepUp::assertNotThrottled($user, (string) request()->ip());
                    }

                    $setting = AppSetting::current(fresh: true);
                    $botService = app(TelegramBotService::class);
                    $formToken = trim((string) ($this->data['telegram_bot_token'] ?? ''));
                    $token = $formToken !== '' ? $formToken : $botService->botToken();

                    if ($token === '') {
                        Notification::make()
                            ->title('Chưa có Telegram Bot Token')
                            ->warning()
                            ->send();

                        return;
                    }

                    try {
                        $res = $botService->sendMessage(
                            chatId: $data['chat_id'],
                            text: "✅ <b>Kết nối Bot Telegram thành công!</b>\n\n"
                            ."• Hệ thống: <b>{$setting->brand_name}</b>\n"
                            .'• Thời gian: <code>'.now()->format('H:i:s d/m/Y').'</code>',
                            token: $token,
                        );
                    } catch (Throwable $e) {
                        report(new \RuntimeException(str_replace($token, '***', $e->getMessage())));
                        Notification::make()
                            ->title('Gửi tin nhắn test thất bại')
                            ->body('Không kết nối được Telegram API. Vui lòng thử lại sau.')
                            ->danger()
                            ->send();

                        return;
                    }

                    if (! empty($res['ok'])) {
                        Notification::make()
                            ->title('Đã gửi tin nhắn test thành công')
                            ->body("Hãy kiểm tra tin nhắn Telegram tại Chat ID {$data['chat_id']}.")
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Gửi tin nhắn test thất bại')
                            ->body((string) ($res['description'] ?? 'Hãy đảm bảo bạn đã bấm /start với bot trước khi gửi test.'))
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(bool $shouldCallHooksBefore = true): array
    {
        $state = array_intersect_key($this->form->getState(shouldCallHooksBefore: $shouldCallHooksBefore), array_flip(AppSetting::sectionFields($this->section)));

        if ($this->section === 'promotions_missions' && is_array($state['checkin_streak_rewards'] ?? null)) {
            $state['checkin_streak_rewards'] = $this->normalizeCheckinStreakFormInput($state['checkin_streak_rewards']);
        }

        return $state;
    }

    private function persistSettings(): AppSetting
    {
        try {
            $state = $this->settingsPayload();
        } finally {
            $this->data['confirmation_password'] = null;
        }

        $setting = AppSetting::current(fresh: true);
        $before = $this->auditSnapshotForSection($setting, $this->section);
        try {
            $result = $setting->applySectionPayload($this->section, $state);
        } catch (ValidationException $exception) {
            // A concurrent domain constraint changed after preflight. This is not a password error:
            // end the confirmation modal and return the unchanged draft to its invalid field.
            $this->reportSettingsDomainValidation($exception, closeConfirmation: true);

            throw $exception;
        }
        $fresh = AppSetting::current(fresh: true);
        $after = $this->auditSnapshotForSection($fresh, $this->section);
        [$oldDiff, $newDiff] = $this->diffAuditSnapshots($before, $after, $result['saved_secrets']);

        app(AdminAuditLogService::class)->record(
            action: 'settings.updated',
            subject: $fresh,
            oldValues: ['section' => $this->section, ...$oldDiff],
            newValues: ['section' => $this->section, ...$newDiff],
            reason: 'Cập nhật mục '.$this->getTitle(),
        );

        if ($result['saved_secrets'] !== []) {
            Log::notice('admin.secret.saved', ['admin_id' => auth()->id(), 'fields' => $result['saved_secrets']]);
        }

        return $fresh;
    }

    private function fillFormFromSetting(AppSetting $setting): void
    {
        // Stored secrets never enter Livewire state; blank submission preserves stored ciphertext.
        $data = $setting->formStateForSection($this->section);

        if ($this->section === 'promotions_missions' && is_array($data['checkin_streak_rewards'] ?? null)) {
            $rewards = array_values($data['checkin_streak_rewards']);
            $mapped = [];
            for ($day = 1; $day <= 7; $day++) {
                $mapped["day_{$day}"] = (int) ($rewards[$day - 1] ?? AppSetting::DEFAULT_CHECKIN_STREAK_REWARDS[$day - 1]);
            }
            $data['checkin_streak_rewards'] = $mapped;
        }

        $this->form->fill($data);
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return list<mixed>
     */
    private function normalizeCheckinStreakFormInput(array $raw): array
    {
        if (array_key_exists('day_1', $raw)) {
            $ordered = [];
            for ($day = 1; $day <= 7; $day++) {
                $ordered[] = $raw["day_{$day}"] ?? null;
            }

            return $ordered;
        }

        return array_values($raw);
    }

    /**
     * Builds a secret-safe snapshot of a settings section for immutable audit diffing.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshotForSection(AppSetting $setting, string $section): array
    {
        $state = $setting->formStateForSection($section);
        $secretFields = [...AppSetting::secretAttributes(), 'vip_receiving_bank_account'];

        foreach ($secretFields as $secretField) {
            if (! array_key_exists($secretField, $state)) {
                continue;
            }

            if ($secretField === 'shopee_data_api_extra_keys') {
                $state[$secretField] = ['configured_count' => count($setting->safeDecryptedArray('shopee_data_api_extra_keys'))];
            } elseif ($secretField === 'vip_receiving_bank_account') {
                $state[$secretField] = $setting->hasVipReceivingBankAccount() ? '[CONFIGURED]' : null;
            } else {
                $state[$secretField] = $setting->safeDecrypted($secretField) !== null ? '[CONFIGURED]' : null;
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $savedSecrets
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function diffAuditSnapshots(array $before, array $after, array $savedSecrets = []): array
    {
        $oldDiff = [];
        $newDiff = [];
        $keys = array_unique([...array_keys($before), ...array_keys($after), ...$savedSecrets]);

        foreach ($keys as $key) {
            if (in_array($key, $savedSecrets, true)) {
                $oldDiff[$key] = $before[$key] ?? null;
                $newDiff[$key] = '[UPDATED]';

                continue;
            }

            $oldVal = $before[$key] ?? null;
            $newVal = $after[$key] ?? null;

            if ($oldVal !== $newVal) {
                $oldDiff[$key] = $oldVal;
                $newDiff[$key] = $newVal;
            }
        }

        return [$oldDiff, $newDiff];
    }
}

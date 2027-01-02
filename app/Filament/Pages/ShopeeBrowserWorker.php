<?php

namespace App\Filament\Pages;

use App\Exceptions\ShopeeLinkException;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminRegionNode;
use App\Filament\Support\AdminTableLayout;
use App\Http\Controllers\ShopeeWorkerPairController;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Services\AddLiveTagClient;
use App\Services\ManualShortlinkService;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeBrowserShortlinkClient;
use App\Services\ShopeePortalShortlinkClient;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use UnitEnum;

class ShopeeBrowserWorker extends Page
{
    protected string $view = 'filament.pages.shopee-browser-worker';

    protected static string|UnitEnum|null $navigationGroup = 'Shopee';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Shopee Browser Worker';

    protected static ?string $title = 'Shopee Browser Worker';

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => self::loadingRegion(),
        );
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminLoadingRegion::schema('edit', [
            AdminRegionNode::grid(
                columns: ['default' => 1],
                variant: 'schema-root',
                children: [
                    AdminRegionNode::section(
                        heading: 'Phiên Shopee',
                        description: null,
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::field('input', 'Trạng thái kết nối Shopee', helper: 'Cookie phiên và tài khoản Affiliate đang hoạt động.'),
                            AdminRegionNode::field('input', 'Tài khoản tạo link', helper: 'Phiên đã được xác minh. Chỉ kiểm tra lại khi cần.'),
                        ],
                    ),
                    AdminRegionNode::section(
                        heading: 'Chế độ link rút gọn VPS 24/7 (không cần Browser Worker)',
                        description: 'Hệ thống tự động tạo link nội bộ /go/{code} chuyển hướng 302 trực tiếp tới s.shopee.vn/an_redir.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::field('input', 'Bước dự phòng 24/7', helper: 'Trạng thái cấu hình dự phòng không xác nhận phiên Shopee đang hoạt động.'),
                        ],
                    ),
                    AdminRegionNode::section(
                        heading: 'Thứ tự ưu tiên & Fallback tạo link rút gọn',
                        description: 'Sắp xếp thứ tự và bật/tắt từng nguồn tạo link cho Shopee Việt Nam. Hệ thống thử từ trên xuống dưới và dừng ở nguồn đầu tiên thành công.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::entry('panel', 'Danh sách thứ tự ưu tiên fallback'),
                        ],
                    ),
                ],
            ),
        ]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Shopee',
            $this->getTitle(),
        ];
    }

    #[Locked]
    public ?string $launchUrl = null;

    #[Locked]
    public string $connectionStatus = 'offline';

    #[Locked]
    public ?string $diagnosticLink = null;

    public string $portalCookieInput = '';

    #[Locked]
    public ?string $portalDiagnosticLink = null;

    #[Locked]
    public ?string $generatedPortalApiToken = null;

    #[Locked]
    public ?string $portalQrSessionId = null;

    #[Locked]
    public ?string $portalQrImageDataUri = null;

    #[Locked]
    public string $portalQrStatus = 'idle';

    #[Locked]
    public ?string $portalQrMessage = null;

    public string $manualProductInput = '';

    public string $manualSub1 = '';

    public string $manualSub2 = '';

    public string $manualSub3 = '';

    public string $manualSub4 = '';

    public string $manualSub5 = '';

    public string $pastedShortLink = '';

    #[Locked]
    public ?int $selectedConvertedLinkId = null;

    /**
     * @var array{
     *     mode: string,
     *     record_id: ?int,
     *     clean_landing_url: string,
     *     affiliate_id: string,
     *     sub_ids: list<string>,
     *     sub_id: string,
     *     product_name: ?string,
     *     short_code: ?string,
     *     short_url: ?string,
     *     custom_link_url: string
     * }|null
     */
    #[Locked]
    public ?array $preparedPayload = null;

    /**
     * @var array{
     *     mode: string,
     *     record_id: ?int,
     *     short_link: string,
     *     internal_short_url: ?string,
     *     affiliate_id: ?string,
     *     sub_id: ?string,
     *     clean_landing_url: ?string
     * }|null
     */
    #[Locked]
    public ?array $verifiedResult = null;

    #[Locked]
    public ?string $manualError = null;

    /**
     * @var list<array{key: string, enabled: bool}>
     */
    #[Locked]
    public array $fallbackChain = [];

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        $this->refreshConnection();
        $this->fillDefaultSubIds();
        $this->fallbackChain = AppSetting::current()->effectiveShortlinkFallbackChain();
    }

    public function moveFallbackStep(string $key, int $direction): void
    {
        abort_unless(static::canAccess(), 403);

        if (! in_array($direction, [-1, 1], true)) {
            return;
        }

        $chain = AppSetting::normalizeShortlinkFallbackChain($this->fallbackChain);
        $index = null;
        foreach ($chain as $i => $step) {
            if ($step['key'] === $key) {
                $index = $i;
                break;
            }
        }

        if ($index === null) {
            return;
        }

        $targetIndex = $index + $direction;
        if ($targetIndex < 0 || $targetIndex >= count($chain)) {
            return;
        }

        [$chain[$index], $chain[$targetIndex]] = [$chain[$targetIndex], $chain[$index]];
        $this->fallbackChain = array_values($chain);
        unset($this->fallbackChainRows, $this->hasAlwaysAvailableFallback);
    }

    public function toggleFallbackStep(string $key): void
    {
        abort_unless(static::canAccess(), 403);

        $chain = AppSetting::normalizeShortlinkFallbackChain($this->fallbackChain);
        $updated = false;

        foreach ($chain as $i => $step) {
            if ($step['key'] === $key) {
                $chain[$i]['enabled'] = ! $step['enabled'];
                $updated = true;
                break;
            }
        }

        if (! $updated) {
            return;
        }

        $this->fallbackChain = array_values($chain);
        unset($this->fallbackChainRows, $this->hasAlwaysAvailableFallback);
    }

    public function saveFallbackChain(): void
    {
        abort_unless(static::canAccess(), 403);

        $saved = AppSetting::current(fresh: true)->saveShortlinkFallbackChain($this->fallbackChain);
        $this->fallbackChain = $saved->effectiveShortlinkFallbackChain();
        unset($this->fallbackChainRows, $this->hasAlwaysAvailableFallback);

        Notification::make()
            ->title('Đã lưu thứ tự fallback tạo link rút gọn')
            ->body('Hệ thống áp dụng ngay thứ tự ưu tiên mới cho toàn bộ lượt đổi link Shopee VN.')
            ->success()
            ->send();
    }

    public function resetFallbackChainDefaults(): void
    {
        abort_unless(static::canAccess(), 403);

        $saved = AppSetting::current(fresh: true)->saveShortlinkFallbackChain(AppSetting::DEFAULT_SHORTLINK_FALLBACK_CHAIN);
        $this->fallbackChain = $saved->effectiveShortlinkFallbackChain();
        unset($this->fallbackChainRows, $this->hasAlwaysAvailableFallback);

        Notification::make()
            ->title('Đã khôi phục thứ tự fallback mặc định')
            ->body('Ưu tiên: Shopee Portal Cookie API → LG Browser Worker → Link nội bộ /go/{code} → AddLiveTag API → an_redir trực tiếp.')
            ->info()
            ->send();
    }

    /**
     * @return array{
     *     configured: bool,
     *     status: string,
     *     status_label: string,
     *     status_color: string,
     *     affiliate_id: ?string,
     *     user_name: ?string,
     *     cookie_names: list<string>,
     *     endpoint_used: ?string,
     *     last_error_code: ?string,
     *     last_error_message: ?string,
     *     last_checked_at: ?string,
     *     last_refreshed_at: ?string,
     *     last_success_at: ?string,
     *     updated_at: ?string,
     *     cooldown_seconds: int,
     *     has_api_token: bool,
     *     api_endpoint_url: string,
     *     api_refresh_url: string
     * }
     */
    #[Computed]
    public function portalCookieSummary(): array
    {
        $settings = AppSetting::current();
        $client = app(ShopeePortalShortlinkClient::class);
        $configured = $settings->hasShopeePortalCookie();
        $meta = $settings->shopeePortalCookieMeta();
        $cooldown = $client->cooldownRemainingSeconds();
        $activeAccount = AffiliateAccount::active();

        $status = $configured ? $meta['status'] : 'unconfigured';
        if ($configured && $activeAccount !== null && $meta['affiliate_id'] !== null && $meta['affiliate_id'] !== (string) $activeAccount->affiliate_id) {
            $status = 'account_mismatch';
        } elseif ($configured && $client->rateLimitCooldownRemainingSeconds() > 0) {
            $status = 'rate_limited';
        } elseif ($configured && $client->verificationCooldownRemainingSeconds() > 0) {
            $status = 'verification_required';
        }

        [$statusLabel, $statusColor] = match ($status) {
            'ready' => ['Sẵn sàng hoạt động', 'success'],
            'verification_required' => [
                $cooldown > 0 ? "Shopee yêu cầu xác thực (tạm nghỉ {$cooldown}s — bấm Làm mới)" : 'Shopee yêu cầu xác thực — bấm Làm mới để thử lại',
                'warning',
            ],
            'rate_limited' => [
                $cooldown > 0 ? "Đang giãn nhịp 429 ({$cooldown}s — bấm Làm mới)" : 'Tạm giới hạn tần suất (429)',
                'warning',
            ],
            'cookie_expired' => ['Cookie đã hết hạn — cần dán Cookie mới', 'danger'],
            'needs_login' => ['Canary phát hiện phiên hết hạn — cần đăng nhập lại QR/Cookie', 'danger'],
            'account_mismatch' => ['Sai tài khoản Affiliate', 'danger'],
            'unverified' => ['Đã lưu Cookie — chưa xác minh', 'info'],
            'error' => ['Có lỗi tạm thời — bấm Làm mới', 'warning'],
            default => ['Chưa cấu hình Cookie', 'gray'],
        };

        return [
            'configured' => $configured,
            'status' => $status,
            'status_label' => $statusLabel,
            'status_color' => $statusColor,
            'affiliate_id' => $meta['affiliate_id'],
            'user_name' => $meta['user_name'],
            'cookie_names' => $meta['cookie_names'],
            'endpoint_used' => $meta['endpoint_used'],
            'last_error_code' => $meta['last_error_code'],
            'last_error_message' => $meta['last_error_message'],
            'last_checked_at' => $meta['last_checked_at'],
            'last_refreshed_at' => $meta['last_refreshed_at'],
            'last_success_at' => $meta['last_success_at'],
            'updated_at' => $meta['updated_at'],
            'cooldown_seconds' => $cooldown,
            'has_api_token' => $settings->hasShopeePortalApiToken(),
            'api_endpoint_url' => url('/api/v1/shopee/short-links'),
            'api_refresh_url' => url('/api/v1/shopee/short-links/refresh'),
        ];
    }

    public function savePortalCookie(bool $runDiagnostic = false): void
    {
        abort_unless(static::canAccess(), 403);

        $rateLimitKey = 'shopee.portal_cookie.save:'.((string) (auth('admin')->id() ?? 'guest'));
        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            Notification::make()
                ->title('Thao tác quá nhanh')
                ->body("Vui lòng thử lại sau {$seconds} giây.")
                ->warning()
                ->send();

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $result = app(ShopeePortalShortlinkClient::class)->saveAndVerifyCookie($this->portalCookieInput, $runDiagnostic, syncLg: true);

        if ($result['error_code'] !== 'invalid_cookie_format') {
            $this->portalCookieInput = '';
        }

        $this->portalDiagnosticLink = $result['diagnostic_link'];
        unset($this->portalCookieSummary, $this->fallbackChainRows);

        if ($result['ok']) {
            Notification::make()
                ->title('Đã lưu và xác minh Cookie Shopee Affiliate')
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        $notification = Notification::make()
            ->title($result['status'] === 'verification_required' ? 'Shopee yêu cầu xác thực' : 'Chưa xác minh được Cookie Shopee')
            ->body($result['message']);

        if (in_array($result['status'], ['verification_required', 'rate_limited'], true)) {
            $notification->warning()->send();
        } else {
            $notification->danger()->send();
        }
    }

    public function refreshPortalCookie(bool $runDiagnostic = false): void
    {
        abort_unless(static::canAccess(), 403);

        $rateLimitKey = 'shopee.portal_cookie.refresh:'.((string) (auth('admin')->id() ?? 'guest'));
        if (RateLimiter::tooManyAttempts($rateLimitKey, 15)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            Notification::make()
                ->title('Làm mới quá nhanh')
                ->body("Vui lòng thử lại sau {$seconds} giây.")
                ->warning()
                ->send();

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $result = app(ShopeePortalShortlinkClient::class)->refreshSession(runDiagnostic: $runDiagnostic, syncLg: true);
        $this->portalDiagnosticLink = $result['diagnostic_link'];
        unset($this->portalCookieSummary, $this->fallbackChainRows);

        if ($result['ok']) {
            Notification::make()
                ->title($runDiagnostic ? 'Đã làm mới phiên và tạo link kiểm thử thành công' : 'Đã làm mới phiên Cookie Shopee')
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        $notification = Notification::make()
            ->title($result['status'] === 'verification_required' ? 'Shopee vẫn đang yêu cầu xác thực' : 'Làm mới phiên Cookie thất bại')
            ->body($result['message']);

        if (in_array($result['status'], ['verification_required', 'rate_limited'], true)) {
            $notification->warning()->send();
        } else {
            $notification->danger()->send();
        }
    }

    public function clearPortalCookie(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->cancelPortalQrLogin();
        app(ShopeePortalShortlinkClient::class)->clearCookie();
        $this->portalCookieInput = '';
        $this->portalDiagnosticLink = null;
        unset($this->portalCookieSummary, $this->fallbackChainRows);

        Notification::make()
            ->title('Đã xóa Cookie Shopee Affiliate')
            ->body('Hệ thống đã gỡ Cookie mã hóa và xóa bộ nhớ đệm CSRF/cooldown.')
            ->info()
            ->send();
    }

    public function shouldPollPortalQr(): bool
    {
        return $this->portalQrSessionId !== null
            && in_array($this->portalQrStatus, ['NEW', 'SCANNED', 'POLLING'], true);
    }

    public function startPortalQrLogin(): void
    {
        abort_unless(static::canAccess(), 403);

        $adminId = (int) auth('admin')->id();
        $rateLimitKey = 'shopee.portal_qr.start:'.$adminId;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            Notification::make()
                ->title('Tạo mã QR quá nhanh')
                ->body("Vui lòng thử lại sau {$seconds} giây.")
                ->warning()
                ->send();

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $client = app(ShopeePortalShortlinkClient::class);
        if ($this->portalQrSessionId !== null) {
            $client->cancelQrLogin($this->portalQrSessionId, $adminId);
        }

        $started = $client->startQrLogin($adminId);
        if (! $started['ok']) {
            $this->portalQrSessionId = null;
            $this->portalQrImageDataUri = null;
            $this->portalQrStatus = 'ERROR';
            $this->portalQrMessage = $started['message'];

            Notification::make()
                ->title('Không tạo được mã QR Shopee')
                ->body($started['message'])
                ->danger()
                ->send();

            return;
        }

        $this->portalQrSessionId = $started['qr_session_id'];
        $this->portalQrImageDataUri = $started['qrcode_data_uri'];
        $this->portalQrStatus = $started['status'];
        $this->portalQrMessage = $started['message'];
    }

    public function pollPortalQrLogin(): void
    {
        abort_unless(static::canAccess(), 403);

        if (! $this->shouldPollPortalQr() || $this->portalQrSessionId === null) {
            return;
        }

        $adminId = (int) auth('admin')->id();
        $result = app(ShopeePortalShortlinkClient::class)->pollQrLogin(
            $this->portalQrSessionId,
            $adminId,
            runDiagnostic: true,
        );

        $this->portalQrStatus = $result['status'];
        $this->portalQrMessage = $result['message'];

        if (! $result['terminal']) {
            return;
        }

        $this->portalQrSessionId = null;
        $this->portalQrImageDataUri = null;
        unset($this->portalCookieSummary, $this->fallbackChainRows);

        if ($result['completed']) {
            $this->portalDiagnosticLink = $result['diagnostic_link'];
            $this->portalQrStatus = 'idle';
            $this->portalQrMessage = null;

            Notification::make()
                ->title('Đăng nhập Shopee & lấy Cookie thành công')
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        $notification = Notification::make()
            ->title($result['status'] === 'EXPIRED' ? 'Mã QR Shopee đã hết hạn' : 'Đăng nhập QR chưa hoàn tất')
            ->body($result['message']);

        if (in_array($result['status'], ['EXPIRED', 'CANCELED', 'VERIFICATION_REQUIRED'], true)) {
            $notification->warning()->send();
        } else {
            $notification->danger()->send();
        }
    }

    public function cancelPortalQrLogin(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->portalQrSessionId !== null) {
            app(ShopeePortalShortlinkClient::class)->cancelQrLogin(
                $this->portalQrSessionId,
                (int) auth('admin')->id(),
            );
        }

        $this->portalQrSessionId = null;
        $this->portalQrImageDataUri = null;
        $this->portalQrStatus = 'idle';
        $this->portalQrMessage = null;
    }

    public function rotatePortalApiToken(): void
    {
        abort_unless(static::canAccess(), 403);

        $token = bin2hex(random_bytes(32));
        AppSetting::current(fresh: true)->saveShopeePortalApiToken($token);
        $this->generatedPortalApiToken = $token;
        unset($this->portalCookieSummary);

        Notification::make()
            ->title('Đã tạo Bearer Token mới cho API Short Link')
            ->body('Sao chép và lưu lại ngay — token chỉ hiển thị một lần tại trang này.')
            ->success()
            ->send();
    }

    public function revokePortalApiToken(): void
    {
        abort_unless(static::canAccess(), 403);

        AppSetting::current(fresh: true)->clearShopeePortalApiToken();
        $this->generatedPortalApiToken = null;
        unset($this->portalCookieSummary);

        Notification::make()
            ->title('Đã thu hồi Bearer Token API Short Link')
            ->body('Các yêu cầu tới /api/v1/shopee/short-links sẽ bị từ chối cho tới khi tạo token mới.')
            ->info()
            ->send();
    }

    public function hasUnsavedFallbackChanges(): bool
    {
        return AppSetting::normalizeShortlinkFallbackChain($this->fallbackChain)
            !== AppSetting::current()->effectiveShortlinkFallbackChain();
    }

    #[Computed]
    public function hasAlwaysAvailableFallback(): bool
    {
        foreach (AppSetting::normalizeShortlinkFallbackChain($this->fallbackChain) as $step) {
            if ($step['enabled'] && in_array($step['key'], [
                AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO,
                AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR,
            ], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{
     *     key: string,
     *     priority: int,
     *     enabled: bool,
     *     title: string,
     *     description: string,
     *     output_format: string,
     *     status_label: string,
     *     status_color: string,
     *     is_terminal: bool,
     *     shadowed_by: ?string
     * }>
     */
    #[Computed]
    public function fallbackChainRows(): array
    {
        $settings = AppSetting::current();
        $workerActive = $this->active();
        $workerProviderLabel = $this->workerProvider() === 'lg' ? 'LG Termux (127.0.0.1:8767)' : 'Windows UIA (127.0.0.1:8766)';
        $addLiveTagEnabled = $settings->isShopeeShortlinkEnabled();
        $addLiveTagCooldown = $addLiveTagEnabled ? app(AddLiveTagClient::class)->shortlinkCooldownRemainingSeconds() : 0;

        $connectionLabels = [
            'ready' => 'Đã kết nối',
            'display_required' => 'Màn hình LG chưa sẵn sàng',
            'idle' => 'Chưa kết nối',
            'login_required' => 'Chờ đăng nhập / Captcha',
            'account_mismatch' => 'Sai tài khoản Affiliate',
            'unsupported_form' => 'Giao diện chưa tương thích',
            'operator_required' => 'Cần kiểm tra phiên Shopee',
            'busy' => 'Đang xử lý',
            'verifying' => 'Đang xác minh link',
            'diagnostic_failed' => 'Lỗi link kiểm thử',
            'connecting' => 'Đang kết nối',
            'offline' => 'Ngoại tuyến',
            'not_configured' => 'Chưa cấu hình',
        ];

        $meta = [
            AppSetting::SHORTLINK_PROVIDER_PORTAL_COOKIE => [
                'title' => 'Shopee Portal Cookie API (Trực tiếp, không cần Worker)',
                'description' => 'Gọi trực tiếp API nội bộ Shopee Affiliate bằng Cookie lưu mã hóa trong Admin, tự làm mới CSRF-token khi gặp lỗi xác thực và xác minh redirect 3xx độc lập.',
                'output_format' => 'https://s.shopee.vn/...',
                'status_label' => $this->portalCookieSummary['status_label'],
                'status_color' => $this->portalCookieSummary['status_color'],
                'is_terminal' => false,
            ],
            AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER => [
                'title' => 'LG Browser Worker (Shopee Custom Link)',
                'description' => "Tạo link ngắn chính thức từ Shopee Affiliate Portal và tự xác minh redirect 3xx. Máy chủ worker hiện tại: {$workerProviderLabel}.",
                'output_format' => 'https://s.shopee.vn/...',
                'status_label' => match (true) {
                    $workerActive && $this->connectionStatus === 'ready' => 'Sẵn sàng ('.($this->workerProvider() === 'lg' ? 'LG' : 'Windows').')',
                    $workerActive => 'Đang bật · '.($connectionLabels[$this->connectionStatus] ?? $this->connectionStatus),
                    default => 'Chưa bật tạo short link',
                },
                'status_color' => match (true) {
                    $workerActive && $this->connectionStatus === 'ready' => 'success',
                    $workerActive => 'warning',
                    default => 'gray',
                },
                'is_terminal' => false,
            ],
            AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO => [
                'title' => 'Link rút gọn nội bộ Backend (/go/{code})',
                'description' => 'Tạo mã ngắn nội bộ chuyển hướng 302 trực tiếp sang s.shopee.vn/an_redir, giữ nguyên Affiliate ID và đủ 5 ô Sub ID. Hoạt động 24/7 trên VPS.',
                'output_format' => '/go/{code} → 302 an_redir',
                'status_label' => 'Luôn sẵn sàng 24/7',
                'status_color' => 'success',
                'is_terminal' => true,
            ],
            AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG => [
                'title' => 'AddLiveTag Shortlink API (shopee-link.php)',
                'description' => 'Gọi API bên thứ 3 AddLiveTag để tạo link ngắn s.shopee.vn khóa theo Affiliate ID đang hoạt động. Cần bật trong Cài đặt hệ thống → API Shopee.',
                'output_format' => 'https://s.shopee.vn/...',
                'status_label' => match (true) {
                    ! $addLiveTagEnabled => 'Chưa bật trong Cài đặt → API Shopee',
                    $addLiveTagCooldown > 0 => "Đang giãn nhịp 429 ({$addLiveTagCooldown}s)",
                    default => 'Đã bật API',
                },
                'status_color' => match (true) {
                    ! $addLiveTagEnabled => 'gray',
                    $addLiveTagCooldown > 0 => 'warning',
                    default => 'success',
                },
                'is_terminal' => false,
            ],
            AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR => [
                'title' => 'Link Affiliate trực tiếp (an_redir)',
                'description' => 'Trả thẳng đường dẫn chuẩn s.shopee.vn/an_redir kèm đầy đủ tracking mà không bọc qua mã nội bộ /go/{code}.',
                'output_format' => 'https://s.shopee.vn/an_redir?...',
                'status_label' => 'Luôn sẵn sàng 24/7',
                'status_color' => 'info',
                'is_terminal' => true,
            ],
        ];

        $rows = [];
        $activeTerminalTitle = null;

        foreach (AppSetting::normalizeShortlinkFallbackChain($this->fallbackChain) as $index => $step) {
            $key = $step['key'];
            $info = $meta[$key];
            $shadowedBy = $step['enabled'] && $activeTerminalTitle !== null ? $activeTerminalTitle : null;

            $rows[] = [
                'key' => $key,
                'priority' => $index + 1,
                'enabled' => $step['enabled'],
                'title' => $info['title'],
                'description' => $info['description'],
                'output_format' => $info['output_format'],
                'status_label' => $info['status_label'],
                'status_color' => $info['status_color'],
                'is_terminal' => $info['is_terminal'],
                'shadowed_by' => $shadowedBy,
            ];

            if ($step['enabled'] && $info['is_terminal'] && $activeTerminalTitle === null) {
                $activeTerminalTitle = $info['title'];
            }
        }

        return $rows;
    }

    #[Computed]
    public function activeAffiliateAccount(): ?AffiliateAccount
    {
        return AffiliateAccount::active();
    }

    /**
     * Returns the latest 10 VN ConvertedLink records that do not yet have an official external short link.
     *
     * @return Collection<int, ConvertedLink>
     */
    #[Computed]
    public function pendingUpgradeLinks(): Collection
    {
        return ConvertedLink::query()
            ->with(['user:id,name'])
            ->where('country', 'vn')
            ->where(function (Builder $query): void {
                $query->where('affiliate_link', 'like', '%/an_redir%')
                    ->orWhere(function (Builder $sub): void {
                        $sub->where('affiliate_link', 'not like', 'https://s.shopee.vn/%')
                            ->where('affiliate_link', 'not like', 'https://shope.ee/%')
                            ->where('affiliate_link', 'not like', 'https://shopee.ee/%')
                            ->where('affiliate_link', 'not like', 'https://vn.shp.ee/%');
                    });
            })
            ->latest('id')
            ->limit(25)
            ->get([
                'id',
                'user_id',
                'affiliate_id',
                'country',
                'shop_id',
                'item_id',
                'product_name',
                'clean_landing_url',
                'affiliate_link',
                'short_code',
                'sub_id',
                'created_at',
            ])
            ->filter(static fn (ConvertedLink $link): bool => ! $link->hasExternalShortLink())
            ->take(10)
            ->values();
    }

    public function shouldPollLegacyWorker(): bool
    {
        return $this->launchUrl !== null
            || in_array($this->connectionStatus, [
                'connecting',
                'verifying',
                'login_required',
                'busy',
                'display_required',
                'account_mismatch',
                'operator_required',
            ], true);
    }

    public function isLegacySectionExpanded(): bool
    {
        return $this->active()
            || $this->shouldPollLegacyWorker()
            || in_array($this->connectionStatus, ['ready', 'diagnostic_failed'], true)
            || $this->diagnosticLink !== null;
    }

    public function selectRecordForManualUpgrade(int $recordId): void
    {
        abort_unless(static::canAccess(), 403);

        $this->manualError = null;
        $this->verifiedResult = null;
        $this->pastedShortLink = '';

        $record = ConvertedLink::query()->find($recordId);
        if (! $record instanceof ConvertedLink) {
            $this->manualError = 'Không tìm thấy bản ghi link cần nâng cấp.';
            Notification::make()
                ->title('Không tìm thấy bản ghi')
                ->body($this->manualError)
                ->warning()
                ->send();

            return;
        }

        if ($record->hasExternalShortLink()) {
            $this->manualError = 'Bản ghi này đã có link ngắn chính thức s.shopee.vn.';
            Notification::make()
                ->title('Bản ghi đã có link ngắn s.shopee.vn')
                ->body($this->manualError)
                ->info()
                ->send();

            return;
        }

        try {
            $prepared = app(ManualShortlinkService::class)->prepareForRecord($record);
        } catch (ShopeeLinkException $e) {
            $this->manualError = $e->getMessage();
            $this->selectedConvertedLinkId = null;
            $this->preparedPayload = null;
            Notification::make()
                ->title('Không thể nạp thông số bản ghi')
                ->body($this->manualError)
                ->danger()
                ->send();

            return;
        }

        $this->selectedConvertedLinkId = $record->id;
        $this->manualProductInput = $prepared['clean_landing_url'];
        $this->manualSub1 = $prepared['sub_ids'][0] ?? '';
        $this->manualSub2 = $prepared['sub_ids'][1] ?? '';
        $this->manualSub3 = $prepared['sub_ids'][2] ?? '';
        $this->manualSub4 = $prepared['sub_ids'][3] ?? '';
        $this->manualSub5 = $prepared['sub_ids'][4] ?? '';
        $this->preparedPayload = [
            'mode' => 'upgrade',
            'record_id' => $record->id,
            'clean_landing_url' => $prepared['clean_landing_url'],
            'affiliate_id' => $prepared['affiliate_id'],
            'sub_ids' => $prepared['sub_ids'],
            'sub_id' => $prepared['sub_id'],
            'product_name' => $prepared['product_name'],
            'short_code' => $prepared['short_code'],
            'short_url' => $prepared['short_url'],
            'custom_link_url' => $prepared['custom_link_url'],
        ];

        Notification::make()
            ->title("Đã nạp thông số bản ghi #{$record->id}")
            ->body('Affiliate ID và 5 ô Sub ID đã được khóa chính xác theo bản ghi gốc.')
            ->info()
            ->send();
    }

    public function updated(string $property): void
    {
        if (
            $this->selectedConvertedLinkId === null
            && in_array($property, [
                'manualProductInput',
                'manualSub1',
                'manualSub2',
                'manualSub3',
                'manualSub4',
                'manualSub5',
            ], true)
        ) {
            $this->preparedPayload = null;
            $this->manualError = null;
        }
    }

    public function resetManualWorkflow(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->selectedConvertedLinkId = null;
        $this->preparedPayload = null;
        $this->verifiedResult = null;
        $this->manualError = null;
        $this->manualProductInput = '';
        $this->pastedShortLink = '';
        $this->fillDefaultSubIds();
    }

    public function prepareManualShortlink(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->manualError = null;
        $this->verifiedResult = null;

        if ($this->selectedConvertedLinkId !== null) {
            $this->selectRecordForManualUpgrade($this->selectedConvertedLinkId);

            return;
        }

        $rateLimitKey = 'shopee.manual_shortlink.prepare:'.((string) (auth('admin')->id() ?? 'guest'));
        if (RateLimiter::tooManyAttempts($rateLimitKey, 30)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            $this->manualError = "Bạn thao tác chuẩn bị quá nhanh. Vui lòng thử lại sau {$seconds} giây.";
            Notification::make()
                ->title('Thao tác quá nhanh')
                ->body($this->manualError)
                ->warning()
                ->send();

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $subIds = [
            $this->manualSub1,
            $this->manualSub2,
            $this->manualSub3,
            $this->manualSub4,
            $this->manualSub5,
        ];

        try {
            $prepared = app(ManualShortlinkService::class)->prepare(
                $this->manualProductInput,
                $subIds,
                auth('admin')->user(),
            );
        } catch (ShopeeLinkException $e) {
            $this->preparedPayload = null;
            $this->manualError = $e->getMessage();
            Notification::make()
                ->title('Không thể chuẩn bị thông số')
                ->body($this->manualError)
                ->danger()
                ->send();

            return;
        }

        $this->preparedPayload = [
            'mode' => 'create',
            'record_id' => null,
            'clean_landing_url' => $prepared['clean_landing_url'],
            'affiliate_id' => $prepared['affiliate_id'],
            'sub_ids' => $prepared['sub_ids'],
            'sub_id' => $prepared['sub_id'],
            'product_name' => $prepared['product_name'],
            'short_code' => null,
            'short_url' => null,
            'custom_link_url' => $prepared['custom_link_url'],
        ];
        $this->pastedShortLink = '';

        Notification::make()
            ->title('Đã chuẩn bị thông số tạo link ngắn')
            ->body('Sao chép Link sản phẩm sạch và đúng 5 ô Sub ID vào Shopee Custom Link (Chrome chính chủ).')
            ->success()
            ->send();
    }

    public function verifyAndSaveManualShortlink(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->manualError = null;

        $rateLimitKey = 'shopee.manual_shortlink.verify:'.((string) (auth('admin')->id() ?? 'guest'));
        if (RateLimiter::tooManyAttempts($rateLimitKey, 20)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            $this->manualError = "Bạn thao tác xác minh quá nhanh. Vui lòng thử lại sau {$seconds} giây.";
            Notification::make()
                ->title('Quá nhiều lần xác minh')
                ->body($this->manualError)
                ->warning()
                ->send();

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $pasted = trim($this->pastedShortLink);
        if ($pasted === '') {
            $this->manualError = 'Vui lòng dán link rút gọn https://s.shopee.vn/... trước khi xác minh.';
            Notification::make()
                ->title('Chưa dán link rút gọn')
                ->body($this->manualError)
                ->warning()
                ->send();

            return;
        }

        $service = app(ManualShortlinkService::class);
        $isUpgrade = $this->selectedConvertedLinkId !== null;

        if ($isUpgrade) {
            $record = ConvertedLink::query()->find($this->selectedConvertedLinkId);
            if (! $record instanceof ConvertedLink) {
                $this->selectedConvertedLinkId = null;
                $this->preparedPayload = null;
                $this->manualError = 'Không tìm thấy bản ghi link cần nâng cấp.';
                Notification::make()
                    ->title('Xác minh link thất bại')
                    ->body($this->manualError)
                    ->danger()
                    ->send();

                return;
            }

            $result = $service->assignToRecord($record, $pasted);
        } else {
            if ($this->preparedPayload !== null && ($this->preparedPayload['mode'] ?? null) === 'create') {
                $rawInput = $this->preparedPayload['clean_landing_url'];
                $subIds = $this->preparedPayload['sub_ids'];
                $fallbackProductName = $this->preparedPayload['product_name'] ?? null;
            } else {
                $rawInput = $this->manualProductInput;
                $subIds = [
                    $this->manualSub1,
                    $this->manualSub2,
                    $this->manualSub3,
                    $this->manualSub4,
                    $this->manualSub5,
                ];
                $fallbackProductName = null;
            }

            $result = $service->createVerifiedLink(
                $rawInput,
                $subIds,
                $pasted,
                auth('admin')->user(),
                fallbackProductName: $fallbackProductName,
            );
        }

        if (! $result['ok']) {
            $this->verifiedResult = null;
            $this->manualError = (string) ($result['message'] ?? 'Không xác minh được link rút gọn chính thức của Shopee.');
            Notification::make()
                ->title('Xác minh link thất bại')
                ->body($this->manualError)
                ->danger()
                ->send();

            return;
        }

        $savedRecord = $result['record'];
        $this->verifiedResult = [
            'mode' => $isUpgrade ? 'upgrade' : 'create',
            'record_id' => $savedRecord?->id,
            'short_link' => (string) $result['short_link'],
            'internal_short_url' => $result['internal_short_url'],
            'affiliate_id' => $savedRecord?->affiliate_id,
            'sub_id' => $savedRecord?->sub_id,
            'clean_landing_url' => $savedRecord?->clean_landing_url,
        ];
        $this->pastedShortLink = '';
        $this->selectedConvertedLinkId = null;
        $this->preparedPayload = null;
        $this->manualProductInput = '';
        $this->fillDefaultSubIds();

        unset($this->pendingUpgradeLinks);

        Notification::make()
            ->title($isUpgrade ? 'Đã xác minh và gắn link ngắn s.shopee.vn' : 'Đã xác minh và lưu link ngắn s.shopee.vn')
            ->body('Link chính thức: '.(string) $result['short_link'])
            ->success()
            ->send();
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    private function diagnosticSubIds(): array
    {
        return [
            'guest',
            'diagnostic',
            app(ShopeeAffiliateService::class)->resolveTrackingChannel(),
            'test'.bin2hex(random_bytes(5)),
            '',
        ];
    }

    private function fillDefaultSubIds(): void
    {
        $account = AffiliateAccount::active();
        $service = app(ShopeeAffiliateService::class);
        $settings = AppSetting::current();
        $this->manualSub1 = trim((string) ($account?->default_sub1 ?? ''));
        $this->manualSub2 = trim((string) ($account?->default_sub2 ?? ''));
        $this->manualSub3 = $service->resolveTrackingChannel(
            $service->configuredTrackingChannel($account?->default_sub3) ?? $settings->effectiveDefaultSub3Source()
        );
        $this->manualSub4 = '';
        $this->manualSub5 = '';
    }

    public function refreshConnection(): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->launchUrl && Cache::has(ShopeeWorkerPairController::TICKET_KEY)) {
            $this->connectionStatus = 'connecting';

            return;
        }
        $this->launchUrl = null;
        $client = app(ShopeeBrowserShortlinkClient::class);
        $pending = Cache::get($client::DIAGNOSTIC_KEY);
        $provider = is_array($pending) && ($pending['provider'] ?? null) === 'lg' ? 'lg' : $client->provider();
        $this->connectionStatus = $client->health($provider);
        if ($this->connectionStatus !== 'ready') {
            return;
        }

        if (! is_array($pending)) {
            return;
        }
        if ($pending['state'] === 'failed') {
            $this->connectionStatus = 'diagnostic_failed';

            return;
        }
        if ($pending['state'] !== 'pending') {
            return;
        }

        $this->connectionStatus = 'verifying';
        Cache::lock($client::DIAGNOSTIC_KEY.'.lock', 60)->get(function () use ($client, $pending, $provider): void {
            $current = Cache::get($client::DIAGNOSTIC_KEY);
            if ($current !== $pending) {
                return;
            }
            $account = AffiliateAccount::active();
            $link = null;
            if ($account && (string) $account->affiliate_id === $pending['affiliate_id']) {
                $link = $client->create((string) config('shopee.browser_shortlink.diagnostic_product_url'), $pending['affiliate_id'],
                    $this->diagnosticSubIds(), diagnostic: true, provider: $provider);
            }
            // Re-pairing or account changes invalidate this result even during a slow network request.
            if (Cache::get($client::DIAGNOSTIC_KEY) !== $pending || (string) AffiliateAccount::active()?->affiliate_id !== $pending['affiliate_id']) {
                return;
            }
            Cache::lock(ShopeeWorkerPairController::TICKET_KEY.'.lock', 10)->block(3, function () use ($client, $pending, $link, $provider): void {
                if (Cache::get($client::DIAGNOSTIC_KEY) !== $pending || (string) AffiliateAccount::active()?->affiliate_id !== $pending['affiliate_id']) {
                    return;
                }
                Cache::put($client::DIAGNOSTIC_KEY, [...$pending, 'state' => $link ? 'passed' : 'failed'], now()->addMinutes(30));
                if ($link) {
                    if ($provider === 'lg') {
                        AppSetting::current(fresh: true)->update(['shopee_browser_worker_location' => 'lg']);
                    }
                    Cache::forever($client::ACTIVE_KEY, $pending['affiliate_id']);
                    Cache::put($client::VERIFIED_KEY, $pending['affiliate_id'], now()->addMinutes(30));
                    $this->diagnosticLink = $link;
                    $this->connectionStatus = 'ready';
                    Notification::make()->title('Đã kết nối Shopee và xác minh link kiểm thử')->success()->send();
                } else {
                    // Do not interrupt a verified Windows worker while migrating.
                    if ($client->provider() === $provider) {
                        Cache::forget($client::ACTIVE_KEY);
                    }
                    $this->connectionStatus = 'diagnostic_failed';
                    Notification::make()->title('Chưa xác minh được short link')->body('Hệ thống vẫn dùng phương án dự phòng.')->warning()->send();
                }
            });
        });
    }

    public function active(): bool
    {
        return app(ShopeeBrowserShortlinkClient::class)->enabled();
    }

    public function lgAvailable(): bool
    {
        return app(ShopeeBrowserShortlinkClient::class)->lgAvailable();
    }

    public function workerProvider(): string
    {
        return app(ShopeeBrowserShortlinkClient::class)->provider();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')->label(fn (): string => $this->lgAvailable() ? 'Kết nối worker LG' : 'Kết nối worker Windows')->icon('heroicon-o-link')
                ->color('gray')
                ->outlined()
                ->visible(fn (): bool => ($this->lgAvailable() && $this->workerProvider() !== 'lg') || ((! $this->active() || $this->connectionStatus !== 'ready') && ! in_array($this->connectionStatus, ['busy', 'verifying'], true)))
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    $account = AffiliateAccount::active();
                    if (! $account) {
                        Notification::make()->title('Chưa có tài khoản Affiliate đang hoạt động')->warning()->send();

                        return;
                    }
                    if (RateLimiter::tooManyAttempts('shopee.browser.connect', 5)) {
                        Notification::make()->title('Thử lại sau một phút.')->warning()->send();

                        return;
                    }
                    RateLimiter::hit('shopee.browser.connect', 60);
                    $ticket = bin2hex(random_bytes(32));
                    $client = app(ShopeeBrowserShortlinkClient::class);
                    if ($client->lgAvailable() || $client->provider() === 'lg') {
                        session()->put('shopee_console_until', now()->addMinutes(15)->timestamp);
                        if (! $client->connectLg((string) $account->affiliate_id)) {
                            Notification::make()->title('Worker LG chưa sẵn sàng')->body('Kiểm tra Termux trên LG.')->warning()->send();

                            return;
                        }
                        Cache::lock(ShopeeWorkerPairController::TICKET_KEY.'.lock', 10)->block(3, function () use ($client, $account, $ticket): void {
                            Cache::forget(ShopeeWorkerPairController::TICKET_KEY);
                            Cache::put($client::DIAGNOSTIC_KEY, [
                                'affiliate_id' => (string) $account->affiliate_id,
                                'state' => 'pending',
                                'provider' => 'lg',
                                'generation' => hash('sha256', $ticket),
                            ], now()->addHours(2));
                        });
                        $this->launchUrl = null;
                        $this->connectionStatus = 'connecting';

                        return;
                    }
                    if ($client->health() === 'ready') {
                        Cache::put($client::DIAGNOSTIC_KEY, [
                            'affiliate_id' => (string) $account->affiliate_id,
                            'state' => 'pending',
                            'generation' => hash('sha256', $ticket),
                        ], now()->addMinutes(30));
                        $this->refreshConnection();

                        return;
                    }
                    Cache::lock(ShopeeWorkerPairController::TICKET_KEY.'.lock', 10)->block(3, function () use ($ticket, $account): void {
                        Cache::put(ShopeeWorkerPairController::TICKET_KEY, [
                            'hash' => hash('sha256', $ticket),
                            'affiliate_id' => (string) $account->affiliate_id,
                            'admin_id' => auth('admin')->id(),
                        ], now()->addMinutes(5));
                    });
                    $this->launchUrl = 'shopee-aff-worker://connect/'.$ticket;
                    $this->connectionStatus = 'connecting';
                }),
            Action::make('diagnostic')->label('Tạo link kiểm thử')->icon('heroicon-o-link')
                ->visible(fn (): bool => in_array($this->connectionStatus, ['ready', 'diagnostic_failed'], true))
                ->schema([TextInput::make('product')->label('URL sản phẩm Shopee VN')->required()->url()->maxLength(2048)])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $this->diagnosticLink = null;
                    if (RateLimiter::tooManyAttempts('shopee.browser.diagnostic', 3)) {
                        Notification::make()->title('Thử lại sau một phút.')->warning()->send();

                        return;
                    }
                    RateLimiter::hit('shopee.browser.diagnostic', 60);
                    $client = app(ShopeeBrowserShortlinkClient::class);
                    Cache::forget($client::VERIFIED_KEY);
                    $account = AffiliateAccount::active();
                    try {
                        $product = app(ShopeeAffiliateService::class)->parseCleanProductUrl((string) $data['product']);
                        $link = $account && ($product['country'] ?? null) === 'vn'
                            ? $client->create($product['clean_landing_url'], (string) $account->affiliate_id, $this->diagnosticSubIds(), diagnostic: true)
                            : null;
                    } catch (\Throwable) {
                        $link = null;
                    }
                    if ($link === null) {
                        Notification::make()->title('Chưa tạo được short link')->body('Kiểm tra phiên đăng nhập và cấu hình worker. Không bật tạo link tự động.')->danger()->send();

                        return;
                    }
                    $this->diagnosticLink = $link;
                    Cache::put($client::VERIFIED_KEY, (string) $account->affiliate_id, now()->addMinutes(30));
                    Notification::make()->title('Đã tạo và xác minh đích sản phẩm')->body('Mở link trên điện thoại và kiểm tra attribution trước khi bật.')->success()->send();
                }),
            Action::make('enable')->label('Bật tạo short link')->color('success')->requiresConfirmation()
                ->modalDescription('Chỉ xác nhận nếu đã thử link trên thiết bị thật và xác minh tracking. Worker sẽ ưu tiên tạo link cho người dùng.')
                ->visible(fn (): bool => ! $this->active() && Cache::has(ShopeeBrowserShortlinkClient::VERIFIED_KEY))
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    $client = app(ShopeeBrowserShortlinkClient::class);
                    $account = AffiliateAccount::active();
                    if (! $account || Cache::get($client::VERIFIED_KEY) !== (string) $account->affiliate_id || $client->health() !== 'ready') {
                        Notification::make()->title('Cần kết nối worker và tạo link kiểm thử thành công trước.')->warning()->send();

                        return;
                    }
                    Cache::forever($client::ACTIVE_KEY, (string) $account->affiliate_id);
                    Notification::make()->title('Đã bật Browser Worker')->success()->send();
                }),
            Action::make('disable')->label('Tắt tạo short link')->color('danger')->requiresConfirmation()
                ->visible(fn (): bool => $this->active())
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    Cache::lock(ShopeeWorkerPairController::TICKET_KEY.'.lock', 10)->block(3, function (): void {
                        Cache::forget(ShopeeBrowserShortlinkClient::ACTIVE_KEY);
                        Cache::forget(ShopeeBrowserShortlinkClient::DIAGNOSTIC_KEY);
                        Cache::forget(ShopeeWorkerPairController::TICKET_KEY);
                    });
                    session()->forget('shopee_console_until');
                    Notification::make()->title('Đã tắt Browser Worker')->success()->send();
                }),
        ];
    }
}

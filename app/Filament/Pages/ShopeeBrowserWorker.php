<?php

namespace App\Filament\Pages;

use App\Exceptions\ShopeeLinkException;
use App\Http\Controllers\ShopeeWorkerPairController;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Services\ManualShortlinkService;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeBrowserShortlinkClient;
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

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate & Công cụ';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Shopee Browser Worker';

    protected static ?string $title = 'Shopee Browser Worker';

    public function getBreadcrumbs(): array
    {
        return [
            'Affiliate & Công cụ',
            $this->getTitle(),
        ];
    }

    #[Locked]
    public ?string $launchUrl = null;

    #[Locked]
    public string $connectionStatus = 'offline';

    #[Locked]
    public ?string $diagnosticLink = null;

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

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        $this->refreshConnection();
        $this->fillDefaultSubIds();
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
            Action::make('connect')->label(fn (): string => $this->lgAvailable() ? 'Kết nối trên LG' : 'Kết nối')->icon('heroicon-o-link')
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

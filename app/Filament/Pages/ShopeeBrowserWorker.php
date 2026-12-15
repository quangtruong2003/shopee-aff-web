<?php

namespace App\Filament\Pages;

use App\Http\Controllers\ShopeeWorkerPairController;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeBrowserShortlinkClient;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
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

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        $this->refreshConnection();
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
                    ['guest', 'diagnostic', 'web', 'test'.bin2hex(random_bytes(5)), ''], diagnostic: true, provider: $provider);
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
                            ? $client->create($product['clean_landing_url'], (string) $account->affiliate_id, ['guest', 'diagnostic', 'web', 'test'.bin2hex(random_bytes(5)), ''], diagnostic: true)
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

<?php

namespace App\Filament\Pages;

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

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate & Dữ liệu';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Shopee Browser Worker';

    protected static ?string $title = 'Shopee Browser Worker';

    #[Locked]
    public ?string $diagnosticLink = null;

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function workerStatus(): string
    {
        return app(ShopeeBrowserShortlinkClient::class)->health();
    }

    public function active(): bool
    {
        return app(ShopeeBrowserShortlinkClient::class)->enabled();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pair')->label('Ghép nối worker')->icon('heroicon-o-lock-closed')
                ->modalHeading('Ghép nối riêng tư')
                ->modalDescription('Mở worker trên máy Windows và chọn sao chép mã ghép nối. Dán mã ở đây; hệ thống mã hóa khi lưu. Không nhập mật khẩu Shopee.')
                ->schema([TextInput::make('token')->label('Mã ghép nối worker')->password()->autocomplete('off')->required()->regex('/^[0-9a-f]{64}$/D')->maxLength(64)])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $settings = AppSetting::current(fresh: true);
                    $settings->update(['shopee_browser_worker_token' => (string) $data['token']]);
                    Cache::forget(ShopeeBrowserShortlinkClient::ACTIVE_KEY);
                    Cache::forget(ShopeeBrowserShortlinkClient::VERIFIED_KEY);
                    $this->diagnosticLink = null;
                    Notification::make()->title('Đã lưu mã ghép nối. Kiểm tra kết nối worker.')->success()->send();
                }),
            Action::make('refreshStatus')->label('Kiểm tra kết nối')->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    $status = $this->workerStatus();
                    Notification::make()->title($status === 'ready' ? 'Worker đã kết nối' : 'Worker chưa sẵn sàng')->status($status === 'ready' ? 'success' : 'warning')->send();
                }),
            Action::make('diagnostic')->label('Tạo link kiểm thử')->icon('heroicon-o-link')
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
                ->visible(fn (): bool => ! $this->active())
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
                    Cache::forget(ShopeeBrowserShortlinkClient::ACTIVE_KEY);
                    Notification::make()->title('Đã tắt Browser Worker')->success()->send();
                }),
        ];
    }
}

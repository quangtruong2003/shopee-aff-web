<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\ShopeeProductMetadataService;
use App\Services\TelegramBotService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class ManageSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Cấu hình hệ thống';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Cài đặt hệ thống';

    protected static ?string $title = 'Cài đặt hệ thống';

    protected static ?string $slug = 'manage-settings';

    protected string $view = 'filament.pages.manage-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public ?string $lastReconciledAt = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $telegramStatus = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $dataApiStatus = null;

    public function mount(): void
    {
        $setting = AppSetting::current(fresh: true);

        $this->lastReconciledAt = $setting->last_reconciled_at?->format('d/m/Y H:i:s');
        $this->fillFormFromSetting($setting);
    }

    public function form(Schema $schema): Schema
    {
        $defaultWebhookUrl = rtrim((string) config('app.url', ''), '/').'/api/telegram/webhook';
        $defaultGoogleCallback = rtrim((string) config('app.url', ''), '/').'/auth/google/callback';

        return $schema
            ->components([
                Section::make('Thương hiệu & Hỗ trợ')
                    ->description('Hiển thị trên giao diện người dùng, tiêu đề trang và liên kết chăm sóc khách hàng.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('brand_name')
                            ->label('Tên thương hiệu')
                            ->placeholder('Shopee Cashback')
                            ->required()
                            ->maxLength(120),

                        TextInput::make('brand_slogan')
                            ->label('Khẩu hiệu (Slogan)')
                            ->placeholder('Hoàn tiền Shopee minh bạch — rút tiền nhanh về ngân hàng')
                            ->maxLength(255),

                        TextInput::make('support_url')
                            ->label('Link CSKH / Báo thiếu đơn')
                            ->placeholder('https://t.me/your_support_handle')
                            ->url()
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ]),

                Section::make('Cấu hình Bot Telegram')
                    ->description('Dán Bot Token lấy từ @BotFather tại đây (lưu mã hóa trong CSDL, không cần sửa file .env).')
                    ->columns(2)
                    ->schema([
                        TextInput::make('telegram_bot_token')
                            ->label('Telegram Bot Token')
                            ->password()
                            ->revealable()
                            ->placeholder('1234567890:AAHxxxxxxxxxxxxxxxxxxxxxxxxxxxx')
                            ->helperText('Tạo bot qua @BotFather bằng lệnh /newbot rồi dán token vào đây và bấm Lưu.')
                            ->maxLength(255),

                        TextInput::make('telegram_bot_username')
                            ->label('Username Bot Telegram')
                            ->prefix('@')
                            ->placeholder('YourShopeeCashbackBot')
                            ->helperText('Tự động điền khi bấm "Kiểm tra Bot & Lấy Username". Không cần nhập ký tự @.')
                            ->maxLength(100),

                        TextInput::make('telegram_webhook_secret')
                            ->label('Webhook Secret Token')
                            ->password()
                            ->revealable()
                            ->placeholder('Bấm nút tạo mã ngẫu nhiên ở bên phải')
                            ->helperText('Bảo vệ endpoint /api/telegram/webhook khỏi request giả mạo (chỉ gồm A-Z, a-z, 0-9, _, -).')
                            ->maxLength(256)
                            ->regex('/^[A-Za-z0-9_-]*$/')
                            ->suffixAction(
                                Action::make('generateWebhookSecret')
                                    ->label('Tạo mã')
                                    ->icon(Heroicon::OutlinedSparkles)
                                    ->action(function (): void {
                                        $this->data['telegram_webhook_secret'] = Str::random(40);
                                        Notification::make()
                                            ->title('Đã tạo Webhook Secret mới')
                                            ->body('Bấm "Lưu cài đặt" để lưu và dùng khi đăng ký Webhook.')
                                            ->info()
                                            ->send();
                                    })
                            ),

                        TextInput::make('telegram_webhook_url')
                            ->label('URL Webhook tùy chỉnh (tùy chọn)')
                            ->placeholder($defaultWebhookUrl)
                            ->url()
                            ->maxLength(500)
                            ->helperText("Để trống sẽ tự dùng: {$defaultWebhookUrl}. Khi chạy local Herd muốn test webhook có thể dán URL HTTPS từ herd share / Cloudflare Tunnel."),

                        Textarea::make('telegram_welcome_message')
                            ->label('Lời chào tùy chỉnh khi khách bấm /start (tùy chọn)')
                            ->rows(4)
                            ->placeholder("Để trống để dùng mẫu hướng dẫn mặc định.\nBiến hỗ trợ: {brand}, {rate}, {code}, {name}")
                            ->helperText('Hỗ trợ biến tự động: {brand} (tên web), {rate} (% hoàn tiền), {code} (mã u<id>), {name} (tên khách).')
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),

                Section::make('Chính sách hoàn tiền')
                    ->description('Tỷ lệ hoàn tiền mặc định áp dụng khi tạo link mới (các đơn đã khóa tỷ lệ sẽ không bị thay đổi).')
                    ->columns(2)
                    ->schema([
                        TextInput::make('default_cashback_rate')
                            ->label('Tỷ lệ hoàn tiền mặc định (%)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->required()
                            ->helperText('Ví dụ: 70 nghĩa là hoàn 70% hoa hồng ròng Shopee cho thành viên.'),

                        Toggle::make('auto_unlock_completed')
                            ->label('Tự động mở khóa tiền khi đơn Hoàn thành')
                            ->helperText('Bật: tự chuyển sang ví Khả dụng lúc Import. Tắt: chuyển trạng thái "Chờ chốt kỳ" để Admin duyệt mở khóa theo kỳ.')
                            ->inline(false),
                    ]),

                Section::make('Hạn mức rút tiền & Chuyển khoản')
                    ->description('Cấu hình hạn mức 2 tầng (lần rút đầu tiên và các lần tiếp theo), phí rút và tiền tố mã chuyển khoản.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('first_withdrawal_min_vnd')
                            ->label('Hạn mức rút lần đầu (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(1000)
                            ->suffix('VNĐ')
                            ->required()
                            ->default(50000),

                        TextInput::make('subsequent_withdrawal_min_vnd')
                            ->label('Hạn mức rút các lần sau (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(1000)
                            ->suffix('VNĐ')
                            ->required()
                            ->default(10000),

                        TextInput::make('withdrawal_fee_vnd')
                            ->label('Phí rút tiền (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->suffix('VNĐ')
                            ->required()
                            ->default(0)
                            ->helperText('Nhập 0 để miễn phí rút tiền.'),

                        TextInput::make('bank_transfer_prefix')
                            ->label('Tiền tố nội dung chuyển khoản')
                            ->placeholder('HOANTIEN')
                            ->required()
                            ->maxLength(16)
                            ->regex('/^[A-Za-z0-9]+$/')
                            ->helperText('Chỉ gồm chữ cái không dấu và số, tự động chuyển IN HOA (VD: HOANTIEN -> HOANTIEN123).'),
                    ]),

                Section::make('Đăng nhập Google OAuth (tùy chọn)')
                    ->description('Điền Client ID & Client Secret để bật nút "Tiếp tục với Google" trên trang Đăng nhập/Đăng ký (để trống sẽ tự ẩn nút).')
                    ->collapsed()
                    ->columns(2)
                    ->schema([
                        TextInput::make('google_client_id')
                            ->label('Google Client ID')
                            ->placeholder('xxxxxxxx.apps.googleusercontent.com')
                            ->maxLength(255),

                        TextInput::make('google_client_secret')
                            ->label('Google Client Secret')
                            ->password()
                            ->revealable()
                            ->placeholder('GOCSPX-xxxxxxxxxxxxxxxx')
                            ->maxLength(255),

                        TextInput::make('google_redirect_uri')
                            ->label('Authorized Redirect URI (tùy chọn)')
                            ->placeholder($defaultGoogleCallback)
                            ->url()
                            ->maxLength(500)
                            ->helperText("Mặc định dùng: {$defaultGoogleCallback} — hãy khai báo đúng URL này trong Google Cloud Console.")
                            ->columnSpanFull(),
                    ]),

                Section::make('Lấy Tên, Ảnh & Giá sản phẩm (Shopee Data API / Open API)')
                    ->description('Để hiển thị đầy đủ Tên sản phẩm, Giá bán, Đánh giá sao & Hoa hồng dự kiến ngay cả khi khách dán link rút gọn s.shopee.vn trên Web & Telegram. Hệ thống ưu tiên Shopee Open API chính chủ (nếu có), sau đó tự động dùng Product Data API (addlivetag.com).')
                    ->columns(2)
                    ->schema([
                        TextInput::make('shopee_data_api_key')
                            ->label('Shopee Data API Key (addlivetag.com — Miễn phí, dùng ngay)')
                            ->password()
                            ->revealable()
                            ->placeholder('Dán X-API-Key tạo miễn phí tại https://addlivetag.com')
                            ->helperText('Chưa có Shopee Open API? Đăng nhập addlivetag.com → mục API Key để lấy key cá nhân miễn phí rồi dán vào đây, sau đó bấm "Kiểm tra Data API sản phẩm".')
                            ->maxLength(255),

                        TextInput::make('shopee_data_api_url')
                            ->label('URL Product Data API (tùy chọn)')
                            ->placeholder(AppSetting::DEFAULT_SHOPEE_DATA_API_URL)
                            ->url()
                            ->helperText('Để trống sẽ tự dùng mặc định: '.AppSetting::DEFAULT_SHOPEE_DATA_API_URL)
                            ->maxLength(500),

                        TextInput::make('shopee_open_api_app_id')
                            ->label('Shopee Open API App ID (chính chủ — tùy chọn)')
                            ->placeholder('173xxxxxxx')
                            ->helperText('Chỉ cần điền khi tài khoản đã được Shopee duyệt Affiliate Open API.')
                            ->maxLength(64),

                        TextInput::make('shopee_open_api_secret')
                            ->label('Shopee Open API Secret (chính chủ — tùy chọn)')
                            ->password()
                            ->revealable()
                            ->placeholder('Nhập Secret từ mục Open API trên affiliate.shopee.vn')
                            ->maxLength(255),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $setting = $this->persistSettings();
        $this->fillFormFromSetting($setting);

        Notification::make()
            ->title('Đã lưu cài đặt hệ thống')
            ->body('Các cấu hình (bao gồm Bot Telegram & Google OAuth) đã được lưu và áp dụng ngay lập tức.')
            ->success()
            ->send();
    }

    public function testTelegramBot(): void
    {
        $setting = $this->persistSettings();
        $botService = app(TelegramBotService::class);

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa nhập Telegram Bot Token')
                ->body('Hãy dán Bot Token từ @BotFather vào ô Telegram Bot Token rồi thử lại.')
                ->warning()
                ->send();

            return;
        }

        try {
            $res = $botService->getMe();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Không kết nối được Telegram API')
                ->body($e->getMessage())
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
            $setting->telegram_bot_username = $username;
            $setting->save();
            $this->fillFormFromSetting($setting->fresh());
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
            ->body($username !== '' ? "Đã tự động điền Username @{$username} và lưu vào hệ thống." : 'Bot hoạt động bình thường.')
            ->success()
            ->send();
    }

    public function syncTelegramCommands(): void
    {
        $this->persistSettings();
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
            Notification::make()
                ->title('Lỗi đồng bộ Menu lệnh')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        if (! empty($res['ok'])) {
            Notification::make()
                ->title('Đã đồng bộ Menu lệnh Telegram')
                ->body('Khách hàng đã có thể bấm nút Menu (/) để chọn nhanh /start, /vi, /don, /rut, /web, /myid.')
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

    public function registerTelegramWebhook(): void
    {
        $setting = $this->persistSettings();
        $botService = app(TelegramBotService::class);

        if ($botService->botToken() === '') {
            Notification::make()
                ->title('Chưa cấu hình Telegram Bot Token')
                ->warning()
                ->send();

            return;
        }

        // Auto-generate a strong webhook secret if admin left it empty.
        $secret = $setting->effectiveTelegramWebhookSecret();
        if ($secret === '') {
            $secret = Str::random(40);
            $setting->telegram_webhook_secret = $secret;
            $setting->save();
            $this->fillFormFromSetting($setting->fresh());
        }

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
            $res = $botService->setWebhook($webhookUrl, $secret, false);
        } catch (Throwable $e) {
            Notification::make()
                ->title('Lỗi đăng ký Webhook')
                ->body($e->getMessage())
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

    public function checkTelegramWebhook(): void
    {
        $this->persistSettings();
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
            Notification::make()
                ->title('Không kiểm tra được Webhook')
                ->body($e->getMessage())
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

    public function deleteTelegramWebhook(): void
    {
        $this->persistSettings();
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
            Notification::make()
                ->title('Lỗi xóa Webhook')
                ->body($e->getMessage())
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

    public function testShopeeDataApi(string $sampleItemId = '1589295236'): void
    {
        $setting = $this->persistSettings();
        $this->fillFormFromSetting($setting);

        if (! $setting->isShopeeDataApiConfigured()) {
            Notification::make()
                ->title('Chưa nhập Shopee Data API Key')
                ->body('Hãy tạo API Key miễn phí tại addlivetag.com rồi dán vào ô "Shopee Data API Key" trước khi kiểm tra.')
                ->warning()
                ->send();

            return;
        }

        $res = app(ShopeeProductMetadataService::class)->testDataApiConnection($sampleItemId, $setting);

        if (! $res['ok'] || ! is_array($res['data'])) {
            $this->dataApiStatus = [
                'ok' => false,
                'error' => $res['message'],
                'endpoint' => $setting->effectiveShopeeDataApiUrl(),
                'checked_at' => now()->format('H:i:s d/m/Y'),
            ];

            Notification::make()
                ->title('Kiểm tra Product Data API thất bại')
                ->body($res['message'])
                ->danger()
                ->send();

            return;
        }

        $product = $res['data'];
        $priceFormatted = ! empty($product['product_price_vnd'])
            ? '₫'.number_format((int) $product['product_price_vnd'], 0, ',', '.')
            : null;

        $this->dataApiStatus = [
            'ok' => true,
            'endpoint' => $setting->effectiveShopeeDataApiUrl(),
            'product_name' => $product['product_name'] ?? 'Sản phẩm mẫu',
            'price_formatted' => $priceFormatted,
            'rating' => $product['product_rating'] ?? null,
            'sales' => $product['product_sales'] ?? null,
            'checked_at' => now()->format('H:i:s d/m/Y'),
        ];

        Notification::make()
            ->title('Kết nối Product Data API thành công!')
            ->body('Đã lấy thử: '.($product['product_name'] ?? 'OK').($priceFormatted ? " ({$priceFormatted})" : '').'. Web & Bot Telegram sẽ tự động hiển thị tên/giá sản phẩm cho mọi link Shopee mới!')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendTestTelegram')
                ->label('Gửi tin nhắn test Bot')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->form([
                    TextInput::make('chat_id')
                        ->label('Telegram Chat ID nhận tin test')
                        ->helperText('Nhắn /myid cho bot của bạn để lấy số Telegram ID (hoặc tự điền nếu tài khoản Admin đã liên kết Telegram).')
                        ->default(fn () => auth()->user()?->telegram_id ? (string) auth()->user()->telegram_id : null)
                        ->required()
                        ->regex('/^-?\d+$/'),
                ])
                ->action(function (array $data): void {
                    $setting = $this->persistSettings();
                    $botService = app(TelegramBotService::class);

                    if ($botService->botToken() === '') {
                        Notification::make()
                            ->title('Chưa có Telegram Bot Token')
                            ->warning()
                            ->send();

                        return;
                    }

                    $res = $botService->sendMessage(
                        $data['chat_id'],
                        "✅ <b>Kết nối Bot Telegram thành công!</b>\n\n"
                        ."• Hệ thống: <b>{$setting->brand_name}</b>\n"
                        .'• Thời gian: <code>'.now()->format('H:i:s d/m/Y').'</code>'
                    );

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

    private function persistSettings(): AppSetting
    {
        $state = $this->form->getState();

        $botUsername = ltrim(trim((string) ($state['telegram_bot_username'] ?? '')), '@');
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($state['bank_transfer_prefix'] ?? '')) ?? '');
        if ($prefix === '') {
            $prefix = 'HOANTIEN';
        }

        $setting = AppSetting::current(fresh: true);
        $setting->fill([
            'brand_name' => trim((string) $state['brand_name']),
            'brand_slogan' => filled($state['brand_slogan'] ?? null) ? trim((string) $state['brand_slogan']) : null,
            'support_url' => filled($state['support_url'] ?? null) ? trim((string) $state['support_url']) : null,
            'telegram_bot_username' => $botUsername !== '' ? $botUsername : null,
            'telegram_bot_token' => filled($state['telegram_bot_token'] ?? null) ? trim((string) $state['telegram_bot_token']) : null,
            'telegram_webhook_secret' => filled($state['telegram_webhook_secret'] ?? null) ? trim((string) $state['telegram_webhook_secret']) : null,
            'telegram_webhook_url' => filled($state['telegram_webhook_url'] ?? null) ? trim((string) $state['telegram_webhook_url']) : null,
            'telegram_welcome_message' => filled($state['telegram_welcome_message'] ?? null) ? trim((string) $state['telegram_welcome_message']) : null,
            'google_client_id' => filled($state['google_client_id'] ?? null) ? trim((string) $state['google_client_id']) : null,
            'google_client_secret' => filled($state['google_client_secret'] ?? null) ? trim((string) $state['google_client_secret']) : null,
            'google_redirect_uri' => filled($state['google_redirect_uri'] ?? null) ? trim((string) $state['google_redirect_uri']) : null,
            'shopee_open_api_app_id' => filled($state['shopee_open_api_app_id'] ?? null) ? trim((string) $state['shopee_open_api_app_id']) : null,
            'shopee_open_api_secret' => filled($state['shopee_open_api_secret'] ?? null) ? trim((string) $state['shopee_open_api_secret']) : null,
            'shopee_data_api_url' => filled($state['shopee_data_api_url'] ?? null) ? trim((string) $state['shopee_data_api_url']) : null,
            'shopee_data_api_key' => filled($state['shopee_data_api_key'] ?? null) ? trim((string) $state['shopee_data_api_key']) : null,
            'default_cashback_rate' => (int) $state['default_cashback_rate'],
            'auto_unlock_completed' => (bool) ($state['auto_unlock_completed'] ?? false),
            'first_withdrawal_min_vnd' => (int) $state['first_withdrawal_min_vnd'],
            'subsequent_withdrawal_min_vnd' => (int) $state['subsequent_withdrawal_min_vnd'],
            'withdrawal_fee_vnd' => (int) $state['withdrawal_fee_vnd'],
            'bank_transfer_prefix' => substr($prefix, 0, 16),
        ]);
        $setting->save();

        return $setting;
    }

    private function fillFormFromSetting(AppSetting $setting): void
    {
        $this->form->fill([
            'brand_name' => $setting->brand_name,
            'brand_slogan' => $setting->brand_slogan,
            'support_url' => $setting->support_url,
            'telegram_bot_username' => $setting->telegram_bot_username,
            'telegram_bot_token' => $setting->telegram_bot_token,
            'telegram_webhook_secret' => $setting->telegram_webhook_secret,
            'telegram_webhook_url' => $setting->telegram_webhook_url,
            'telegram_welcome_message' => $setting->telegram_welcome_message,
            'google_client_id' => $setting->google_client_id,
            'google_client_secret' => $setting->google_client_secret,
            'google_redirect_uri' => $setting->google_redirect_uri,
            'shopee_open_api_app_id' => $setting->shopee_open_api_app_id,
            'shopee_open_api_secret' => $setting->shopee_open_api_secret,
            'shopee_data_api_url' => $setting->shopee_data_api_url,
            'shopee_data_api_key' => $setting->shopee_data_api_key,
            'default_cashback_rate' => $setting->default_cashback_rate,
            'auto_unlock_completed' => (bool) $setting->auto_unlock_completed,
            'first_withdrawal_min_vnd' => $setting->first_withdrawal_min_vnd,
            'subsequent_withdrawal_min_vnd' => $setting->subsequent_withdrawal_min_vnd,
            'withdrawal_fee_vnd' => $setting->withdrawal_fee_vnd,
            'bank_transfer_prefix' => $setting->bank_transfer_prefix,
        ]);
    }
}

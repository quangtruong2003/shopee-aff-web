<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Models\AppSetting;
use App\Services\AddLiveTagClient;
use App\Services\ShopeeProductMetadataService;
use App\Services\TelegramBotService;
use App\Services\TransactionalEmail;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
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

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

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

    /** @var array<string, string> */
    #[Locked]
    public array $dataApiKeyChecks = [];

    public static function getNavigationItems(): array
    {
        $items = parent::getNavigationItems();
        foreach ([
            'general' => 'Thương hiệu',
            'telegram' => 'Telegram',
            'cashback' => 'Hoàn tiền',
            'withdrawals' => 'Rút tiền',
            'security' => 'Bảo mật & phiên đăng nhập',
            'google' => 'Google OAuth',
            'shopee' => 'API Shopee',
            'vouchers' => 'Voucher',
            'email' => 'Email Resend',
        ] as $section => $label) {
            $items[] = NavigationItem::make($label)
                ->group(static::getNavigationGroup())
                ->parentItem(static::class)
                ->url(static::getUrl(['section' => $section]))
                ->activeWhen(fn (): bool => request()->routeIs(static::getRouteName()) && request()->query('section') === $section);
        }

        return $items;
    }

    private static function credentialField(string $name): TextInput
    {
        return TextInput::make($name)
            ->password()
            ->revealable()
            ->extraAlpineAttributes(['x-init' => 'isPasswordRevealed = true'])
            ->copyable()
            ->autocomplete('off')
            ->extraInputAttributes(['spellcheck' => 'false', 'autocapitalize' => 'off']);
    }

    public function confirmSettingsAction(): Action
    {
        return Action::make('confirmSettings')
            ->modalHeading(fn (array $arguments): string => match ($arguments['operation'] ?? '') {
                'deleteTelegramWebhook' => 'Xóa Webhook Telegram',
                'registerTelegramWebhook' => 'Đăng ký Webhook Telegram',
                default => 'Xác nhận thao tác quản trị',
            })
            ->modalDescription('Nhập mật khẩu quản trị hiện tại để lưu cấu hình và thực hiện thao tác đã chọn.')
            ->modalSubmitActionLabel('Xác nhận')
            ->schema([AdminStepUp::passwordField()->dehydrated(true)])
            ->action(function (array $data, array $arguments): void {
                $operation = $arguments['operation'] ?? '';
                abort_unless(in_array($operation, ['save', 'testTelegramBot', 'syncTelegramCommands', 'registerTelegramWebhook', 'checkTelegramWebhook', 'deleteTelegramWebhook', 'testShopeeDataApi'], true), 403);
                $this->data['confirmation_password'] = $data['confirmation_password'];
                try {
                    $this->{$operation}();
                } finally {
                    $this->data['confirmation_password'] = null;
                }
            });
    }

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
                Tabs::make('Nhóm cài đặt')->key('settings')->persistTabInQueryString('section')->tabs([
                    Tab::make('Thương hiệu')->key('general')->schema([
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
                    ]),
                    Tab::make('Telegram')->key('telegram')->schema([
                        Section::make('Cấu hình Bot Telegram')
                            ->description('Dán Bot Token lấy từ @BotFather tại đây (lưu mã hóa trong CSDL, không cần sửa file .env).')
                            ->columns(2)
                            ->schema([
                                static::credentialField('telegram_bot_token')
                                    ->label('Telegram Bot Token')
                                    ->placeholder('1234567890:AAHxxxxxxxxxxxxxxxxxxxxxxxxxxxx')
                                    ->helperText('Tạo bot qua @BotFather bằng lệnh /newbot rồi dán token vào đây và bấm Lưu.')
                                    ->maxLength(255),

                                TextInput::make('telegram_bot_username')
                                    ->label('Username Bot Telegram')
                                    ->prefix('@')
                                    ->placeholder('YourShopeeCashbackBot')
                                    ->helperText('Tự động điền khi bấm "Kiểm tra Bot & Lấy Username". Không cần nhập ký tự @.')
                                    ->maxLength(100),

                                static::credentialField('telegram_webhook_secret')
                                    ->label('Webhook Secret Token')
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
                        View::make('filament.partials.telegram-settings-actions')->columnSpanFull(),
                    ]),
                    Tab::make('Hoàn tiền')->key('cashback')->schema([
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
                    ]),
                    Tab::make('Rút tiền')->key('withdrawals')->schema([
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

                                TextInput::make('bank_cooldown_hours')
                                    ->label('Giờ chờ sau khi đổi ngân hàng (0 = rút ngay)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(168)
                                    ->suffix('giờ')
                                    ->required()
                                    ->default(0)
                                    ->helperText('Mặc định 0: thêm/đổi số tài khoản xong rút luôn. Đặt 24 nếu muốn giữ thời gian chờ cũ.'),
                            ]),
                    ]),
                    Tab::make('Bảo mật & phiên đăng nhập')->key('security')->schema([
                        Section::make('Xác minh lại & thời gian đăng nhập')
                            ->description('Bảo mật tài khoản khách hàng: xác minh lại ở hồ sơ/ngân hàng, xác minh khi rút tiền, và thời gian đăng nhập. Chỉnh tại đây, không cần sửa code hay env.')
                            ->columns(1)
                            ->schema([
                                Toggle::make('profile_reauth_required')
                                    ->label('Bắt xác minh lại ở hồ sơ / ngân hàng / bảo mật')
                                    ->helperText('Tắt (mặc định): không hiện popup xác minh mật khẩu/Google/Telegram ở hồ sơ và thêm ngân hàng. Bật: khôi phục xác minh 5 phút như trước.')
                                    ->inline(false),

                                Toggle::make('withdrawal_otp_required')
                                    ->label('Bắt xác minh khi rút tiền (OTP / Google)')
                                    ->helperText('Bật (mặc định): Google xác minh lại qua Google, Telegram nhận OTP qua bot, email nhận OTP qua email. Tắt: rút không cần bước xác minh này.')
                                    ->inline(false),

                                TextInput::make('session_lifetime_minutes')
                                    ->label('Thời gian đăng nhập (phút)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(525600)
                                    ->suffix('phút')
                                    ->required()
                                    ->default(43200)
                                    ->helperText('43200 phút = 30 ngày, tự gia hạn khi còn dùng. Chỉnh tại đây, không cần sửa env (SESSION_LIFETIME chỉ là dự phòng khi chưa có setting). Áp dụng từ lần tải trang tiếp theo.'),
                            ]),
                    ]),
                    Tab::make('Google OAuth')->key('google')->schema([
                        Section::make('Đăng nhập Google OAuth (tùy chọn)')
                            ->description('Điền Client ID & Client Secret để bật nút "Tiếp tục với Google" trên trang Đăng nhập/Đăng ký (để trống sẽ tự ẩn nút).')
                            ->columns(2)
                            ->schema([
                                TextInput::make('google_client_id')
                                    ->label('Google Client ID')
                                    ->placeholder('xxxxxxxx.apps.googleusercontent.com')
                                    ->maxLength(255),

                                static::credentialField('google_client_secret')
                                    ->label('Google Client Secret')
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
                    ]),
                    Tab::make('API Shopee')->key('shopee')->schema([
                        Section::make('Dữ liệu sản phẩm & API Shopee (AddLiveTag + Open API)')
                            ->description('Hệ thống ưu tiên Shopee Affiliate Open API chính chủ nếu đã cấu hình, sau đó tự động dùng trọn bộ API từ addlivetag.com (Product Data, Lịch sử giá, Săn deal Offers, Rút gọn link, Đồng bộ đơn hàng, Phân tích thị trường & Giỏ Live).')
                            ->columns(2)
                            ->schema([
                                Section::make('API Key AddLiveTag')
                                    ->description('Tất cả key hợp lệ chia đều lượt tra cứu dữ liệu (Round Robin). Key chính vẫn dùng riêng cho rút gọn link và đồng bộ đơn theo tài khoản Affiliate.')
                                    ->columns(1)
                                    ->columnSpanFull()
                                    ->schema([
                                        static::credentialField('shopee_data_api_key')
                                            ->label('Key chính')
                                            ->trim()
                                            ->maxLength(255)
                                            ->placeholder('Nhập X-API-Key')
                                            ->suffixAction($this->dataKeyTestAction())
                                            ->helperText(fn (TextInput $component): string => $this->dataKeyCheckText((string) $component->getState(), 'Dùng cho mọi chức năng AddLiveTag.')),

                                        Repeater::make('shopee_data_api_extra_keys')
                                            ->label('Key bổ sung')
                                            ->simple(static::credentialField('key')
                                                ->label('X-API-Key')
                                                ->trim()
                                                ->required()
                                                ->regex('/\A[!-~]+\z/')
                                                ->maxLength(255)
                                                ->placeholder('Nhập X-API-Key bổ sung')
                                                ->suffixAction($this->dataKeyTestAction())
                                                ->helperText(fn (TextInput $component): string => $this->dataKeyCheckText((string) $component->getState(), 'Chưa kiểm tra')))
                                            ->defaultItems(0)
                                            ->maxItems(10)
                                            ->reorderable(false)
                                            ->addActionLabel('Thêm key bổ sung')
                                            ->helperText('Mỗi key đang hoạt động nhận một lượt theo vòng. Key gặp HTTP 429 được tạm nghỉ theo Retry-After; các key còn lại chia đều lượt. Kiểm tra từng key không lưu cài đặt và có thể sử dụng hạn mức API.'),

                                        TextInput::make('shopee_data_api_url')
                                            ->label('URL Product Data API (tùy chọn)')
                                            ->placeholder(AppSetting::DEFAULT_SHOPEE_DATA_API_URL)
                                            ->url()
                                            ->helperText('Để trống để dùng endpoint mặc định.')
                                            ->maxLength(500),
                                    ]),

                                TextInput::make('shopee_data_api_base_rate')
                                    ->label('Tier % Hoa hồng Sàn của tài khoản (base_rate — tùy chọn)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(50)
                                    ->step('0.01')
                                    ->suffix('%')
                                    ->placeholder('VD: 8 hoặc 3.5')
                                    ->helperText('Giúp chuẩn hóa % hoa hồng Sàn trên thẻ sản phẩm & biểu đồ lịch sử hoa hồng theo đúng tier tài khoản affiliate của bạn.'),

                                TextInput::make('shopee_data_api_cap_vnd')
                                    ->label('Trần Hoa hồng Sàn VNĐ (cap — tùy chọn)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(500000)
                                    ->suffix('VNĐ')
                                    ->placeholder('40000')
                                    ->helperText('Trần hoa hồng Sàn mỗi đơn (mặc định 40.000đ, ví dụ nhập 20000 nếu tier tài khoản trần 20k). Không ảnh hưởng HH Xtra.'),

                                Toggle::make('shopee_shortlink_enabled')
                                    ->label('Tạo link rút gọn s.shopee.vn qua AddLiveTag')
                                    ->helperText('Cần gắn cookie affiliate trên addlivetag.com. Khi bật sẽ tự tạo link ngắn s.shopee.vn/xxxx kèm sub1..sub5 và tự động quay về link an_redir nếu cookie hết hạn hoặc gặp giới hạn 429.')
                                    ->inline(false),

                                TextInput::make('shopee_shortlink_aff_id')
                                    ->label('Affiliate ID dùng cho link rút gọn (tùy chọn)')
                                    ->placeholder('Để trống = tài khoản còn cookie đầu tiên')
                                    ->helperText('Chỉ cần điền nếu tài khoản addlivetag.com có nhiều cookie affiliate và bạn muốn chỉ định 1 Affiliate ID cụ thể.')
                                    ->maxLength(32),

                                TextInput::make('shopee_open_api_app_id')
                                    ->label('Shopee Open API App ID (Chính chủ — ưu tiên #1 khi có)')
                                    ->placeholder('173xxxxxxx')
                                    ->helperText('Dự phòng cho sau này khi tài khoản được Shopee duyệt Affiliate Open API.')
                                    ->maxLength(64),

                                static::credentialField('shopee_open_api_secret')
                                    ->label('Shopee Open API Secret (Chính chủ — tùy chọn)')
                                    ->placeholder('Nhập Secret từ mục Open API trên affiliate.shopee.vn')
                                    ->maxLength(255),
                            ]),
                    ]),
                    Tab::make('Voucher')->key('vouchers')->schema([
                        Section::make('Kho voucher Shopee')
                            ->description('Chỉ bật nguồn khi đã xác nhận quyền sử dụng dữ liệu. Không sử dụng affiliate link của nhà cung cấp voucher.')
                            ->columns(2)
                            ->schema([
                                static::credentialField('accesstrade_api_token')
                                    ->label('ACCESSTRADE API Access Token')
                                    ->maxLength(500)
                                    ->helperText('Token được mã hóa khi lưu. Để trống nếu chưa có.'),
                                TextInput::make('accesstrade_shopee_merchant')
                                    ->label('Shopee Merchant ID (tùy chọn)')
                                    ->maxLength(100)
                                    ->helperText('Để trống để tự tìm Shopee trong danh sách nhà cung cấp.'),
                                Toggle::make('addlivetag_vouchers_enabled')
                                    ->label('Bật nguồn voucher AddLiveTag')
                                    ->helperText('Chỉ bật khi được phép sử dụng. Nguồn chỉ có mã, không xác minh thời hạn.')
                                    ->inline(false),
                            ]),
                    ]),
                    Tab::make('Email Resend')->key('email')->schema([
                        Section::make('Email giao dịch Resend')
                            ->description('Dùng API key có quyền Sending access. Mỗi team Resend cần xác minh tên miền gửi của nhóm tương ứng.')
                            ->schema([
                                $this->resendKeyField('primary', 'Khóa gửi chính', 'from_address'),
                                $this->resendKeyField('backup', 'Khóa gửi dự phòng', 'backup_from_address'),
                                Toggle::make('replace_resend_api_keys')
                                    ->label('Thay danh sách API key đã lưu')
                                    ->helperText('Bật tùy chọn này để thay bằng các khóa vừa nhập. Bật và để danh sách trống để xóa cấu hình Resend.')
                                    ->inline(false),
                            ]),
                    ]),
                ])->columnSpanFull(),
                Section::make('Xác nhận lưu thay đổi')
                    ->extraAttributes(['class' => 'admin-step-up-inline'])
                    ->description('Nhập lại mật khẩu quản trị để lưu. Bảo vệ các secret cấu hình hệ thống khi phiên quản trị bị chiếm.')
                    ->schema([
                        AdminStepUp::passwordField(),
                    ]),
            ])
            ->statePath('data');
    }

    private function resendKeyField(string $group, string $label, string $address): Repeater
    {
        return Repeater::make('new_resend_'.$group.'_api_keys')
            ->label($label)
            ->simple(TextInput::make('key')
                ->label('API key')
                ->password()
                ->autocomplete('off')
                ->trim()
                ->required()
                ->regex('/\Are_[A-Za-z0-9_-]{8,252}\z/')
                ->maxLength(255))
            ->defaultItems(0)
            ->maxItems(TransactionalEmail::MAX_RESEND_KEYS)
            ->addActionLabel('Thêm API key')
            ->helperText(fn (): string => sprintf(
                'Địa chỉ gửi %s. Đã lưu %d khóa.',
                config('services.resend.'.$address),
                count(AppSetting::current()->resend_api_keys[$group] ?? []),
            ));
    }

    private function dataKeyTestAction(): Action
    {
        return Action::make('testDataKey')
            ->label('Kiểm tra')
            ->icon(Heroicon::OutlinedSignal)
            ->color('gray')
            ->button()
            ->outlined()
            ->tooltip('Kiểm tra riêng key này, không lưu cấu hình')
            ->action(function (Action $action): void {
                $component = $action->getSchemaComponent();

                if ($component instanceof TextInput) {
                    $this->checkDataKey((string) $component->getState());
                }
            });
    }

    private function dataKeyCheckText(string $key, string $fallback): string
    {
        return $this->dataApiKeyChecks[$this->dataKeyCheckId($key)] ?? $fallback;
    }

    private function dataKeyCheckId(string $key): string
    {
        return hash('sha256', trim($key)."\0".trim((string) ($this->data['shopee_data_api_url'] ?? ''))."\0".(string) ($this->data['shopee_data_api_base_rate'] ?? '')."\0".(string) ($this->data['shopee_data_api_cap_vnd'] ?? ''));
    }

    private function checkDataKey(string $key): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        $key = trim($key);
        if ($key === '' || strlen($key) > 255 || ! preg_match('/\A[!-~]+\z/', $key)) {
            Notification::make()->title('Nhập API key hợp lệ trước khi kiểm tra.')->warning()->send();

            return;
        }

        $settings = new AppSetting([
            'shopee_data_api_url' => trim((string) ($this->data['shopee_data_api_url'] ?? '')) ?: null,
            'shopee_data_api_base_rate' => is_numeric($this->data['shopee_data_api_base_rate'] ?? null) ? (float) $this->data['shopee_data_api_base_rate'] : null,
            'shopee_data_api_cap_vnd' => is_numeric($this->data['shopee_data_api_cap_vnd'] ?? null) ? (int) $this->data['shopee_data_api_cap_vnd'] : null,
        ]);

        $started = hrtime(true);
        $result = app(AddLiveTagClient::class)->getProductData('1589295236', $settings, onlyApiKey: $key);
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
                ->body('Hãy tạo API Key tại addlivetag.com rồi nhập key chính hoặc key bổ sung trước khi kiểm tra.')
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
            'category_name' => $product['category_name'] ?? null,
            'is_xtra' => (bool) ($product['is_xtra'] ?? false),
            'commission_rate' => $product['estimated_commission_rate'] ?? null,
            'seller_rate_percent' => $product['seller_rate_percent'] ?? null,
            'shopee_rate_percent' => $product['shopee_rate_percent'] ?? null,
            'data_source' => $product['data_source'] ?? null,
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
                    AdminStepUp::passwordField()->dehydrated(true),
                    TextInput::make('chat_id')
                        ->label('Telegram Chat ID nhận tin test')
                        ->helperText('Nhắn /myid cho bot của bạn để lấy số Telegram ID (hoặc tự điền nếu tài khoản Admin đã liên kết Telegram).')
                        ->default(fn () => auth()->user()?->telegram_id ? (string) auth()->user()->telegram_id : null)
                        ->required()
                        ->regex('/^-?\d+$/'),
                ])
                ->action(function (array $data): void {
                    $this->data['confirmation_password'] = $data['confirmation_password'];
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
        try {
            $state = $this->form->getState();
        } finally {
            $this->data['confirmation_password'] = null;
        }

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
            'accesstrade_api_token' => filled($state['accesstrade_api_token'] ?? null) ? trim((string) $state['accesstrade_api_token']) : null,
            'accesstrade_shopee_merchant' => filled($state['accesstrade_shopee_merchant'] ?? null) ? trim((string) $state['accesstrade_shopee_merchant']) : null,
            'addlivetag_vouchers_enabled' => (bool) ($state['addlivetag_vouchers_enabled'] ?? false),
            'shopee_data_api_extra_keys' => array_values(array_unique($state['shopee_data_api_extra_keys'] ?? [])) ?: null,
            'shopee_data_api_base_rate' => filled($state['shopee_data_api_base_rate'] ?? null) ? round((float) $state['shopee_data_api_base_rate'], 2) : null,
            'shopee_data_api_cap_vnd' => filled($state['shopee_data_api_cap_vnd'] ?? null) ? (int) $state['shopee_data_api_cap_vnd'] : null,
            'shopee_shortlink_enabled' => (bool) ($state['shopee_shortlink_enabled'] ?? false),
            'shopee_shortlink_aff_id' => filled($state['shopee_shortlink_aff_id'] ?? null) ? trim((string) $state['shopee_shortlink_aff_id']) : null,
            'default_cashback_rate' => (int) $state['default_cashback_rate'],
            'auto_unlock_completed' => (bool) ($state['auto_unlock_completed'] ?? false),
            'first_withdrawal_min_vnd' => (int) $state['first_withdrawal_min_vnd'],
            'subsequent_withdrawal_min_vnd' => (int) $state['subsequent_withdrawal_min_vnd'],
            'withdrawal_fee_vnd' => (int) $state['withdrawal_fee_vnd'],
            'bank_transfer_prefix' => substr($prefix, 0, 16),
            'profile_reauth_required' => (bool) ($state['profile_reauth_required'] ?? false),
            'bank_cooldown_hours' => max(0, min(168, (int) ($state['bank_cooldown_hours'] ?? 0))),
            'withdrawal_otp_required' => (bool) ($state['withdrawal_otp_required'] ?? true),
            'session_lifetime_minutes' => max(1, min(525600, (int) ($state['session_lifetime_minutes'] ?? 43200))),
        ]);
        $newResendKeys = [
            'primary' => $state['new_resend_primary_api_keys'] ?? [],
            'backup' => $state['new_resend_backup_api_keys'] ?? [],
        ];
        $replaceResendKeys = (bool) ($state['replace_resend_api_keys'] ?? false);
        if ($newResendKeys['primary'] === [] && $newResendKeys['backup'] === [] && ! $replaceResendKeys) {
            $setting->save();

            return $setting;
        }

        DB::transaction(function () use ($setting, $newResendKeys, $replaceResendKeys): void {
            $locked = AppSetting::query()->lockForUpdate()->findOrFail($setting->getKey());
            $storedKeys = $replaceResendKeys ? [] : ($locked->resend_api_keys ?? []);
            $keys = [];
            foreach ($newResendKeys as $group => $groupKeys) {
                $keys[$group] = array_values(array_unique([...($storedKeys[$group] ?? []), ...$groupKeys]));
            }
            $total = count($keys['primary']) + count($keys['backup']);
            if ($total > TransactionalEmail::MAX_RESEND_KEYS) {
                throw ValidationException::withMessages(['data.new_resend_primary_api_keys' => 'Tổng hai nhóm tối đa 5 API key Resend.']);
            }
            $setting->resend_api_keys = $total > 0 ? $keys : null;
            $setting->save();
        });
        AppSetting::clearCache();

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
            'shopee_data_api_extra_keys' => $setting->shopee_data_api_extra_keys ?? [],
            'new_resend_primary_api_keys' => [],
            'new_resend_backup_api_keys' => [],
            'replace_resend_api_keys' => false,
            'accesstrade_api_token' => $setting->accesstrade_api_token,
            'accesstrade_shopee_merchant' => $setting->accesstrade_shopee_merchant,
            'addlivetag_vouchers_enabled' => (bool) $setting->addlivetag_vouchers_enabled,
            'shopee_data_api_base_rate' => $setting->shopee_data_api_base_rate,
            'shopee_data_api_cap_vnd' => $setting->shopee_data_api_cap_vnd,
            'shopee_shortlink_enabled' => (bool) $setting->shopee_shortlink_enabled,
            'shopee_shortlink_aff_id' => $setting->shopee_shortlink_aff_id,
            'default_cashback_rate' => $setting->default_cashback_rate,
            'auto_unlock_completed' => (bool) $setting->auto_unlock_completed,
            'first_withdrawal_min_vnd' => $setting->first_withdrawal_min_vnd,
            'subsequent_withdrawal_min_vnd' => $setting->subsequent_withdrawal_min_vnd,
            'withdrawal_fee_vnd' => $setting->withdrawal_fee_vnd,
            'bank_transfer_prefix' => $setting->bank_transfer_prefix,
            'profile_reauth_required' => (bool) $setting->profile_reauth_required,
            'bank_cooldown_hours' => (int) ($setting->bank_cooldown_hours ?? 0),
            'withdrawal_otp_required' => $setting->withdrawal_otp_required === null ? true : (bool) $setting->withdrawal_otp_required,
            'session_lifetime_minutes' => (int) ($setting->session_lifetime_minutes ?? 43200),
        ]);
    }
}

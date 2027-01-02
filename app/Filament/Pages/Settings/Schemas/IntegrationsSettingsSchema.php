<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminSettingsLayout;
use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;

class IntegrationsSettingsSchema
{
    public const TELEGRAM_HEADER_ACTION_LABEL = 'Gửi tin nhắn test Bot';

    // The static Generate control always has this label and native sizing.
    // The authorized Action still owns its confirmation and mutation logic.
    public const TELEGRAM_WEBHOOK_GENERATE_CONTROL = ['size' => 'xs', 'label' => 'Tạo mã', 'keyline' => true];

    /**
     * Shared inert Telegram action layout. Only the authorized Filament View
     * uses operations, icons and colors. Loading receives layout geometry.
     */
    private const TELEGRAM_ACTION_GROUPS = [
        'bot' => [
            'title' => 'Kiểm tra & Menu lệnh',
            'size' => 'sm',
            'actions' => [
                ['operation' => 'testTelegramBot', 'label' => 'Kiểm tra Bot & Lấy Username', 'icon' => 'heroicon-o-signal', 'color' => 'gray', 'width' => 'long', 'keyline' => false],
                ['operation' => 'syncTelegramCommands', 'label' => 'Đồng bộ Menu lệnh', 'icon' => 'heroicon-o-bars-3-bottom-left', 'color' => 'gray', 'width' => 'medium', 'keyline' => false],
            ],
        ],
        'webhook' => [
            'title' => 'Quản lý Webhook',
            'size' => 'sm',
            'actions' => [
                ['operation' => 'registerTelegramWebhook', 'label' => 'Đăng ký Webhook (đã lưu)', 'icon' => 'heroicon-o-globe-alt', 'color' => 'info', 'width' => 'long', 'keyline' => true, 'tooltip' => 'Cần lưu cấu hình trước khi đăng ký'],
                ['operation' => 'checkTelegramWebhook', 'label' => 'Trạng thái Webhook', 'icon' => 'heroicon-o-information-circle', 'color' => 'gray', 'width' => 'medium', 'keyline' => false],
                ['operation' => 'deleteTelegramWebhook', 'label' => 'Xóa Webhook (Polling)', 'icon' => 'heroicon-o-trash', 'color' => 'danger', 'width' => 'long', 'keyline' => true, 'outlined' => true],
            ],
        ],
    ];

    /**
     * @param  Closure(string): string  $secretStatus
     * @param  Closure(string): list<Action>  $clearSecretActions
     * @param  Closure(): Action  $dataKeyTestAction
     * @param  Closure(string, string, bool=): string  $dataKeyCheckText
     * @return list<Section>
     */
    public static function shopee(
        Closure $secretStatus,
        Closure $clearSecretActions,
        Closure $dataKeyTestAction,
        Closure $dataKeyCheckText,
    ): array {
        return AdminSettingsLayout::sections(
            self::shopeeLayout(),
            compact('secretStatus', 'clearSecretActions', 'dataKeyTestAction', 'dataKeyCheckText'),
        );
    }

    public static function shopeeLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::shopeeLayout(), status: true);
    }

    /**
     * @return list<array{
     *     heading: string,
     *     description: string,
     *     columns: int,
     *     collapsed?: bool,
     *     fields: list<array{
     *         kind: 'input'|'textarea'|'toggle'|'select'|'repeater',
     *         label: string,
     *         helperLines: array{desktop: int, mobile: int},
     *         span?: int,
     *         afterControl?: array{size: 'xs'|'sm'|'md', label: string, keyline: bool},
     *         build: Closure
     *     }>
     * }>
     */
    private static function shopeeLayout(): array
    {
        return [
            [
                'heading' => 'Khóa API dữ liệu Shopee (AddLiveTag)',
                'description' => 'Chia đều lượt tra cứu sản phẩm và lịch sử giá qua các khóa hợp lệ. Khóa chính còn dùng rút gọn link và đồng bộ đơn.',
                'columns' => 1,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Key AddLiveTag chính',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'afterControl' => ['size' => 'xs', 'label' => 'Kiểm tra key', 'keyline' => true],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('shopee_data_api_key', $label)
                            ->maxLength(255)
                            ->placeholder('X-API-Key')
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent([($bindings['dataKeyTestAction'])(), ...($bindings['clearSecretActions'])('shopee_data_api_key')])
                            ->helperText(fn (TextInput $component): string => ($bindings['dataKeyCheckText'])((string) $component->getState(), 'Dùng cho tra cứu sản phẩm, lịch sử giá, rút gọn link và đồng bộ đơn.', true).' '.($bindings['secretStatus'])('shopee_data_api_key')),
                    ],
                    [
                        'kind' => 'repeater',
                        'label' => 'Key AddLiveTag bổ sung (chia tải)',
                        'helperLines' => ['desktop' => 3, 'mobile' => 4],
                        'build' => static fn (array $bindings, string $label): Repeater => Repeater::make('shopee_data_api_extra_keys')
                            ->label($label)
                            ->simple(
                                SettingsFieldFactory::secretKey('key', 'Khóa X-API-Key bổ sung')
                                    ->regex('/\A[!-~]*\z/')
                                    ->maxLength(255)
                                    ->placeholder('X-API-Key')
                                    ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                                    ->afterContent([($bindings['dataKeyTestAction'])()])
                                    ->helperText(fn (TextInput $component): string => ($bindings['dataKeyCheckText'])((string) $component->getState(), 'Chưa kiểm tra'))
                            )
                            ->defaultItems(0)
                            ->maxItems(10)
                            ->reorderable(false)
                            ->addActionLabel('Thêm key bổ sung')
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent(($bindings['clearSecretActions'])('shopee_data_api_extra_keys'))
                            ->helperText(function (): string {
                                $setting = AppSetting::current();
                                $count = $setting->configuredExtraApiKeyCount();
                                $stored = $count > 0
                                    ? "Đã lưu {$count} key bổ sung (giá trị được ẩn để bảo mật)."
                                    : ($setting->hasPersistedSecret('shopee_data_api_extra_keys')
                                        ? 'Không đọc được key bổ sung đã lưu hoặc không có key dùng được. Có thể xoá và nhập lại.'
                                        : 'Chưa lưu key bổ sung nào.');

                                return $stored.' Nhập danh sách mới để thay thế toàn bộ; để trống khi lưu để giữ nguyên key hiện tại. Các key bổ sung tự động xoay vòng chia đều lưu lượng; nếu 1 key chạm giới hạn (HTTP 429), hệ thống tạm nghỉ key đó và chuyển sang key còn lại.';
                            }),
                    ],
                ],
            ],
            [
                'heading' => 'Đồng bộ đơn hàng Shopee tự động',
                'description' => 'Cấu hình lịch nền tự động kéo đơn hàng affiliate Shopee định kỳ (mặc định 6 giờ/lần) và đối soát sâu hằng đêm lúc 03:45 giờ Việt Nam.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật tự động đồng bộ đơn hàng Shopee',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'shopee_order_sync_enabled',
                            'Bật tự động đồng bộ đơn hàng Shopee',
                            'Khi bật, bộ lập lịch sẽ định kỳ kéo đơn hàng mới và cập nhật trạng thái thanh toán, hoàn thành, hủy hoặc truy thu. Khi tắt, bạn vẫn có thể đồng bộ thủ công tại mục Import & Đồng bộ đơn.',
                        )->default(true),
                    ],
                    [
                        'kind' => 'select',
                        'label' => 'Chu kỳ đồng bộ định kỳ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): Select => Select::make('shopee_order_sync_interval_minutes')
                            ->label('Chu kỳ đồng bộ định kỳ')
                            ->options(AppSetting::ORDER_SYNC_INTERVAL_OPTIONS)
                            ->default(AppSetting::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->helperText('Mặc định 6 giờ/lần (0 */6 * * *). Chọn 5–30 phút nếu cần đơn hiển thị sớm hơn cho khách hàng.'),
                    ],
                    [
                        'kind' => 'select',
                        'label' => 'Nguồn API đồng bộ đơn hàng',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Select => Select::make('shopee_order_sync_provider')
                            ->label('Nguồn API đồng bộ đơn hàng')
                            ->options(AppSetting::ORDER_SYNC_PROVIDER_OPTIONS)
                            ->default('auto')
                            ->selectablePlaceholder(false)
                            ->required()
                            ->helperText('Chế độ Tự động ưu tiên phiên LG Shopee Worker (cookie sẵn trên LG), sau đó AddLiveTag API Key chính và Shopee Open API. Lần đồng bộ đầu tiên tự động kéo toàn bộ lịch sử đơn (365 ngày).'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Cửa sổ quét mỗi lượt định kỳ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('shopee_order_sync_lookback_days', 'Cửa sổ quét mỗi lượt định kỳ', 'ngày', 1, 90)
                            ->default(7)
                            ->required()
                            ->helperText('Số ngày gần nhất được đồng bộ trong mỗi lượt chạy định kỳ. Mặc định: 7 ngày.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Cửa sổ đối soát sâu hằng đêm (03:45 VN)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('shopee_order_sync_reconcile_days', 'Cửa sổ đối soát sâu hằng đêm (03:45 VN)', 'ngày', 7, 90)
                            ->default(30)
                            ->required()
                            ->helperText('Quét lại đơn cũ hơn để không bỏ sót đơn hoàn thành trễ, hủy đơn hoặc truy thu sau mở khóa. Mặc định: 30 ngày.'),
                    ],
                ],
            ],
            [
                'heading' => 'Chuẩn hóa hoa hồng & Link rút gọn',
                'description' => 'Cấu hình mức trần hoa hồng Sàn theo cấp tài khoản Shopee Affiliate và tính năng tự động tạo link ngắn s.shopee.vn.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Mức % Hoa hồng Sàn của tài khoản (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('shopee_data_api_base_rate', 'Mức % Hoa hồng Sàn của tài khoản (tùy chọn)', 0, 50, integer: false)
                            ->placeholder('VD: 8 hoặc 3.5')
                            ->helperText('Chuẩn hóa % hoa hồng Sàn trên thẻ sản phẩm & biểu đồ lịch sử hoa hồng theo đúng hạng tài khoản affiliate của bạn.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Trần Hoa hồng Sàn mỗi đơn (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('shopee_data_api_cap_vnd', 'Trần Hoa hồng Sàn mỗi đơn (tùy chọn)', 0, 500000)
                            ->placeholder('40000')
                            ->helperText('Giới hạn hoa hồng Sàn tối đa mỗi đơn (mặc định 40.000đ). Không ảnh hưởng Hoa hồng Xtra.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Chế độ tạo link: AddLiveTag (bật) / Affiliate trực tiếp (tắt)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'shopee_shortlink_enabled',
                            'Chế độ tạo link: AddLiveTag (bật) / Affiliate trực tiếp (tắt)',
                            'Tắt để kiểm thử link an_redir bằng Affiliate ID đang hoạt động, không gọi API rút gọn. Bật để thử link ngắn chính chủ; nếu không xác minh được tài khoản hoặc API lỗi, hệ thống dùng an_redir. Không ảnh hưởng API dữ liệu sản phẩm.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Affiliate ID đối chiếu cho AddLiveTag (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => TextInput::make('shopee_shortlink_aff_id')
                            ->label('Affiliate ID đối chiếu cho AddLiveTag (tùy chọn)')
                            ->placeholder('Affiliate ID')
                            ->helperText('Luôn gửi Affiliate ID đang hoạt động tới API. Nếu nhập ở đây, ID phải khớp; nếu không, hệ thống chỉ dùng link trực tiếp.')
                            ->maxLength(32),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Affiliate ID dự phòng toàn hệ thống (tùy chọn)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('shopee_fallback_affiliate_id')
                            ->label('Affiliate ID dự phòng toàn hệ thống (tùy chọn)')
                            ->placeholder('173xxxxxxx')
                            ->regex('/^\d*$/')
                            ->maxLength(32)
                            ->helperText('Chỉ sử dụng khi chưa có tài khoản Affiliate nào đang kích hoạt trong mục Tài khoản Affiliate.'),
                    ],
                ],
            ],
            [
                'heading' => 'Shopee Affiliate Open API chính chủ (tùy chọn)',
                'description' => 'Khi đã được Shopee cấp duyệt Open API chính chủ, hệ thống sẽ ưu tiên nguồn này trước AddLiveTag.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Shopee Open API App ID',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('shopee_open_api_app_id')
                            ->label('Shopee Open API App ID')
                            ->placeholder('173xxxxxxx')
                            ->helperText('Mã ứng dụng lấy từ affiliate.shopee.vn → Open API.')
                            ->maxLength(64),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Shopee Open API Secret',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('shopee_open_api_secret', $label)
                            ->placeholder('Open API Secret')
                            ->helperText(fn (): string => ($bindings['secretStatus'])('shopee_open_api_secret'))
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent(($bindings['clearSecretActions'])('shopee_open_api_secret'))
                            ->maxLength(255),
                    ],
                ],
            ],
            [
                'heading' => 'Endpoint nâng cao, Thời gian chờ & Bộ nhớ đệm',
                'description' => 'Chỉ cần chỉnh khi nhà cung cấp đổi tên miền API hoặc cần tối ưu tốc độ phân giải link và bộ nhớ đệm.',
                'columns' => 2,
                'collapsed' => true,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'URL Product Data API (tùy chọn)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('shopee_data_api_url')
                            ->label('URL Product Data API (tùy chọn)')
                            ->placeholder(AppSetting::DEFAULT_SHOPEE_DATA_API_URL)
                            ->url()
                            ->maxLength(500)
                            ->helperText('Để trống để dùng endpoint mặc định.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Base URL dữ liệu AddLiveTag',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('addlivetag_data_base_url')
                            ->label('Base URL dữ liệu AddLiveTag')
                            ->placeholder('https://data.addlivetag.com')
                            ->url()
                            ->maxLength(500)
                            ->helperText('Bắt buộc dùng HTTPS. Dùng cho lịch sử giá, gợi ý giỏ Live và thị trường.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Base URL API AddLiveTag v1',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('addlivetag_api_base_url')
                            ->label('Base URL API AddLiveTag v1')
                            ->placeholder('https://addlivetag.com/api/v1')
                            ->url()
                            ->maxLength(500)
                            ->helperText('Bắt buộc dùng HTTPS. Dùng cho đồng bộ đơn hàng và rút gọn link.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Item ID mẫu dùng khi bấm Kiểm tra key',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('shopee_probe_item_id')
                            ->label('Item ID mẫu dùng khi bấm Kiểm tra key')
                            ->placeholder(AppSetting::DEFAULT_PROBE_ITEM_ID)
                            ->regex('/^\d*$/')
                            ->maxLength(32)
                            ->helperText('Mã sản phẩm Shopee dùng để thử kết nối API Key (mặc định '.AppSetting::DEFAULT_PROBE_ITEM_ID.').'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian chờ phân giải link',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('shopee_resolve_timeout_seconds', 'Thời gian chờ phân giải link', 'giây', 2, 30)
                            ->helperText('Thời gian chờ tối đa khi mở rộng link rút gọn Shopee. Mặc định: 8 giây.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số bước chuyển hướng tối đa',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('shopee_max_redirect_hops', 'Số bước chuyển hướng tối đa', 'lần', 1, 15)
                            ->helperText('Giới hạn số lần theo dõi chuyển hướng URL rút gọn. Mặc định: 8 lần.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Cache thông tin sản phẩm Open API',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('shopee_open_api_cache_ttl_seconds', 'Cache thông tin sản phẩm Open API', 'giây', 60, 86400)
                            ->helperText('Thời gian lưu tạm dữ liệu sản phẩm (mặc định: 1800 giây = 30 phút).'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Cache danh sách Săn deal',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('shopee_offers_cache_ttl_seconds', 'Cache danh sách Săn deal', 'giây', 60, 86400)
                            ->helperText('Thời gian lưu tạm danh sách deal nổi bật (mặc định: 900 giây = 15 phút).'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  Closure(string): string  $secretStatus
     * @param  Closure(string): Action  $clearSecretAction
     * @param  Closure(): Action  $generateWebhookSecretAction
     * @return list<Section|View>
     */
    public static function telegram(
        string $defaultWebhookUrl,
        Closure $secretStatus,
        Closure $clearSecretAction,
        Closure $generateWebhookSecretAction,
    ): array {
        return AdminSettingsLayout::sections(
            self::telegramLayout(),
            compact('defaultWebhookUrl', 'secretStatus', 'clearSecretAction', 'generateWebhookSecretAction'),
        );
    }

    /**
     * Export just the layout of the same Sections used by the real form.
     * Do not build fields, call actions or fill settings while rendering links.
     */
    public static function telegramLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(
            self::telegramLayout(),
            status: true,
            headerActionLabel: self::TELEGRAM_HEADER_ACTION_LABEL,
        );
    }

    /**
     * @return list<array{
     *     heading: string,
     *     description: string,
     *     columns: int,
     *     fields: list<array{
     *         kind: 'input'|'textarea'|'toggle'|'controls',
     *         span?: int, label?: string, helperLines?: array{desktop: int, mobile: int}, rows?: int,
     *         controlTitle?: string, controlLabels?: list<string>, controlWidths?: list<'short'|'medium'|'long'|'control'|'button'>,
     *         controlSize?: 'xs'|'sm'|'md', controlKeylines?: list<bool>, afterControl?: array{size: 'xs'|'sm'|'md', label: string, keyline: bool},
     *         build: Closure(array{defaultWebhookUrl: string, secretStatus: Closure(string): string, clearSecretAction: Closure(string): Action, generateWebhookSecretAction: Closure(): Action}, ?string): Component,
     *     }>,
     * }>
     */
    private static function telegramLayout(): array
    {
        return [
            [
                'heading' => 'Kết nối Bot Telegram',
                'description' => 'Dán Bot Token lấy từ @BotFather tại đây (lưu mã hóa trong cơ sở dữ liệu, không cần sửa file .env).',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Telegram Bot Token',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('telegram_bot_token', $label)
                            ->placeholder('123…:AA…')
                            ->helperText(static fn (): string => 'Tạo bot qua @BotFather bằng lệnh /newbot rồi dán token vào đây và bấm Lưu. '.($bindings['secretStatus'])('telegram_bot_token'))
                            ->maxLength(255)
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent([($bindings['clearSecretAction'])('telegram_bot_token')]),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Username Bot Telegram',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('telegram_bot_username')
                            ->prefix('@')
                            ->placeholder('YourShopeeCashbackBot')
                            ->helperText('Tự động điền khi bấm "Kiểm tra Bot & Lấy Username". Không cần nhập ký tự @.')
                            ->maxLength(100),
                    ],
                    [
                        'kind' => 'controls',
                        'span' => 2,
                        'controlTitle' => self::TELEGRAM_ACTION_GROUPS['bot']['title'],
                        'controlLabels' => array_column(self::TELEGRAM_ACTION_GROUPS['bot']['actions'], 'label'),
                        'controlWidths' => array_column(self::TELEGRAM_ACTION_GROUPS['bot']['actions'], 'width'),
                        'controlSize' => self::TELEGRAM_ACTION_GROUPS['bot']['size'],
                        'controlKeylines' => array_column(self::TELEGRAM_ACTION_GROUPS['bot']['actions'], 'keyline'),
                        'build' => static fn (): View => View::make('filament.partials.telegram-settings-actions')
                            ->viewData(['layout' => self::TELEGRAM_ACTION_GROUPS['bot']]),
                    ],
                ],
            ],
            [
                'heading' => 'Webhook Telegram',
                'description' => 'Bảo vệ URL webhook và quản lý đăng ký bằng cấu hình đã lưu.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Webhook Secret Token',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        // The Generate footprint is unconditional; the record-
                        // dependent clear action remains exclusively in ready rendering.
                        'afterControl' => self::TELEGRAM_WEBHOOK_GENERATE_CONTROL,
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('telegram_webhook_secret', $label)
                            ->placeholder('Webhook Secret')
                            ->helperText(static fn (): string => 'Bảo vệ endpoint /api/telegram/webhook khỏi request giả mạo (chỉ gồm A-Z, a-z, 0-9, _, -). '.($bindings['secretStatus'])('telegram_webhook_secret'))
                            ->maxLength(256)
                            ->regex('/^[A-Za-z0-9_-]*$/')
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent([
                                ($bindings['generateWebhookSecretAction'])(),
                                ($bindings['clearSecretAction'])('telegram_webhook_secret'),
                            ]),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'URL Webhook tùy chỉnh (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (array $bindings): TextInput => TextInput::make('telegram_webhook_url')
                            ->placeholder('URL HTTPS')
                            ->url()
                            ->maxLength(500)
                            ->helperText('Để trống sẽ tự dùng: '.$bindings['defaultWebhookUrl'].'. Chỉ dùng URL HTTPS công khai khi đăng ký Webhook.'),
                    ],
                    [
                        'kind' => 'controls',
                        'span' => 2,
                        'controlTitle' => self::TELEGRAM_ACTION_GROUPS['webhook']['title'],
                        'controlLabels' => array_column(self::TELEGRAM_ACTION_GROUPS['webhook']['actions'], 'label'),
                        'controlWidths' => array_column(self::TELEGRAM_ACTION_GROUPS['webhook']['actions'], 'width'),
                        'controlSize' => self::TELEGRAM_ACTION_GROUPS['webhook']['size'],
                        'controlKeylines' => array_column(self::TELEGRAM_ACTION_GROUPS['webhook']['actions'], 'keyline'),
                        'build' => static fn (): View => View::make('filament.partials.telegram-settings-actions')
                            ->viewData(['layout' => self::TELEGRAM_ACTION_GROUPS['webhook']]),
                    ],
                ],
            ],
            [
                'heading' => 'Thông báo tự động & Liên kết tài khoản Telegram',
                'description' => 'Bật/tắt từng loại tin nhắn tự động qua Bot Telegram và thời hạn mã liên kết tài khoản.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Thời hạn mã liên kết Telegram',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $_bindings, string $label): TextInput => SettingsFieldFactory::duration('telegram_link_token_ttl_minutes', $label, 'phút', 5, 120)
                            ->helperText('Thời gian hiệu lực của đường dẫn liên kết Telegram trên trang Hồ sơ. Mặc định: 10 phút.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Báo Admin khi có lệnh rút tiền mới',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $_bindings, string $label): Toggle => SettingsFieldFactory::featureToggle(
                            'telegram_notify_admin_withdrawal',
                            $label,
                            'Gửi thông báo tới các quản trị viên đã liên kết Telegram ngay khi thành viên tạo lệnh rút.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Báo khách khi tiền hoàn được cộng ví khả dụng',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $_bindings, string $label): Toggle => SettingsFieldFactory::featureToggle(
                            'telegram_notify_user_unlock',
                            $label,
                            'Gửi tin nhắn chúc mừng khi đơn hoàn tiền được chốt kỳ và mở khóa sang ví Khả dụng.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Báo khách khi lệnh rút được duyệt / từ chối',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $_bindings, string $label): Toggle => SettingsFieldFactory::featureToggle(
                            'telegram_notify_user_withdrawal',
                            $label,
                            'Thông báo kết quả chuyển khoản hoặc lý do từ chối lệnh rút trực tiếp qua Bot Telegram.',
                        ),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Lời chào tùy chỉnh khi khách bấm /start (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'span' => 2,
                        'rows' => 4,
                        'build' => static fn (): Textarea => Textarea::make('telegram_welcome_message')
                            ->helperText('Để trống để dùng mẫu hướng dẫn mặc định. Biến tự động thay thế: {brand} (tên thương hiệu), {code} (mã thành viên u<id>), {name} (tên khách).')
                            ->maxLength(2000),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  Closure(string): string  $secretStatus
     * @param  Closure(string): list<Action>  $clearSecretActions
     * @return list<Section>
     */
    public static function google(
        string $defaultGoogleCallback,
        Closure $secretStatus,
        Closure $clearSecretActions,
    ): array {
        return AdminSettingsLayout::sections(
            self::googleLayout(),
            compact('defaultGoogleCallback', 'secretStatus', 'clearSecretActions'),
        );
    }

    public static function googleLoadingRegion(): AdminLoadingRegion
    {
        // The neutral status banner exists independently of configuration.
        // Callback URLs, secret values, and conditional clear controls only
        // belong to the real authorized form.
        return AdminSettingsLayout::loadingRegion(self::googleLayout(), status: true);
    }

    /**
     * @return list<array{
     *     heading: string,
     *     description: string,
     *     columns: int,
     *     fields: list<array{
     *         kind: 'input', span?: int, label: string, helperLines: array{desktop: int, mobile: int},
     *         build: Closure
     *     }>,
     * }>
     */
    private static function googleLayout(): array
    {
        return [
            [
                'heading' => 'Đăng nhập Google OAuth (tùy chọn)',
                'description' => 'Điền Client ID & Client Secret để bật nút "Tiếp tục với Google" trên trang Đăng nhập/Đăng ký và xác minh rút tiền bằng Google.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Google Client ID',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => TextInput::make('google_client_id')
                            ->placeholder('Client ID')
                            ->helperText('Mã ứng dụng web trong Google Cloud Console, dạng …apps.googleusercontent.com, cùng ứng dụng với Client Secret.')
                            ->maxLength(255),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Google Client Secret',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('google_client_secret', $label)
                            ->placeholder('GOCSPX-…')
                            ->helperText(static fn (): string => ($bindings['secretStatus'])('google_client_secret').'. Chỉ nhập giá trị mới khi cần thay khóa.')
                            ->maxLength(255)
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent(($bindings['clearSecretActions'])('google_client_secret')),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Authorized Redirect URI (tùy chọn)',
                        'span' => 2,
                        'helperLines' => ['desktop' => 1, 'mobile' => 3],
                        'build' => static fn (array $bindings): TextInput => TextInput::make('google_redirect_uri')
                            ->placeholder('URL callback HTTPS')
                            ->url()
                            ->maxLength(500)
                            ->helperText('Mặc định dùng: '.$bindings['defaultGoogleCallback'].' — hãy khai báo chính xác URL này trong Google Cloud Console.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<Section>
     */
    public static function vouchers(
        Closure $secretStatus,
        Closure $clearSecretActions,
    ): array {
        return AdminSettingsLayout::sections(
            self::vouchersLayout(),
            compact('secretStatus', 'clearSecretActions'),
        );
    }

    public static function vouchersLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::vouchersLayout(), status: true);
    }

    /**
     * @return list<array{
     *     heading: string,
     *     description: string,
     *     columns: int,
     *     fields: list<array{
     *         kind: 'input'|'toggle',
     *         label: string,
     *         helperLines: array{desktop: int, mobile: int},
     *         span?: int,
     *         build: Closure
     *     }>
     * }>
     */
    private static function vouchersLayout(): array
    {
        return [
            [
                'heading' => 'Nguồn dữ liệu Kho Voucher Shopee',
                'description' => 'Chỉ bật nguồn khi đã xác nhận quyền sử dụng dữ liệu. Hệ thống chỉ lấy thông tin mã giảm giá, không dùng affiliate link của bên cung cấp voucher.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'ACCESSTRADE API Access Token',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('accesstrade_api_token', $label)
                            ->maxLength(500)
                            ->helperText(fn (): string => 'Token được mã hóa khi lưu. Để trống nếu chưa có. '.($bindings['secretStatus'])('accesstrade_api_token'))
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent(($bindings['clearSecretActions'])('accesstrade_api_token')),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Shopee Merchant ID (tùy chọn)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('accesstrade_shopee_merchant')
                            ->label('Shopee Merchant ID (tùy chọn)')
                            ->maxLength(100)
                            ->helperText('Để trống để hệ thống tự tìm Shopee trong danh sách nhà cung cấp của ACCESSTRADE.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật nguồn voucher AddLiveTag',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'addlivetag_vouchers_enabled',
                            'Bật nguồn voucher AddLiveTag',
                            'Chỉ bật khi được phép sử dụng. Lưu tại Admin luôn được ưu tiên hơn biến môi trường .env.',
                        ),
                    ],
                ],
            ],
            [
                'heading' => 'Tần suất làm mới & Lưu trữ Voucher',
                'description' => 'Kiểm soát độ tươi của kho voucher hiển thị công khai và thời gian tự dọn mã đã hết hạn.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian coi dữ liệu là mới',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('voucher_fresh_minutes', 'Thời gian coi dữ liệu là mới', 'phút', 5, 1440)
                            ->helperText('Trong khoảng thời gian này sẽ dùng dữ liệu đã đồng bộ thay vì gọi lại nguồn. Mặc định: 30 phút.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian lưu trữ mã cũ',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('voucher_retention_hours', 'Thời gian lưu trữ mã cũ', 'giờ', 1, 168)
                            ->helperText('Tự động ẩn/dọn các bản ghi voucher không còn xuất hiện sau số giờ này. Mặc định: 24 giờ.'),
                    ],
                ],
            ],
        ];
    }
}

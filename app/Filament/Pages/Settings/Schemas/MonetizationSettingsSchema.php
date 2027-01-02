<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminSettingsLayout;
use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use App\Support\VietnamBanks;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

class MonetizationSettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function marginGuardrails(): array
    {
        return AdminSettingsLayout::sections(self::marginGuardrailsLayout());
    }

    public static function marginGuardrailsLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::marginGuardrailsLayout(), status: true);
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'help', label: string|null, helperLines: array{desktop: int, mobile: int}, span?: int, hiddenLabel?: bool, build: Closure}>}>
     */
    private static function marginGuardrailsLayout(): array
    {
        return [
            [
                'heading' => 'Ngưỡng bảo vệ biên lợi nhuận',
                'description' => 'Phần giữ lại tính trên hoa hồng Shopee, sau hoàn tiền, thưởng VIP, Giờ vàng, vé thưởng và hoa hồng giới thiệu.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'help',
                        'label' => null,
                        'hiddenLabel' => true,
                        'helperLines' => ['desktop' => 3, 'mobile' => 4],
                        'span' => 2,
                        'build' => static fn (): Placeholder => Placeholder::make('margin_guardrail_formula')
                            ->hiddenLabel()
                            ->content(function (Get $get): HtmlString {
                                $currentSetting = AppSetting::current();
                                $baseRate = (int) $currentSetting->default_cashback_rate;
                                $minMargin = is_numeric($get('min_platform_margin_percent'))
                                    ? max(5, min(60, (int) $get('min_platform_margin_percent')))
                                    : $currentSetting->effectiveMinPlatformMarginPercent();
                                $maxBoost = is_numeric($get('max_buyer_boost_percent'))
                                    ? max(0, min(30, (int) $get('max_buyer_boost_percent')))
                                    : $currentSetting->effectiveMaxBuyerBoostPercent();
                                $alertBuffer = is_numeric($get('margin_alert_buffer_percent'))
                                    ? max(1, min(15, (int) $get('margin_alert_buffer_percent')))
                                    : $currentSetting->effectiveMarginAlertBufferPercent();

                                $maxPayoutPct = max(0, 100 - $minMargin);
                                $remainingPoolPct = max(0, $maxPayoutPct - $baseRate);
                                $alertThreshold = $minMargin + $alertBuffer;
                                $isConflict = $baseRate > $maxPayoutPct;

                                $sampleNetCommVnd = 100_000;
                                $minKeepVnd = number_format((int) round($sampleNetCommVnd * $minMargin / 100), 0, ',', '.');
                                $maxPayoutVnd = number_format((int) round($sampleNetCommVnd * $maxPayoutPct / 100), 0, ',', '.');
                                $baseCashbackVnd = number_format((int) round($sampleNetCommVnd * $baseRate / 100), 0, ',', '.');
                                $remainingPoolVnd = number_format((int) round($sampleNetCommVnd * $remainingPoolPct / 100), 0, ',', '.');
                                $effectiveBoostPct = min($maxBoost, $remainingPoolPct);
                                $effectiveBoostVnd = number_format((int) round($sampleNetCommVnd * $effectiveBoostPct / 100), 0, ',', '.');

                                $summaryLine = $isConflict
                                    ? "Cảnh báo cấu hình xung đột: Với mỗi <strong>100.000đ</strong> hoa hồng Shopee thực nhận, hoàn tiền gốc ({$baseRate}% = <strong>{$baseCashbackVnd}đ</strong>) đang vượt trần chi trả tối đa ({$maxPayoutPct}% = <strong>{$maxPayoutVnd}đ</strong>). Hãy giảm tỷ lệ hoàn tiền gốc hoặc giảm Biên lợi nhuận tối thiểu trước khi lưu."
                                    : "Ví dụ đơn có <strong>100.000đ</strong> hoa hồng Shopee thực nhận: chủ trang giữ tối thiểu <strong>{$minKeepVnd}đ ({$minMargin}%)</strong> · tổng chi tối đa cho người mua &amp; người giới thiệu là <strong>{$maxPayoutVnd}đ ({$maxPayoutPct}%)</strong>.";

                                $detailLine = $isConflict
                                    ? 'Mọi khoản thưởng cộng thêm và hoa hồng giới thiệu sẽ bị tự động cắt về 0đ cho đến khi xử lý xung đột trên.'
                                    : "Trong đó: hoàn tiền gốc <strong>{$baseCashbackVnd}đ ({$baseRate}%)</strong> · dư địa còn lại tối đa cho thưởng cộng thêm &amp; giới thiệu là <strong>{$remainingPoolVnd}đ ({$remainingPoolPct}%)</strong> (riêng thưởng cộng thêm người mua tối đa <strong>{$effectiveBoostVnd}đ</strong>, tương ứng +{$effectiveBoostPct}%). Báo cáo Lợi nhuận sẽ bật cảnh báo đỏ khi biên thực tế xuống dưới <strong>{$alertThreshold}%</strong>.";

                                if (! $isConflict) {
                                    return new HtmlString(
                                        '<details class="admin-settings-example"><summary>Xem cách chia 100.000đ hoa hồng</summary>'
                                        .'<div>'.$summaryLine.'</div><div>'.$detailLine.'</div></details>'
                                    );
                                }

                                return new HtmlString(
                                    '<div role="alert" style="padding: 0.75rem 0.9rem; border-radius: 0.625rem; border: 1px solid; font-size: 0.84rem; line-height: 1.55; background: var(--shopee-error-surface); border-color: var(--shopee-error-line); color: var(--shopee-error-ink);">'
                                    .'<div>'.$summaryLine.'</div>'
                                    .'<div style="margin-top: 0.35rem;">'.$detailLine.'</div>'
                                    .'</div>'
                                );
                            }),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Biên lợi nhuận tối thiểu giữ lại',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('min_platform_margin_percent', 'Biên lợi nhuận tối thiểu giữ lại', 5, 60)
                            ->required()
                            ->live()
                            ->helperText('Giữ lại 5–60% hoa hồng mỗi đơn. Mặc định: 15%.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Đệm cảnh báo sớm biên lợi nhuận',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('margin_alert_buffer_percent', 'Đệm cảnh báo sớm biên lợi nhuận', 1, 15)
                            ->required()
                            ->live()
                            ->helperText('Cảnh báo khi biên ròng thấp hơn mức giữ lại cộng phần đệm. Mặc định: 3%.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Trần thưởng cộng thêm tối đa cho người mua',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('max_buyer_boost_percent', 'Trần thưởng cộng thêm tối đa cho người mua', 0, 30)
                            ->required()
                            ->live()
                            ->helperText('Trần chung cho VIP, Giờ vàng và vé thưởng: 0–30% mỗi đơn. Mặc định: 10%.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Trần thưởng cộng thêm tối đa mỗi đơn',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('max_order_bonus_vnd', 'Trần thưởng cộng thêm tối đa mỗi đơn', 0, 5000000)
                            ->required()
                            ->helperText('Phần thưởng cộng thêm không vượt số tiền này, kể cả đơn lớn. Mặc định: 100.000đ.'),
                    ],
                ],
            ],
            [
                'heading' => 'Ngân sách khuyến mãi toàn hệ thống',
                'description' => 'Áp dụng cho mã ưu đãi, thưởng giới thiệu cố định, điểm danh và nhiệm vụ.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Ngân sách khuyến mãi mỗi ngày',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('promo_daily_budget_vnd', 'Ngân sách khuyến mãi mỗi ngày', 0, 100000000)
                            ->required()
                            ->helperText('Tự động dừng chi thưởng tiền mặt trong ngày (múi giờ Việt Nam) khi chạm hạn mức này. Không được lớn hơn ngân sách tháng. Mặc định: 500.000đ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Ngân sách khuyến mãi mỗi tháng',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('promo_monthly_budget_vnd', 'Ngân sách khuyến mãi mỗi tháng', 0, 2000000000)
                            ->required()
                            ->helperText('Tổng trần chi khuyến mãi cộng dồn trong tháng dương lịch. Mặc định: 10.000.000đ.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<Section>
     */
    public static function referral(): array
    {
        return AdminSettingsLayout::sections(self::referralLayout());
    }

    public static function referralLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::referralLayout(), status: true);
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'toggle'|'select'|'fieldset', label: string, helperLines?: array{desktop: int, mobile: int}, span?: int, fieldsetColumns?: int, fieldsetCount?: int, fieldsetDefaultColumns?: int, build: Closure}>}>
     */
    private static function referralLayout(): array
    {
        $tierMeta = [
            'bronze' => ['label' => 'Hạng Đồng (Bronze)'],
            'silver' => ['label' => 'Hạng Bạc (Silver)'],
            'gold' => ['label' => 'Hạng Vàng (Gold)'],
            'diamond' => ['label' => 'Hạng Kim Cương (Diamond)'],
        ];

        $tierFields = [];
        foreach ($tierMeta as $tierKey => $meta) {
            $tierFields[] = [
                'kind' => 'fieldset',
                'label' => $meta['label'],
                'fieldsetColumns' => 4,
                'fieldsetCount' => 4,
                'build' => static function () use ($tierKey, $meta): Fieldset {
                    return Fieldset::make($meta['label'])
                        ->columns(4)
                        ->schema([
                            SettingsFieldFactory::count("referral_tier_config.{$tierKey}.min_referees", 'Bạn đủ ĐK tối thiểu', 'người', 0, 100000)->required(),
                            SettingsFieldFactory::moneyVnd("referral_tier_config.{$tierKey}.min_comm_vnd", 'Tổng HH ròng tối thiểu', 0, 2000000000)->required(),
                            SettingsFieldFactory::percentage("referral_tier_config.{$tierKey}.order_rate", '% HH từ đơn hàng', 0, 40)->required(),
                            SettingsFieldFactory::percentage("referral_tier_config.{$tierKey}.vip_rate", '% HH khi bạn mua VIP', 0, 40)->required(),
                        ])
                        ->columnSpanFull();
                },
            ];
        }

        return [
            [
                'heading' => 'Cơ chế ghi nhận & Chu kỳ trả thưởng giới thiệu',
                'description' => 'Kiểm soát việc bật/tắt chương trình giới thiệu, quy tắc ghi nhận link, thời hạn hưởng hoa hồng và thời gian tạm giữ chống hoàn hủy.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật chương trình Giới thiệu & Cộng tác viên',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'referral_enabled',
                            'Bật chương trình Giới thiệu & Cộng tác viên',
                            'Khi tắt: ẩn link mời bạn, ngừng ghi nhận lượt giới thiệu mới và ngừng phát sinh hoa hồng giới thiệu mới.',
                        ),
                    ],
                    [
                        'kind' => 'select',
                        'label' => 'Chế độ ghi nhận người giới thiệu',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Select => Select::make('referral_attribution_mode')
                            ->label('Chế độ ghi nhận người giới thiệu')
                            ->options([
                                'first_touch' => 'Lần nhấn đầu tiên (ghi nhận người mời đầu tiên)',
                                'last_touch' => 'Lần nhấn gần nhất (ghi nhận người mời cuối cùng)',
                            ])
                            ->required()
                            ->native(false)
                            ->helperText('Quyết định người mời nào được ghi nhận khi khách bấm nhiều link mời khác nhau trước khi đăng ký.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời hạn lưu mã giới thiệu trên trình duyệt',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('referral_cookie_ttl_days', 'Thời hạn lưu mã giới thiệu trên trình duyệt', 'ngày', 1, 180)
                            ->required()
                            ->helperText('Số ngày trình duyệt khách ghi nhớ người giới thiệu sau khi bấm link mời (1–180 ngày). Mặc định: 30 ngày.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Cửa sổ nhập mã sau đăng ký',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('referral_post_signup_bind_hours', 'Cửa sổ nhập mã sau đăng ký', 'giờ', 0, 168)
                            ->required()
                            ->helperText('Cho phép thành viên mới nhập mã giới thiệu thủ công trong X giờ sau khi tạo tài khoản (0 = tắt). Mặc định: 24 giờ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời hạn hưởng hoa hồng mỗi bạn',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('referral_reward_duration_days', 'Thời hạn hưởng hoa hồng mỗi bạn', 'ngày', 0, 3650)
                            ->required()
                            ->helperText('Số ngày tính từ lúc đăng ký mà người mời nhận hoa hồng từ đơn của bạn mới (0 = trọn đời). Mặc định: 365 ngày.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian tạm giữ hoa hồng giới thiệu',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('referral_hold_days', 'Thời gian tạm giữ hoa hồng giới thiệu', 'ngày', 0, 90)
                            ->required()
                            ->helperText('Số ngày tạm giữ sau khi đơn Shopee hoàn thành để phòng trường hợp trả hàng/hoàn tiền trước khi mở khóa sang ví Khả dụng. Mặc định: 7 ngày.'),
                    ],
                ],
            ],
            [
                'heading' => 'Thưởng kích hoạt & Trần hoa hồng mỗi đơn',
                'description' => 'Thưởng cố định 1 lần khi người được mời đạt đơn hợp lệ đầu tiên và mức trần bảo vệ mỗi giao dịch.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật thưởng kích hoạt đơn đầu hợp lệ',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'referral_activation_bonus_enabled',
                            'Bật thưởng kích hoạt đơn đầu hợp lệ',
                            'Chi thưởng cố định cho người mời và/hoặc quà chào mừng cho bạn mới khi tổng hoa hồng đơn đã mở khóa đạt ngưỡng.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Ngưỡng hoa hồng ròng kích hoạt tối thiểu',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('referral_qualifying_comm_min_vnd', 'Ngưỡng hoa hồng ròng kích hoạt tối thiểu', 10000, 1000000)
                            ->required()
                            ->helperText('Tổng hoa hồng ròng tích lũy từ đơn đã mở khóa của bạn mới để tính "Đủ điều kiện". Mặc định: 50.000đ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Trần hoa hồng giới thiệu tối đa',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('referral_max_commission_per_order_vnd', 'Trần hoa hồng giới thiệu tối đa', 0, 5000000)
                            ->required()
                            ->helperText('Giới hạn số tiền hoa hồng giới thiệu tối đa trên 1 đơn hàng (0 = không giới hạn riêng). Mặc định: 200.000đ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thưởng cố định cho người mời',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('referral_referrer_fixed_bonus_vnd', 'Thưởng cố định cho người mời', 0, 200000)
                            ->required()
                            ->helperText('Thưởng một lần khi bạn mới đạt đủ điều kiện. Mặc định: 5.000đ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Quà chào mừng cho người được mời',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('referral_referee_welcome_bonus_vnd', 'Quà chào mừng cho người được mời', 0, 200000)
                            ->required()
                            ->helperText('Cộng vào ví khả dụng của bạn mới sau khi hoàn tất đơn đủ điều kiện. Mặc định: 5.000đ.'),
                    ],
                ],
            ],
            [
                'heading' => 'Bậc thang hạng Cộng tác viên',
                'description' => 'Ngưỡng và tỷ lệ % phải tăng dần hoặc bằng nhau từ Đồng → Bạc → Vàng → Kim Cương. Mọi mức chi trả đều nằm trong giới hạn biên lợi nhuận tối thiểu đã cài đặt.',
                'columns' => 1,
                'fields' => $tierFields,
            ],
            [
                'heading' => 'Kiểm soát gian lận tự động',
                'description' => 'Tự động gắn cờ kiểm duyệt khi phát hiện hành vi tự giới thiệu, trùng tài khoản ngân hàng hoặc đăng ký bất thường cùng địa chỉ mạng.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Giới hạn đăng ký nghi ngờ mỗi IP / ngày',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('referral_auto_flag_ip_daily_limit', 'Giới hạn đăng ký nghi ngờ mỗi IP / ngày', 'tài khoản', 1, 50)
                            ->required()
                            ->helperText('Vượt ngưỡng này trong 24 giờ trên cùng địa chỉ mạng sẽ tự động gắn cờ chờ quản trị viên duyệt. Mặc định: 3.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Chặn tự giới thiệu trùng số tài khoản ngân hàng',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'referral_block_same_bank_account',
                            'Chặn tự giới thiệu trùng số tài khoản ngân hàng',
                            'Tự động phát hiện và gắn cờ kiểm duyệt nếu người mời và người được mời dùng chung số tài khoản ngân hàng rút tiền (so khớp bằng mã hóa một chiều bảo mật, không làm lộ số tài khoản).',
                        ),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  Closure(): string  $vipBankAccountStatus
     * @param  Closure(): list<Action>  $clearVipBankAccountActions
     * @return list<Section>
     */
    public static function vipMembership(
        Closure $vipBankAccountStatus,
        Closure $clearVipBankAccountActions,
    ): array {
        return AdminSettingsLayout::sections(
            self::vipMembershipLayout(),
            compact('vipBankAccountStatus', 'clearVipBankAccountActions'),
        );
    }

    public static function vipMembershipLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::vipMembershipLayout(), status: true);
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'toggle'|'select', label: string, helperLines: array{desktop: int, mobile: int}, build: Closure}>}>
     */
    private static function vipMembershipLayout(): array
    {
        return [
            [
                'heading' => 'Chính sách Gói thành viên VIP',
                'description' => 'Bật/tắt gói VIP nâng tỷ lệ hoàn tiền, hỗ trợ đổi trực tiếp bằng số dư ví khả dụng và thanh toán chuyển khoản VietQR.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật tính năng thành viên VIP',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'vip_enabled',
                            'Bật tính năng thành viên VIP',
                            'Khi tắt: ẩn trang mua gói VIP mới, quyền lợi các gói VIP đang còn hạn vẫn tiếp tục hoạt động đến ngày hết hạn.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Cho phép đổi số dư ví khả dụng sang VIP',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'vip_wallet_conversion_enabled',
                            'Cho phép đổi số dư ví khả dụng sang VIP',
                            'Kích hoạt tức thì và khấu trừ trực tiếp vào số dư ví khả dụng (giảm chi phí rút tiền và tăng tỷ lệ giữ chân).',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Chiết khấu khi mua VIP bằng số dư ví',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('vip_wallet_discount_percent', 'Chiết khấu khi mua VIP bằng số dư ví', 0, 30)
                            ->required()
                            ->helperText('Mức giảm giá khuyến khích thành viên dùng số dư ví thay vì rút tiền mặt (0%–30%). Mặc định: 10%.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Cho phép thanh toán VIP qua chuyển khoản VietQR',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'vip_vietqr_enabled',
                            'Cho phép thanh toán VIP qua chuyển khoản VietQR',
                            'Hiển thị mã VietQR chuyển khoản ngân hàng để Admin đối soát và duyệt thủ công.',
                        ),
                    ],
                ],
            ],
            [
                'heading' => 'Tài khoản ngân hàng nhận thanh toán VIP (VietQR)',
                'description' => 'Số tài khoản được mã hóa trước khi lưu vào cơ sở dữ liệu và không bao giờ hiển thị dạng văn bản thuần trên biểu mẫu.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'select',
                        'label' => 'Ngân hàng nhận thanh toán VIP',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Select => Select::make('vip_receiving_bank_code')
                            ->label('Ngân hàng nhận thanh toán VIP')
                            ->options(VietnamBanks::options())
                            ->searchable()
                            ->nullable()
                            ->placeholder('Chọn ngân hàng nhận VietQR')
                            ->helperText('Ngân hàng hiển thị trên mã VietQR khi thành viên mua gói VIP.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số tài khoản ngân hàng nhận VIP',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('vip_receiving_bank_account', $label)
                            ->placeholder('Nhập STK mới để cập nhật (để trống nếu giữ nguyên)')
                            ->maxLength(32)
                            ->helperText(fn (): string => ($bindings['vipBankAccountStatus'])())
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent(($bindings['clearVipBankAccountActions'])()),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Tên chủ tài khoản nhận VIP',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('vip_receiving_bank_name')
                            ->label('Tên chủ tài khoản nhận VIP')
                            ->placeholder('NGUYEN VAN A')
                            ->maxLength(120)
                            ->helperText('Tự động chuẩn hóa IN HOA không dấu khi lưu để đồng bộ hiển thị VietQR.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Tiền tố nội dung chuyển khoản VIP',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('vip_transfer_prefix')
                            ->label('Tiền tố nội dung chuyển khoản VIP')
                            ->placeholder(AppSetting::DEFAULT_VIP_TRANSFER_PREFIX)
                            ->regex('/^[A-Za-z0-9]{2,8}$/')
                            ->maxLength(8)
                            ->required()
                            ->helperText('2–8 ký tự chữ không dấu hoặc số (mặc định: VIP). Ví dụ: VIP → nội dung CK dạng VIP8F2K9A.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<Section>
     */
    public static function promotionsMissions(): array
    {
        return AdminSettingsLayout::sections(self::promotionsMissionsLayout());
    }

    public static function promotionsMissionsLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::promotionsMissionsLayout(), status: true);
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'toggle'|'fieldset', label: string, helperLines?: array{desktop: int, mobile: int}, span?: int, fieldsetColumns?: int, fieldsetCount?: int, build: Closure}>}>
     */
    private static function promotionsMissionsLayout(): array
    {
        return [
            [
                'heading' => 'Công tắc tính năng Khuyến mãi, Giờ vàng & Chia sẻ',
                'description' => 'Bật hoặc tắt ngay từng tính năng tăng trưởng mà không cần can thiệp kỹ thuật.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật nhập Mã ưu đãi',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'promo_codes_enabled',
                            'Bật nhập Mã ưu đãi',
                            'Cho phép thành viên đổi mã thưởng ví, vé tăng hoàn tiền hoặc mã giảm giá gói VIP.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật chiến dịch Giờ vàng tăng hoàn tiền',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'flash_deals_enabled',
                            'Bật chiến dịch Giờ vàng tăng hoàn tiền',
                            'Hiển thị thông báo khung giờ ưu đãi và tự động cộng thêm hoàn tiền cho đơn đặt trong thời gian diễn ra chiến dịch.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật Điểm danh & Nhiệm vụ thành viên',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'missions_enabled',
                            'Bật Điểm danh & Nhiệm vụ thành viên',
                            'Cho phép thành viên điểm danh 7 ngày và nhận thưởng hoàn thành nhiệm vụ.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật Thẻ chia sẻ mạng xã hội',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'share_cards_enabled',
                            'Bật Thẻ chia sẻ mạng xã hội',
                            'Hiển thị tùy chọn tạo ảnh chia sẻ kèm mã mời (khuyến nghị giữ tắt để giao diện gọn nhẹ).',
                        ),
                    ],
                ],
            ],
            [
                'heading' => 'Điểm danh chuỗi 7 ngày & Ngân sách Nhiệm vụ',
                'description' => 'Khi quỹ nhiệm vụ ngày hết, hệ thống tự chuyển thưởng điểm danh sang Vé tăng hoàn +3% (24 giờ) để không vượt trần chi tiền mặt.',
                'columns' => 3,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Ngân sách nhiệm vụ/ngày',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::moneyVnd('missions_daily_budget_vnd', 'Ngân sách nhiệm vụ/ngày', 0, 50000000)
                            ->required()
                            ->helperText('Ngân sách riêng mỗi ngày cho điểm danh & nhiệm vụ (không được vượt quá Ngân sách khuyến mãi mỗi ngày và được tính chung trong tổng quỹ khuyến mãi ngày/tháng). Mặc định: 200.000đ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Vé Boost mốc chuỗi ngày 3',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('checkin_day3_boost_percent', 'Vé Boost mốc chuỗi ngày 3', 0, 20)
                            ->required()
                            ->helperText('% cộng thêm cho vé Boost 24h tặng khi chạm chuỗi ngày 3 (0% = tắt). Mặc định: 5%.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Vé Boost mốc chuỗi ngày 7',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::percentage('checkin_day7_boost_percent', 'Vé Boost mốc chuỗi ngày 7', 0, 25)
                            ->required()
                            ->helperText('% cộng thêm cho vé Boost 24h tặng khi hoàn thành chuỗi 7 ngày (0% = tắt). Mặc định: 8%.'),
                    ],
                    [
                        'kind' => 'fieldset',
                        'label' => 'Phần thưởng tiền mặt chuỗi điểm danh 7 ngày (0đ – 50.000đ / ngày)',
                        'span' => 3,
                        'fieldsetColumns' => 7,
                        'fieldsetCount' => 7,
                        'fieldsetDefaultColumns' => 2,
                        'build' => static function (): Fieldset {
                            $checkinDayFields = [];
                            foreach (range(1, 7) as $day) {
                                $hint = match ($day) {
                                    3 => 'Mốc ngày 3 (+ Vé Boost)',
                                    7 => 'Mốc ngày 7 (+ Vé Boost)',
                                    default => null,
                                };
                                $field = SettingsFieldFactory::moneyVnd("checkin_streak_rewards.day_{$day}", "Thưởng ngày {$day}", 0, 50000)->required();
                                if ($hint !== null) {
                                    $field->helperText($hint);
                                }
                                $checkinDayFields[] = $field;
                            }

                            return Fieldset::make('Phần thưởng tiền mặt chuỗi điểm danh 7 ngày (0đ – 50.000đ / ngày)')
                                ->columns(['default' => 2, 'md' => 4, 'xl' => 7])
                                ->schema($checkinDayFields)
                                ->columnSpanFull();
                        },
                    ],
                ],
            ],
        ];
    }
}

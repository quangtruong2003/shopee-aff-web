<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use App\Support\VietnamBanks;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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
        return [
            Section::make('Ngưỡng bảo vệ biên lợi nhuận')
                ->description('Đảm bảo mọi đơn hàng luôn giữ lại phần lãi dương cho chủ trang sau khi trừ hoàn tiền gốc, ưu đãi cộng thêm (VIP / Giờ vàng / Vé thưởng) và hoa hồng giới thiệu.')
                ->columns(2)
                ->schema([
                    Placeholder::make('margin_guardrail_formula')
                        ->label('Ví dụ minh họa chia tiền thực tế trên 1 đơn hàng mẫu')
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

                            $toneStyle = $isConflict
                                ? 'background: var(--shopee-error-surface); border-color: var(--shopee-error-line); color: var(--shopee-error-ink);'
                                : 'background: var(--shopee-success-surface); border-color: var(--shopee-success-line); color: var(--shopee-success-ink);';

                            $summaryLine = $isConflict
                                ? "Cảnh báo cấu hình xung đột: Với mỗi <strong>100.000đ</strong> hoa hồng Shopee thực nhận, hoàn tiền gốc ({$baseRate}% = <strong>{$baseCashbackVnd}đ</strong>) đang vượt trần chi trả tối đa ({$maxPayoutPct}% = <strong>{$maxPayoutVnd}đ</strong>). Hãy giảm tỷ lệ hoàn tiền gốc hoặc giảm Biên lợi nhuận tối thiểu trước khi lưu."
                                : "Ví dụ đơn có <strong>100.000đ</strong> hoa hồng Shopee thực nhận: chủ trang giữ tối thiểu <strong>{$minKeepVnd}đ ({$minMargin}%)</strong> · tổng chi tối đa cho người mua &amp; người giới thiệu là <strong>{$maxPayoutVnd}đ ({$maxPayoutPct}%)</strong>.";

                            $detailLine = $isConflict
                                ? 'Mọi khoản thưởng cộng thêm và hoa hồng giới thiệu sẽ bị tự động cắt về 0đ cho đến khi xử lý xung đột trên.'
                                : "Trong đó: hoàn tiền gốc <strong>{$baseCashbackVnd}đ ({$baseRate}%)</strong> · dư địa còn lại tối đa cho thưởng cộng thêm &amp; giới thiệu là <strong>{$remainingPoolVnd}đ ({$remainingPoolPct}%)</strong> (riêng thưởng cộng thêm người mua tối đa <strong>{$effectiveBoostVnd}đ</strong>, tương ứng +{$effectiveBoostPct}%). Báo cáo Lợi nhuận sẽ bật cảnh báo đỏ khi biên thực tế xuống dưới <strong>{$alertThreshold}%</strong>.";

                            return new HtmlString(
                                '<div style="padding: 0.75rem 0.9rem; border-radius: 0.625rem; border: 1px solid; font-size: 0.84rem; line-height: 1.55; '.$toneStyle.'">'
                                .'<div>'.$summaryLine.'</div>'
                                .'<div style="margin-top: 0.35rem;">'.$detailLine.'</div>'
                                .'</div>'
                            );
                        })
                        ->columnSpanFull(),

                    SettingsFieldFactory::percentage('min_platform_margin_percent', 'Biên lợi nhuận tối thiểu giữ lại', 5, 60)
                        ->required()
                        ->live()
                        ->helperText('Tỷ lệ % hoa hồng Shopee tối thiểu chủ trang bắt buộc giữ lại trên mỗi đơn hàng (5%–60%). Ví dụ 15% = giữ tối thiểu 15.000đ trên mỗi 100.000đ hoa hồng. Mặc định: 15%.'),

                    SettingsFieldFactory::percentage('margin_alert_buffer_percent', 'Đệm cảnh báo sớm biên lợi nhuận', 1, 15)
                        ->required()
                        ->live()
                        ->helperText('Bật cảnh báo đỏ trên báo cáo Lợi nhuận khi biên lợi nhuận ròng thấp hơn (Biên tối thiểu + Đệm). Ví dụ: tối thiểu 15% + đệm 3% → cảnh báo khi dưới 18%. Mặc định: 3%.'),

                    SettingsFieldFactory::percentage('max_buyer_boost_percent', 'Trần thưởng cộng thêm tối đa cho người mua', 0, 30)
                        ->required()
                        ->live()
                        ->helperText('Tổng % cộng thêm tối đa từ gói VIP, chiến dịch Giờ vàng và Vé thưởng trên 1 đơn hàng (0%–30%). Mặc định: 10%.'),

                    SettingsFieldFactory::moneyVnd('max_order_bonus_vnd', 'Trần thưởng cộng thêm tối đa mỗi đơn', 0, 5000000)
                        ->required()
                        ->helperText('Giới hạn tuyệt đối bằng tiền mặt (VNĐ) cho phần thưởng cộng thêm trên 1 đơn hàng. Ví dụ: dù đơn rất lớn, phần thưởng cộng thêm tối đa vẫn không vượt quá 100.000đ. Mặc định: 100.000đ.'),
                ]),

            Section::make('Ngân sách khuyến mãi toàn hệ thống')
                ->description('Khống chế tổng chi khuyến mãi cho mã ưu đãi, thưởng giới thiệu cố định, điểm danh và nhiệm vụ nhằm kiểm soát chặt chi phí marketing.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::moneyVnd('promo_daily_budget_vnd', 'Ngân sách khuyến mãi mỗi ngày', 0, 100000000)
                        ->required()
                        ->helperText('Tự động dừng chi thưởng tiền mặt trong ngày (múi giờ Việt Nam) khi chạm hạn mức này. Không được lớn hơn ngân sách tháng. Mặc định: 500.000đ.'),

                    SettingsFieldFactory::moneyVnd('promo_monthly_budget_vnd', 'Ngân sách khuyến mãi mỗi tháng', 0, 2000000000)
                        ->required()
                        ->helperText('Tổng trần chi khuyến mãi cộng dồn trong tháng dương lịch. Mặc định: 10.000.000đ.'),
                ]),
        ];
    }

    /**
     * @return list<Section>
     */
    public static function referral(): array
    {
        $tierMeta = [
            'bronze' => ['label' => 'Hạng Đồng (Bronze)', 'desc' => 'Hạng khởi điểm cho mọi thành viên giới thiệu mới.'],
            'silver' => ['label' => 'Hạng Bạc (Silver)', 'desc' => 'Nâng cấp khi đạt ngưỡng bạn đủ điều kiện và doanh số hoa hồng.'],
            'gold' => ['label' => 'Hạng Vàng (Gold)', 'desc' => 'Dành cho cộng tác viên tăng trưởng mạnh và ổn định.'],
            'diamond' => ['label' => 'Hạng Kim Cương (Diamond)', 'desc' => 'Hạng đối tác cao nhất với tỷ lệ chia sẻ tối ưu.'],
        ];

        $tierFieldsets = [];
        foreach ($tierMeta as $tierKey => $meta) {
            $tierFieldsets[] = Fieldset::make($meta['label'])
                ->columns(4)
                ->schema([
                    SettingsFieldFactory::count(
                        "referral_tier_config.{$tierKey}.min_referees",
                        'Bạn đủ ĐK tối thiểu',
                        'người',
                        0,
                        100000,
                    )->required(),

                    SettingsFieldFactory::moneyVnd(
                        "referral_tier_config.{$tierKey}.min_comm_vnd",
                        'Tổng HH ròng tối thiểu',
                        0,
                        2000000000,
                    )->required(),

                    SettingsFieldFactory::percentage(
                        "referral_tier_config.{$tierKey}.order_rate",
                        '% HH từ đơn hàng',
                        0,
                        40,
                    )->required(),

                    SettingsFieldFactory::percentage(
                        "referral_tier_config.{$tierKey}.vip_rate",
                        '% HH khi bạn mua VIP',
                        0,
                        40,
                    )->required(),
                ])
                ->columnSpanFull();
        }

        return [
            Section::make('Cơ chế ghi nhận & Chu kỳ trả thưởng giới thiệu')
                ->description('Kiểm soát việc bật/tắt chương trình giới thiệu, quy tắc ghi nhận link, thời hạn hưởng hoa hồng và thời gian tạm giữ chống hoàn hủy.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'referral_enabled',
                        'Bật chương trình Giới thiệu & Cộng tác viên',
                        'Khi tắt: ẩn link mời bạn, ngừng ghi nhận lượt giới thiệu mới và ngừng phát sinh hoa hồng giới thiệu mới.',
                    ),

                    Select::make('referral_attribution_mode')
                        ->label('Chế độ ghi nhận người giới thiệu')
                        ->options([
                            'first_touch' => 'Lần nhấn đầu tiên (ghi nhận người mời đầu tiên)',
                            'last_touch' => 'Lần nhấn gần nhất (ghi nhận người mời cuối cùng)',
                        ])
                        ->required()
                        ->native(false)
                        ->helperText('Quyết định người mời nào được ghi nhận khi khách bấm nhiều link mời khác nhau trước khi đăng ký.'),

                    SettingsFieldFactory::duration('referral_cookie_ttl_days', 'Thời hạn lưu mã giới thiệu trên trình duyệt', 'ngày', 1, 180)
                        ->required()
                        ->helperText('Số ngày trình duyệt khách ghi nhớ người giới thiệu sau khi bấm link mời (1–180 ngày). Mặc định: 30 ngày.'),

                    SettingsFieldFactory::duration('referral_post_signup_bind_hours', 'Cửa sổ nhập mã sau đăng ký', 'giờ', 0, 168)
                        ->required()
                        ->helperText('Cho phép thành viên mới nhập mã giới thiệu thủ công trong X giờ sau khi tạo tài khoản (0 = tắt). Mặc định: 24 giờ.'),

                    SettingsFieldFactory::duration('referral_reward_duration_days', 'Thời hạn hưởng hoa hồng mỗi bạn', 'ngày', 0, 3650)
                        ->required()
                        ->helperText('Số ngày tính từ lúc đăng ký mà người mời nhận hoa hồng từ đơn của bạn mới (0 = trọn đời). Mặc định: 365 ngày.'),

                    SettingsFieldFactory::duration('referral_hold_days', 'Thời gian tạm giữ hoa hồng giới thiệu', 'ngày', 0, 90)
                        ->required()
                        ->helperText('Số ngày tạm giữ sau khi đơn Shopee hoàn thành để phòng trường hợp trả hàng/hoàn tiền trước khi mở khóa sang ví Khả dụng. Mặc định: 7 ngày.'),
                ]),

            Section::make('Thưởng kích hoạt & Trần hoa hồng mỗi đơn')
                ->description('Thưởng cố định 1 lần khi người được mời đạt đơn hợp lệ đầu tiên và mức trần bảo vệ mỗi giao dịch.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'referral_activation_bonus_enabled',
                        'Bật thưởng kích hoạt đơn đầu hợp lệ',
                        'Chi thưởng cố định cho người mời và/hoặc quà chào mừng cho bạn mới khi tổng hoa hồng đơn đã mở khóa đạt ngưỡng.',
                    )->columnSpanFull(),

                    SettingsFieldFactory::moneyVnd('referral_qualifying_comm_min_vnd', 'Ngưỡng hoa hồng ròng kích hoạt tối thiểu', 10000, 1000000)
                        ->required()
                        ->helperText('Tổng hoa hồng ròng tích lũy từ đơn đã mở khóa của bạn mới để tính "Đủ điều kiện". Mặc định: 50.000đ.'),

                    SettingsFieldFactory::moneyVnd('referral_max_commission_per_order_vnd', 'Trần hoa hồng giới thiệu tối đa mỗi đơn', 0, 5000000)
                        ->required()
                        ->helperText('Giới hạn số tiền hoa hồng giới thiệu tối đa trên 1 đơn hàng (0 = không giới hạn riêng). Mặc định: 200.000đ.'),

                    SettingsFieldFactory::moneyVnd('referral_referrer_fixed_bonus_vnd', 'Thưởng cố định cho người mời', 0, 200000)
                        ->required()
                        ->helperText('Thưởng một lần khi bạn mới đạt đủ điều kiện. Mặc định: 5.000đ.'),

                    SettingsFieldFactory::moneyVnd('referral_referee_welcome_bonus_vnd', 'Quà chào mừng cho người được mời', 0, 200000)
                        ->required()
                        ->helperText('Cộng vào ví khả dụng của bạn mới sau khi hoàn tất đơn đủ điều kiện. Mặc định: 5.000đ.'),
                ]),

            Section::make('Bậc thang hạng Cộng tác viên')
                ->description('Ngưỡng và tỷ lệ % phải tăng dần hoặc bằng nhau từ Đồng → Bạc → Vàng → Kim Cương. Mọi mức chi trả đều nằm trong giới hạn biên lợi nhuận tối thiểu đã cài đặt.')
                ->columns(1)
                ->schema($tierFieldsets),

            Section::make('Kiểm soát gian lận tự động')
                ->description('Tự động gắn cờ kiểm duyệt khi phát hiện hành vi tự giới thiệu, trùng tài khoản ngân hàng hoặc đăng ký bất thường cùng địa chỉ mạng.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::count('referral_auto_flag_ip_daily_limit', 'Giới hạn đăng ký nghi ngờ mỗi IP / ngày', 'tài khoản', 1, 50)
                        ->required()
                        ->helperText('Vượt ngưỡng này trong 24 giờ trên cùng địa chỉ mạng sẽ tự động gắn cờ chờ quản trị viên duyệt. Mặc định: 3.'),

                    SettingsFieldFactory::featureToggle(
                        'referral_block_same_bank_account',
                        'Chặn tự giới thiệu trùng số tài khoản ngân hàng',
                        'Tự động phát hiện và gắn cờ kiểm duyệt nếu người mời và người được mời dùng chung số tài khoản ngân hàng rút tiền (so khớp bằng mã hóa một chiều bảo mật, không làm lộ số tài khoản).',
                    ),
                ]),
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
        return [
            Section::make('Chính sách Gói thành viên VIP')
                ->description('Bật/tắt gói VIP nâng tỷ lệ hoàn tiền, hỗ trợ đổi trực tiếp bằng số dư ví khả dụng và thanh toán chuyển khoản VietQR.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'vip_enabled',
                        'Bật tính năng thành viên VIP',
                        'Khi tắt: ẩn trang mua gói VIP mới, quyền lợi các gói VIP đang còn hạn vẫn tiếp tục hoạt động đến ngày hết hạn.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'vip_wallet_conversion_enabled',
                        'Cho phép đổi số dư ví khả dụng sang VIP',
                        'Kích hoạt tức thì và khấu trừ trực tiếp vào số dư ví khả dụng (giảm chi phí rút tiền và tăng tỷ lệ giữ chân).',
                    ),

                    SettingsFieldFactory::percentage('vip_wallet_discount_percent', 'Chiết khấu khi mua VIP bằng số dư ví', 0, 30)
                        ->required()
                        ->helperText('Mức giảm giá khuyến khích thành viên dùng số dư ví thay vì rút tiền mặt (0%–30%). Mặc định: 10%.'),

                    SettingsFieldFactory::featureToggle(
                        'vip_vietqr_enabled',
                        'Cho phép thanh toán VIP qua chuyển khoản VietQR',
                        'Hiển thị mã VietQR chuyển khoản ngân hàng để Admin đối soát và duyệt thủ công.',
                    ),
                ]),

            Section::make('Tài khoản ngân hàng nhận thanh toán VIP (VietQR)')
                ->description('Số tài khoản được mã hóa trước khi lưu vào cơ sở dữ liệu và không bao giờ hiển thị dạng văn bản thuần trên biểu mẫu.')
                ->columns(2)
                ->schema([
                    Select::make('vip_receiving_bank_code')
                        ->label('Ngân hàng nhận thanh toán VIP')
                        ->options(VietnamBanks::options())
                        ->searchable()
                        ->nullable()
                        ->placeholder('Chọn ngân hàng nhận VietQR')
                        ->helperText('Ngân hàng hiển thị trên mã VietQR khi thành viên mua gói VIP.'),

                    SettingsFieldFactory::secretKey('vip_receiving_bank_account', 'Số tài khoản ngân hàng nhận VIP')
                        ->placeholder('Nhập STK mới để cập nhật (để trống nếu giữ nguyên)')
                        ->maxLength(32)
                        ->helperText(fn (): string => $vipBankAccountStatus())
                        ->hintActions($clearVipBankAccountActions()),

                    TextInput::make('vip_receiving_bank_name')
                        ->label('Tên chủ tài khoản nhận VIP')
                        ->placeholder('NGUYEN VAN A')
                        ->maxLength(120)
                        ->helperText('Tự động chuẩn hóa IN HOA không dấu khi lưu để đồng bộ hiển thị VietQR.'),

                    TextInput::make('vip_transfer_prefix')
                        ->label('Tiền tố nội dung chuyển khoản VIP')
                        ->placeholder(AppSetting::DEFAULT_VIP_TRANSFER_PREFIX)
                        ->regex('/^[A-Za-z0-9]{2,8}$/')
                        ->maxLength(8)
                        ->required()
                        ->helperText('2–8 ký tự chữ không dấu hoặc số (mặc định: VIP). Ví dụ: VIP → nội dung CK dạng VIP8F2K9A.'),
                ]),
        ];
    }

    /**
     * @return list<Section>
     */
    public static function promotionsMissions(): array
    {
        $checkinDayFields = [];
        foreach (range(1, 7) as $day) {
            $hint = match ($day) {
                3 => 'Mốc ngày 3 (+ Vé Boost)',
                7 => 'Mốc ngày 7 (+ Vé Boost)',
                default => null,
            };

            $field = SettingsFieldFactory::moneyVnd(
                "checkin_streak_rewards.day_{$day}",
                "Thưởng ngày {$day}",
                0,
                50000,
            )->required();

            if ($hint !== null) {
                $field->helperText($hint);
            }

            $checkinDayFields[] = $field;
        }

        return [
            Section::make('Công tắc tính năng Khuyến mãi, Giờ vàng & Chia sẻ')
                ->description('Bật hoặc tắt ngay từng tính năng tăng trưởng mà không cần can thiệp kỹ thuật.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'promo_codes_enabled',
                        'Bật nhập Mã ưu đãi',
                        'Cho phép thành viên đổi mã thưởng ví, vé tăng hoàn tiền hoặc mã giảm giá gói VIP.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'flash_deals_enabled',
                        'Bật chiến dịch Giờ vàng tăng hoàn tiền',
                        'Hiển thị thông báo khung giờ ưu đãi và tự động cộng thêm hoàn tiền cho đơn đặt trong thời gian diễn ra chiến dịch.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'missions_enabled',
                        'Bật Điểm danh & Nhiệm vụ thành viên',
                        'Cho phép thành viên điểm danh 7 ngày và nhận thưởng hoàn thành nhiệm vụ.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'share_cards_enabled',
                        'Bật Thẻ chia sẻ mạng xã hội',
                        'Hiển thị tùy chọn tạo ảnh chia sẻ kèm mã mời (khuyến nghị giữ tắt để giao diện gọn nhẹ).',
                    ),
                ]),

            Section::make('Điểm danh chuỗi 7 ngày & Ngân sách Nhiệm vụ')
                ->description('Khi quỹ nhiệm vụ ngày hết, hệ thống tự chuyển thưởng điểm danh sang Vé tăng hoàn +3% (24 giờ) để không vượt trần chi tiền mặt.')
                ->columns(3)
                ->schema([
                    SettingsFieldFactory::moneyVnd('missions_daily_budget_vnd', 'Ngân sách điểm danh & nhiệm vụ / ngày', 0, 50000000)
                        ->required()
                        ->helperText('Ngân sách riêng mỗi ngày cho điểm danh & nhiệm vụ (không được vượt quá Ngân sách khuyến mãi mỗi ngày và được tính chung trong tổng quỹ khuyến mãi ngày/tháng). Mặc định: 200.000đ.'),

                    SettingsFieldFactory::percentage('checkin_day3_boost_percent', 'Vé Boost mốc chuỗi ngày 3', 0, 20)
                        ->required()
                        ->helperText('% cộng thêm cho vé Boost 24h tặng khi chạm chuỗi ngày 3 (0% = tắt). Mặc định: 5%.'),

                    SettingsFieldFactory::percentage('checkin_day7_boost_percent', 'Vé Boost mốc chuỗi ngày 7', 0, 25)
                        ->required()
                        ->helperText('% cộng thêm cho vé Boost 24h tặng khi hoàn thành chuỗi 7 ngày (0% = tắt). Mặc định: 8%.'),

                    Fieldset::make('Phần thưởng tiền mặt chuỗi điểm danh 7 ngày (0đ – 50.000đ / ngày)')
                        ->columns(['default' => 2, 'md' => 4, 'xl' => 7])
                        ->schema($checkinDayFields)
                        ->columnSpanFull(),
                ]),
        ];
    }
}

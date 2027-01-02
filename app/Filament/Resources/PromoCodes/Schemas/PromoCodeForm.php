<?php

namespace App\Filament\Resources\PromoCodes\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use App\Models\PromoCode;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class PromoCodeForm
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(string $purpose): AdminLoadingRegion
    {
        return self::layout()->loadingRegion($purpose);
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Mã khuyến mãi & phần thưởng',
                    description: null,
                    columns: Tracks::fixed(['md' => 2, 'xl' => 4]),
                    span: $full,
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Mã khuyến mãi',
                            helper: '3–32 ký tự: chữ không dấu, số, _ hoặc -. Mã tự chuyển thành chữ hoa.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('code')
                                ->label($label)
                                ->placeholder('SALE1212')
                                ->required()
                                ->maxLength(32)
                                ->regex('/^[A-Za-z0-9_-]{3,32}$/')
                                ->unique(ignoreRecord: true)
                                ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)))
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Tên chương trình',
                            make: static fn (string $label): TextInput => TextInput::make('name')
                                ->label($label)
                                ->placeholder('Ưu đãi 12.12')
                                ->required()
                                ->maxLength(120),
                        ),
                        Node::field(
                            kind: 'select',
                            label: 'Loại phần thưởng',
                            make: static fn (string $label): Select => Select::make('reward_type')
                                ->label($label)
                                ->options([
                                    PromoCode::REWARD_CASHBACK_BOOST_TICKET => 'Vé tăng hoàn tiền (%)',
                                    PromoCode::REWARD_FIXED_WALLET_BONUS => 'Thưởng tiền mặt vào ví (VNĐ)',
                                    PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'Giảm giá gói VIP (%)',
                                ])
                                ->default(PromoCode::REWARD_CASHBACK_BOOST_TICKET)
                                ->live()
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Phần trăm tăng hoàn tiền (%)',
                            helper: 'Tối đa 30%. Trần hệ thống được giới hạn theo biên lợi nhuận tối thiểu.',
                            make: static fn (string $label, ?string $helper): TextInput => MoneyInput::make('reward_value')
                                ->label(fn (Get $get): string => match ($get('reward_type')) {
                                    PromoCode::REWARD_FIXED_WALLET_BONUS => 'Tiền thưởng vào ví',
                                    PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'Mức giảm giá VIP',
                                    default => 'Phần trăm tăng hoàn tiền (%)',
                                })
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(fn (Get $get): int => match ($get('reward_type')) {
                                    PromoCode::REWARD_FIXED_WALLET_BONUS => 5_000_000,
                                    PromoCode::REWARD_CASHBACK_BOOST_TICKET => 30,
                                    default => 100,
                                })
                                ->live(onBlur: true)
                                ->suffix(fn (Get $get): string => $get('reward_type') === PromoCode::REWARD_FIXED_WALLET_BONUS ? 'đ' : '%')
                                ->helperText(function (Get $get): HtmlString|string {
                                    $rewardType = $get('reward_type') ?? PromoCode::REWARD_CASHBACK_BOOST_TICKET;
                                    if ($rewardType === PromoCode::REWARD_FIXED_WALLET_BONUS) {
                                        return 'Tối đa 5.000.000đ/lượt, trong hạn mức khuyến mãi ngày và tháng.';
                                    }

                                    if ($rewardType === PromoCode::REWARD_VIP_DISCOUNT_PERCENT) {
                                        return 'Giảm 1–100% trên giá gói VIP.';
                                    }

                                    $settings = AppSetting::current();
                                    $maxBoost = $settings->effectiveMaxBuyerBoostPercent();
                                    $baseRate = (int) $settings->default_cashback_rate;
                                    $minMargin = $settings->effectiveMinPlatformMarginPercent();
                                    $remainingRoom = max(0, 100 - $minMargin - $baseRate);
                                    $effectiveLimit = min($maxBoost, $remainingRoom);
                                    $value = (int) preg_replace('/\D+/', '', (string) $get('reward_value'));

                                    if ($value > $maxBoost) {
                                        return new HtmlString(
                                            '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                            ."Cảnh báo: Mức +{$value}% vượt trần cộng thêm tối đa cho người mua ({$maxBoost}%). Hệ thống sẽ tự động cắt xuống tối đa +{$effectiveLimit}% khi áp dụng lên đơn hàng."
                                            .'</span>'
                                        );
                                    }

                                    return "Nhập tối đa 30%. Trần hệ thống: +{$maxBoost}%; dư địa: +{$remainingRoom}%.";
                                })
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Trần ưu đãi mỗi lượt',
                            helper: 'Áp dụng cho vé tăng hoàn hoặc mã giảm giá VIP. Để trống nếu dùng mặc định.',
                            make: static fn (string $label, ?string $helper): TextInput => MoneyInput::make('max_discount_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(10_000_000)
                                ->suffix('đ')
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Ngân sách riêng của mã',
                            helper: 'Để trống để dùng ngân sách khuyến mãi chung.',
                            make: static fn (string $label, ?string $helper): TextInput => MoneyInput::make('budget_cap_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(2_000_000_000)
                                ->suffix('đ')
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Hoa hồng ròng tối thiểu',
                            make: static fn (string $label): TextInput => MoneyInput::make('min_commission_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(1_000_000_000)
                                ->default(0)
                                ->suffix('đ')
                                ->required(),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextInput => TextInput::make('ticket_ttl_hours')
                                ->label('Hạn dùng vé tăng hoàn')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(8760)
                                ->default(48)
                                ->suffix('giờ')
                                ->visible(fn (Get $get): bool => ($get('reward_type') ?? PromoCode::REWARD_CASHBACK_BOOST_TICKET) === PromoCode::REWARD_CASHBACK_BOOST_TICKET)
                                ->required(fn (Get $get): bool => ($get('reward_type') ?? PromoCode::REWARD_CASHBACK_BOOST_TICKET) === PromoCode::REWARD_CASHBACK_BOOST_TICKET),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Đối tượng và lượt dùng',
                    description: null,
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tổng lượt dùng tối đa',
                            helper: 'Để trống nếu không giới hạn tổng lượt.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('max_total_uses')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Số lượt tối đa / thành viên',
                            make: static fn (string $label): TextInput => TextInput::make('max_uses_per_user')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(1000)
                                ->default(1)
                                ->required(),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Chỉ người chưa có đơn hoàn',
                            make: static fn (string $label): Toggle => Toggle::make('first_order_only')
                                ->label($label)
                                ->default(false)
                                ->inline(false),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Chỉ thành viên VIP',
                            make: static fn (string $label): Toggle => Toggle::make('vip_only')
                                ->label($label)
                                ->default(false)
                                ->inline(false),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Lịch áp dụng & mô tả',
                    description: 'Mã áp dụng khi đang bật và trong thời gian đã chọn.',
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'datetime',
                            label: 'Bắt đầu áp dụng',
                            make: static fn (string $label): DateTimePicker => DateTimePicker::make('starts_at')
                                ->label($label)
                                ->placeholder('Áp dụng ngay')
                                ->live(onBlur: true),
                        ),
                        Node::field(
                            kind: 'datetime',
                            label: 'Kết thúc áp dụng',
                            make: static fn (string $label): DateTimePicker => DateTimePicker::make('ends_at')
                                ->label($label)
                                ->placeholder('Không giới hạn')
                                ->rules(fn (Get $get): array => filled($get('starts_at')) ? ['after:starts_at'] : []),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Đang kích hoạt',
                            make: static fn (string $label): Toggle => Toggle::make('is_active')
                                ->label($label)
                                ->default(true)
                                ->inline(false),
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Mô tả ngắn',
                            rows: 3,
                            span: $full,
                            make: static fn (string $label, ?string $helper, ?int $rows): Textarea => Textarea::make('description')
                                ->label($label)
                                ->rows($rows)
                                ->maxLength(500),
                        ),
                    ],
                ),
                Node::readyOnly(
                    make: static fn () => AdminStepUp::operationalPasswordField(),
                    span: $full,
                ),
            ],
        );
    }
}

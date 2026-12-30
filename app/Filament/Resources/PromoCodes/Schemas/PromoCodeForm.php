<?php

namespace App\Filament\Resources\PromoCodes\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use App\Models\PromoCode;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class PromoCodeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin mã khuyến mãi')
                    ->description('Tạo mã phát vé tăng hoàn tiền, cộng thưởng ví hoặc giảm giá khi nâng cấp gói VIP.')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextInput::make('code')
                            ->label('Mã khuyến mãi')
                            ->placeholder('SALE1212')
                            ->required()
                            ->maxLength(32)
                            ->regex('/^[A-Za-z0-9_-]{3,32}$/')
                            ->unique(ignoreRecord: true)
                            ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)))
                            ->helperText('Tự động chuyển sang chữ IN HOA (3–32 ký tự: chữ cái không dấu, số, _ hoặc -).'),

                        TextInput::make('name')
                            ->label('Tên chương trình')
                            ->placeholder('Ví dụ: Ưu đãi ngày đôi 12.12')
                            ->required()
                            ->maxLength(120),

                        Textarea::make('description')
                            ->label('Mô tả ngắn')
                            ->rows(3)
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ]),

                Section::make('Cấu hình phần thưởng')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Select::make('reward_type')
                            ->label('Loại phần thưởng')
                            ->options([
                                PromoCode::REWARD_CASHBACK_BOOST_TICKET => 'Vé tăng hoàn tiền (%)',
                                PromoCode::REWARD_FIXED_WALLET_BONUS => 'Thưởng tiền mặt vào ví (VNĐ)',
                                PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'Giảm giá gói VIP (%)',
                            ])
                            ->default(PromoCode::REWARD_CASHBACK_BOOST_TICKET)
                            ->live()
                            ->required(),

                        MoneyInput::make('reward_value')
                            ->label(fn (Get $get): string => match ($get('reward_type')) {
                                PromoCode::REWARD_FIXED_WALLET_BONUS => 'Số tiền thưởng vào ví (VNĐ)',
                                PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'Phần trăm giảm giá VIP (%)',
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
                                    return 'Tối đa 5.000.000đ mỗi lượt đổi và luôn bị khống chế bởi ngân sách khuyến mãi ngày/tháng.';
                                }

                                if ($rewardType === PromoCode::REWARD_VIP_DISCOUNT_PERCENT) {
                                    return 'Phần trăm giảm trực tiếp trên giá gói VIP (1%–100%).';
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

                                return "Tối đa 30%. Trần thưởng cộng thêm hiện tại của hệ thống là +{$maxBoost}% (dư địa biên lợi nhuận: +{$remainingRoom}%).";
                            })
                            ->required(),

                        MoneyInput::make('max_discount_vnd')
                            ->label('Trần ưu đãi tối đa (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->suffix('đ')
                            ->helperText('Áp dụng cho vé tăng hoàn hoặc mã giảm giá VIP. Để trống nếu dùng mặc định.'),

                        MoneyInput::make('min_commission_vnd')
                            ->label('Hoa hồng ròng tối thiểu (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000)
                            ->default(0)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('ticket_ttl_hours')
                            ->label('Hạn dùng vé tăng hoàn (giờ)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(8760)
                            ->default(48)
                            ->suffix('giờ')
                            ->visible(fn (Get $get): bool => ($get('reward_type') ?? PromoCode::REWARD_CASHBACK_BOOST_TICKET) === PromoCode::REWARD_CASHBACK_BOOST_TICKET)
                            ->required(fn (Get $get): bool => ($get('reward_type') ?? PromoCode::REWARD_CASHBACK_BOOST_TICKET) === PromoCode::REWARD_CASHBACK_BOOST_TICKET),

                        MoneyInput::make('budget_cap_vnd')
                            ->label('Giới hạn ngân sách mã (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(2_000_000_000)
                            ->suffix('đ')
                            ->helperText('Để trống nếu chỉ giới hạn theo ngân sách KM chung của hệ thống.'),
                    ]),

                Section::make('Giới hạn lượt dùng, đối tượng & Thời gian')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextInput::make('max_total_uses')
                            ->label('Tổng số lượt dùng tối đa')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->helperText('Để trống nếu không giới hạn tổng lượt.'),

                        TextInput::make('max_uses_per_user')
                            ->label('Số lượt tối đa / thành viên')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(1000)
                            ->default(1)
                            ->required(),

                        Toggle::make('is_active')
                            ->label('Đang kích hoạt')
                            ->default(true)
                            ->inline(false),

                        Toggle::make('first_order_only')
                            ->label('Chỉ dành cho thành viên chưa có đơn hoàn')
                            ->default(false)
                            ->inline(false),

                        Toggle::make('vip_only')
                            ->label('Chỉ dành cho thành viên VIP')
                            ->default(false)
                            ->inline(false),

                        DateTimePicker::make('starts_at')
                            ->label('Bắt đầu áp dụng')
                            ->placeholder('Áp dụng ngay')
                            ->live(onBlur: true),

                        DateTimePicker::make('ends_at')
                            ->label('Kết thúc áp dụng')
                            ->placeholder('Không giới hạn')
                            ->rules(fn (Get $get): array => filled($get('starts_at')) ? ['after:starts_at'] : []),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }
}

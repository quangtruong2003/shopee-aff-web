<?php

namespace App\Filament\Resources\Missions\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use App\Models\Mission;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class MissionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin nhiệm vụ')
                    ->description('Cấu hình các nhiệm vụ có mục tiêu rõ ràng để thúc đẩy thành viên liên kết Telegram, mua đơn đầu tiên hoặc mời bạn bè.')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextInput::make('title')
                            ->label('Tên nhiệm vụ')
                            ->placeholder('Ví dụ: Đơn hàng hoàn tiền đầu tiên')
                            ->required()
                            ->maxLength(140)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                if ($operation === 'create' && blank($get('key')) && filled($state)) {
                                    $set('key', Str::limit(Str::slug($state), 48, ''));
                                }
                            }),

                        TextInput::make('key')
                            ->label('Khóa định danh (key)')
                            ->placeholder('first-unlocked-order')
                            ->required()
                            ->maxLength(48)
                            ->regex('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D')
                            ->unique(ignoreRecord: true)
                            ->helperText('Chỉ dùng chữ thường không dấu, số, dấu gạch ngang hoặc gạch dưới.'),

                        Textarea::make('description')
                            ->label('Mô tả điều kiện & phần thưởng')
                            ->rows(3)
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ]),

                Section::make('Điều kiện hoàn thành & Chu kỳ')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Select::make('mission_type')
                            ->label('Loại nhiệm vụ')
                            ->options([
                                Mission::TYPE_LINK_TELEGRAM => 'Liên kết Telegram',
                                Mission::TYPE_FIRST_UNLOCKED_ORDER => 'Đơn hoàn tiền đầu tiên',
                                Mission::TYPE_FIRST_QUALIFIED_REFERRAL => 'Giới thiệu bạn bè đầu tiên',
                                Mission::TYPE_MONTHLY_ORDERS => 'Đơn hàng tích lũy theo tháng',
                                Mission::TYPE_PROFILE_BANK_SETUP => 'Thiết lập tài khoản ngân hàng',
                            ])
                            ->required(),

                        TextInput::make('target_count')
                            ->label('Mục tiêu số lượng')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),

                        MoneyInput::make('min_net_commission_vnd')
                            ->label('Hoa hồng ròng tối thiểu (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000)
                            ->default(0)
                            ->suffix('đ')
                            ->required(),

                        Select::make('period')
                            ->label('Chu kỳ nhận thưởng')
                            ->options([
                                Mission::PERIOD_ONCE => 'Một lần duy nhất',
                                Mission::PERIOD_MONTHLY => 'Hàng tháng',
                            ])
                            ->default(Mission::PERIOD_ONCE)
                            ->required(),

                        TextInput::make('sort_order')
                            ->label('Thứ tự hiển thị')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(65535)
                            ->default(0)
                            ->required(),

                        Toggle::make('is_active')
                            ->label('Đang kích hoạt')
                            ->default(true)
                            ->inline(false),
                    ]),

                Section::make('Phần thưởng nhiệm vụ')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Select::make('reward_type')
                            ->label('Loại phần thưởng')
                            ->options([
                                Mission::REWARD_WALLET_BONUS => 'Thưởng tiền vào ví (VNĐ)',
                                Mission::REWARD_BOOST_TICKET => 'Vé tăng hoàn tiền (%)',
                                Mission::REWARD_VIP_TRIAL_DAYS => 'Ngày trải nghiệm VIP miễn phí',
                            ])
                            ->default(Mission::REWARD_WALLET_BONUS)
                            ->live()
                            ->required(),

                        MoneyInput::make('reward_value')
                            ->label(fn (Get $get): string => match ($get('reward_type')) {
                                Mission::REWARD_BOOST_TICKET => 'Phần trăm tăng hoàn tiền (%)',
                                Mission::REWARD_VIP_TRIAL_DAYS => 'Số ngày VIP tặng',
                                default => 'Số tiền thưởng vào ví (VNĐ)',
                            })
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(fn (Get $get): int => match ($get('reward_type')) {
                                Mission::REWARD_BOOST_TICKET => 30,
                                Mission::REWARD_VIP_TRIAL_DAYS => 365,
                                default => 5_000_000,
                            })
                            ->live(onBlur: true)
                            ->suffix(fn (Get $get): string => match ($get('reward_type')) {
                                Mission::REWARD_BOOST_TICKET => '%',
                                Mission::REWARD_VIP_TRIAL_DAYS => 'ngày',
                                default => 'đ',
                            })
                            ->helperText(function (Get $get): HtmlString|string {
                                $rewardType = $get('reward_type') ?? Mission::REWARD_WALLET_BONUS;
                                if ($rewardType === Mission::REWARD_VIP_TRIAL_DAYS) {
                                    return 'Số ngày trải nghiệm VIP tặng miễn phí (tối đa 365 ngày).';
                                }

                                if ($rewardType === Mission::REWARD_BOOST_TICKET) {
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
                                            ."Cảnh báo: Mức +{$value}% vượt trần cộng thêm tối đa cho người mua ({$maxBoost}%). Hệ thống sẽ tự động cắt xuống tối đa +{$effectiveLimit}% khi áp dụng."
                                            .'</span>'
                                        );
                                    }

                                    return "Tối đa 30%. Trần cộng thêm hiện tại của hệ thống là +{$maxBoost}% (dư địa biên lợi nhuận: +{$remainingRoom}%).";
                                }

                                return 'Tối đa 5.000.000đ mỗi lượt nhận và chịu giới hạn bởi ngân sách nhiệm vụ & khuyến mãi ngày.';
                            })
                            ->required(),

                        TextInput::make('boost_ticket_ttl_hours')
                            ->label('Hạn dùng vé tăng hoàn (giờ)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(8760)
                            ->default(24)
                            ->suffix('giờ')
                            ->visible(fn (Get $get): bool => $get('reward_type') === Mission::REWARD_BOOST_TICKET)
                            ->required(fn (Get $get): bool => $get('reward_type') === Mission::REWARD_BOOST_TICKET),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }
}

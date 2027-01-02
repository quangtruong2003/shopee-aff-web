<?php

namespace App\Filament\Resources\Missions\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use App\Models\Mission;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class MissionForm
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
        $threeCols = Tracks::fixed(['md' => 2, 'xl' => 3]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Nhiệm vụ & phần thưởng',
                    description: null,
                    columns: $threeCols,
                    span: $full,
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tên nhiệm vụ',
                            make: static fn (string $label): TextInput => TextInput::make('title')
                                ->label($label)
                                ->placeholder('Đơn hoàn tiền đầu tiên')
                                ->required()
                                ->maxLength(140)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                    if ($operation === 'create' && blank($get('key')) && filled($state)) {
                                        $set('key', Str::limit(Str::slug($state), 48, ''));
                                    }
                                }),
                        ),
                        Node::field(
                            kind: 'select',
                            label: 'Loại nhiệm vụ',
                            make: static fn (string $label): Select => Select::make('mission_type')
                                ->label($label)
                                ->options([
                                    Mission::TYPE_LINK_TELEGRAM => 'Liên kết Telegram',
                                    Mission::TYPE_FIRST_UNLOCKED_ORDER => 'Đơn hoàn tiền đầu tiên',
                                    Mission::TYPE_FIRST_QUALIFIED_REFERRAL => 'Giới thiệu bạn bè đầu tiên',
                                    Mission::TYPE_MONTHLY_ORDERS => 'Đơn hàng tích lũy theo tháng',
                                    Mission::TYPE_PROFILE_BANK_SETUP => 'Thiết lập tài khoản ngân hàng',
                                ])
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Mục tiêu số lượng',
                            make: static fn (string $label): TextInput => TextInput::make('target_count')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->default(1)
                                ->required(),
                        ),
                        Node::field(
                            kind: 'select',
                            label: 'Loại phần thưởng',
                            make: static fn (string $label): Select => Select::make('reward_type')
                                ->label($label)
                                ->options([
                                    Mission::REWARD_WALLET_BONUS => 'Thưởng tiền vào ví (VNĐ)',
                                    Mission::REWARD_BOOST_TICKET => 'Vé tăng hoàn tiền (%)',
                                    Mission::REWARD_VIP_TRIAL_DAYS => 'Ngày trải nghiệm VIP miễn phí',
                                ])
                                ->default(Mission::REWARD_WALLET_BONUS)
                                ->live()
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Số tiền thưởng vào ví (VNĐ)',
                            helper: 'Tối đa 5.000.000đ mỗi lượt nhận và chịu giới hạn bởi ngân sách nhiệm vụ & khuyến mãi ngày.',
                            make: static fn (string $label, ?string $helper): TextInput => MoneyInput::make('reward_value')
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
                                ->helperText(function (Get $get) use ($helper): HtmlString|string {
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

                                    return (string) $helper;
                                })
                                ->required(),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextInput => TextInput::make('boost_ticket_ttl_hours')
                                ->label('Hạn dùng vé tăng hoàn (giờ)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(8760)
                                ->default(24)
                                ->suffix('giờ')
                                ->visible(fn (Get $get): bool => $get('reward_type') === Mission::REWARD_BOOST_TICKET)
                                ->required(fn (Get $get): bool => $get('reward_type') === Mission::REWARD_BOOST_TICKET),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Điều kiện & chu kỳ',
                    description: null,
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'select',
                            label: 'Chu kỳ nhận thưởng',
                            make: static fn (string $label): Select => Select::make('period')
                                ->label($label)
                                ->options([
                                    Mission::PERIOD_ONCE => 'Một lần duy nhất',
                                    Mission::PERIOD_MONTHLY => 'Hàng tháng',
                                ])
                                ->default(Mission::PERIOD_ONCE)
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Hoa hồng ròng tối thiểu (VNĐ)',
                            make: static fn (string $label): TextInput => MoneyInput::make('min_net_commission_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(1_000_000_000)
                                ->default(0)
                                ->suffix('đ')
                                ->required(),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Đang kích hoạt',
                            make: static fn (string $label): Toggle => Toggle::make('is_active')
                                ->label($label)
                                ->default(true)
                                ->inline(false),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Hiển thị nhiệm vụ',
                    description: null,
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Khóa định danh (key)',
                            helper: 'Tự tạo khi thêm mới. Dùng chữ thường không dấu, số, - hoặc _.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('key')
                                ->label($label)
                                ->placeholder('first-unlocked-order')
                                ->required()
                                ->maxLength(48)
                                ->regex('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D')
                                ->unique(ignoreRecord: true)
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Thứ tự hiển thị',
                            make: static fn (string $label): TextInput => TextInput::make('sort_order')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(65535)
                                ->default(0)
                                ->required(),
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Mô tả điều kiện & phần thưởng',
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

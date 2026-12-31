<?php

namespace App\Filament\Resources\FlashCampaigns\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class FlashCampaignForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Nội dung trên trang săn deal')
                    ->description('Tiêu đề, nhãn và liên kết thành viên nhìn thấy khi chiến dịch đang chạy.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label('Tiêu đề chiến dịch')
                            ->placeholder('Giờ vàng 12.12: hoàn thêm 8%')
                            ->required()
                            ->maxLength(140)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                    $set('slug', Str::limit(Str::slug($state), 64, ''));
                                }
                            }),

                        TextInput::make('slug')
                            ->label('Mã định danh (slug)')
                            ->placeholder('flash-12-12-gio-vang')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                            ->unique(ignoreRecord: true),

                        TextInput::make('subtitle')
                            ->label('Mô tả ngắn hiển thị dưới tiêu đề')
                            ->placeholder('Áp dụng cho đơn hàng đặt trong khung giờ vàng, tối đa 50.000đ/đơn')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('badge_text')
                            ->label('Nhãn nổi bật')
                            ->placeholder('GIỜ VÀNG')
                            ->maxLength(40),

                        TextInput::make('target_category')
                            ->label('Ngành hàng mục tiêu (tùy chọn)')
                            ->placeholder('Để trống để áp dụng toàn sàn')
                            ->maxLength(80),

                        TextInput::make('cta_url')
                            ->label('Đường dẫn nút hành động (CTA URL)')
                            ->placeholder('/san-deal')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                Section::make('Phần thưởng và ngân sách')
                    ->columns(2)
                    ->schema([
                        TextInput::make('boost_percent')
                            ->label('Tăng tỷ lệ hoàn tiền')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(30)
                            ->default(5)
                            ->live(onBlur: true)
                            ->suffix('%')
                            ->required()
                            ->helperText(function (Get $get): HtmlString|string {
                                $settings = AppSetting::current();
                                $maxBoost = $settings->effectiveMaxBuyerBoostPercent();
                                $baseRate = (int) $settings->default_cashback_rate;
                                $minMargin = $settings->effectiveMinPlatformMarginPercent();
                                $remainingRoom = max(0, 100 - $minMargin - $baseRate);
                                $effectiveLimit = min($maxBoost, $remainingRoom);
                                $value = is_numeric($get('boost_percent')) ? (int) $get('boost_percent') : 0;

                                if ($value > $maxBoost) {
                                    return new HtmlString(
                                        '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                        ."Cảnh báo: Mức +{$value}% vượt trần cộng thêm tối đa cho người mua ({$maxBoost}%). Hệ thống sẽ tự động cắt xuống tối đa +{$effectiveLimit}% để bảo vệ biên lợi nhuận."
                                        .'</span>'
                                    );
                                }

                                return "Nhập tối đa 30%. Trần hệ thống: +{$maxBoost}%. Sau hoàn gốc {$baseRate}% và biên tối thiểu {$minMargin}%, còn +{$remainingRoom}%.";
                            }),

                        MoneyInput::make('max_bonus_per_order_vnd')
                            ->label('Thưởng tối đa mỗi đơn')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->default(50000)
                            ->suffix('đ')
                            ->required(),

                        MoneyInput::make('min_order_amount_vnd')
                            ->label('Giá trị đơn tối thiểu')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000)
                            ->default(0)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('max_claims')
                            ->label('Giới hạn số suất áp dụng')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10_000_000)
                            ->helperText('Để trống nếu không giới hạn số suất.'),

                        MoneyInput::make('budget_cap_vnd')
                            ->label('Ngân sách tối đa chiến dịch')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(2_000_000_000)
                            ->suffix('đ')
                            ->helperText('Để trống để dùng ngân sách khuyến mãi chung.'),
                    ]),

                Section::make('Khung giờ áp dụng')
                    ->description('Chỉ cộng thưởng cho đơn đặt trong khung giờ này khi chiến dịch đang bật.')
                    ->columns(2)
                    ->schema([
                        DateTimePicker::make('starts_at')
                            ->label('Bắt đầu')
                            ->required(),

                        DateTimePicker::make('ends_at')
                            ->label('Kết thúc')
                            ->required()
                            ->after('starts_at'),

                        Toggle::make('is_active')
                            ->label('Đang kích hoạt')
                            ->default(true)
                            ->inline(false),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }
}

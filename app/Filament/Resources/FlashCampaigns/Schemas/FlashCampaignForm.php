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
                Section::make('Chiến dịch & phần thưởng')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'xl' => 3])
                    ->schema([
                        TextInput::make('title')
                            ->label('Tiêu đề chiến dịch')
                            ->placeholder('Giờ vàng 12.12')
                            ->required()
                            ->maxLength(140)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                    $set('slug', Str::limit(Str::slug($state), 64, ''));
                                }
                            }),

                        TextInput::make('boost_percent')
                            ->label('Mức cộng thêm yêu cầu')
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
                                $effectiveLimit = $settings->flashBoostCeilingFromDefaultCashbackPercent();
                                $value = is_numeric($get('boost_percent')) ? (int) $get('boost_percent') : 0;

                                if ($value > $effectiveLimit) {
                                    return new HtmlString(
                                        '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                        ."Cảnh báo: Mức yêu cầu +{$value}% vượt trần hiện tại +{$effectiveLimit}%. Trần này tính theo mức hoàn gốc và biên lợi nhuận tối thiểu; tiền hoàn thực tế có thể thấp hơn."
                                        .'</span>'
                                    );
                                }

                                return "Nhập mức yêu cầu tối đa 30%. Trần hiện tại +{$effectiveLimit}% (trần hệ thống +{$maxBoost}%; hoàn gốc {$baseRate}%, biên tối thiểu {$minMargin}%). Mức áp dụng theo từng đơn có thể thấp hơn.";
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
                    ->description('Chỉ cộng thưởng cho đơn đặt trong thời gian chiến dịch đang bật.')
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

                Section::make('Hiển thị trên trang săn deal')
                    ->description('Mã định danh và nội dung thành viên sẽ thấy.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('slug')
                            ->label('Mã định danh (slug)')
                            ->placeholder('flash-12-12-gio-vang')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                            ->unique(ignoreRecord: true)
                            ->helperText('Tự tạo từ tiêu đề khi thêm mới.'),

                        TextInput::make('subtitle')
                            ->label('Mô tả ngắn hiển thị dưới tiêu đề')
                            ->helperText('Ví dụ: Đơn trong khung giờ vàng, tối đa 50.000đ/đơn.')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('badge_text')
                            ->label('Nhãn nổi bật')
                            ->placeholder('GIỜ VÀNG')
                            ->maxLength(40),

                        TextInput::make('target_category')
                            ->label('Ngành hàng mục tiêu (tùy chọn)')
                            ->helperText('Để trống để áp dụng toàn sàn.')
                            ->maxLength(80),

                        TextInput::make('cta_url')
                            ->label('Đường dẫn nút hành động (CTA URL)')
                            ->placeholder('/san-deal')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }
}

<?php

namespace App\Filament\Resources\VipPlans\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class VipPlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin, thời hạn & giá')
                    ->description('Cấu hình tên gói, thời hạn và giá hiển thị trên trang nâng cấp VIP.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Tên gói VIP')
                            ->placeholder('Ví dụ: VIP Quý')
                            ->required()
                            ->maxLength(100)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                    $set('slug', Str::slug($state));
                                }
                            }),

                        TextInput::make('slug')
                            ->label('Mã định danh (slug)')
                            ->placeholder('vip-quy')
                            ->required()
                            ->maxLength(40)
                            ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                            ->unique(ignoreRecord: true)
                            ->helperText('Chỉ dùng chữ thường không dấu, số và dấu gạch ngang.'),

                        TextInput::make('duration_days')
                            ->label('Thời hạn gói')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->default(30)
                            ->suffix('ngày')
                            ->required(),

                        MoneyInput::make('price_vnd')
                            ->label('Giá bán (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100_000_000)
                            ->live(onBlur: true)
                            ->suffix('đ')
                            ->required(),

                        Toggle::make('is_active')
                            ->label('Đang mở bán')
                            ->default(true)
                            ->inline(false),

                        MoneyInput::make('original_price_vnd')
                            ->label('Giá gốc gạch ngang (tùy chọn)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100_000_000)
                            ->nullable()
                            ->rule(static function (Get $get): Closure {
                                return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $original = self::numericMoneyValue($value);
                                    $price = self::numericMoneyValue($get('price_vnd'));
                                    if ($original !== null && $price !== null && $original <= $price) {
                                        $fail('Giá gốc gạch ngang phải lớn hơn giá bán hiện tại.');
                                    }
                                };
                            })
                            ->suffix('đ')
                            ->helperText('Chỉ nhập khi có giá gốc cao hơn giá bán hiện tại; để trống nếu không hiển thị giá gạch ngang.'),
                    ]),

                Section::make('Quyền lợi hoàn tiền & Rút tiền')
                    ->description('Mức tăng thưởng hoàn tiền luôn bị giới hạn bởi trần thưởng cộng thêm tối đa cho người mua và biên lợi nhuận tối thiểu trong Cài đặt.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('cashback_boost_percent')
                            ->label('Tăng tỷ lệ hoàn tiền')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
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
                                $value = is_numeric($get('cashback_boost_percent')) ? (int) $get('cashback_boost_percent') : 0;

                                if ($value > $maxBoost) {
                                    return new HtmlString(
                                        '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                        ."Cảnh báo: Mức +{$value}% vượt trần cộng thêm tối đa cho người mua ({$maxBoost}%). Khi tính thưởng thực tế, hệ thống sẽ tự động giới hạn còn tối đa +{$effectiveLimit}%."
                                        .'</span>'
                                    );
                                }

                                return "Trần cộng thêm hiện tại là +{$maxBoost}% trên hoa hồng ròng (dư địa an toàn sau hoàn gốc {$baseRate}% và biên lợi nhuận tối thiểu {$minMargin}% là +{$remainingRoom}%).";
                            }),

                        MoneyInput::make('monthly_boost_cap_vnd')
                            ->label('Trần thưởng thêm / tháng')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->default(100000)
                            ->suffix('đ')
                            ->required(),

                        MoneyInput::make('first_withdrawal_min_vnd')
                            ->label('Hạn mức rút lần đầu riêng (tùy chọn)')
                            ->numeric()
                            ->integer()
                            ->minValue(1000)
                            ->maxValue(5_000_000)
                            ->suffix('đ')
                            ->helperText('Để trống để dùng mức mặc định hệ thống.'),

                        Toggle::make('priority_withdrawal')
                            ->label('Ưu tiên duyệt lệnh rút')
                            ->default(false)
                            ->inline(false)
                            ->helperText('Gắn nhãn "VIP ưu tiên" trên danh sách lệnh rút tiền của quản trị viên.'),

                        Toggle::make('zero_withdrawal_fee')
                            ->label('Miễn phí rút tiền (0đ)')
                            ->default(fn (): bool => (int) AppSetting::current()->withdrawal_fee_vnd > 0)
                            ->inline(false)
                            ->helperText(function (): HtmlString|string {
                                $fee = (int) AppSetting::current()->withdrawal_fee_vnd;
                                if ($fee === 0) {
                                    return new HtmlString(
                                        '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                        .'Cảnh báo: Phí rút tiền mặc định toàn hệ thống hiện đang là 0đ (đã miễn phí cho mọi thành viên). Không nên bật để bán quyền lợi "Miễn phí rút tiền 0đ".'
                                        .'</span>'
                                    );
                                }

                                return 'Phí rút tiền mặc định hiện tại là '.number_format($fee, 0, ',', '.').'đ/lệnh — bật tùy chọn này để miễn phí rút cho thành viên VIP.';
                            }),
                    ]),

                Section::make('Hiển thị & ghi chú bổ sung')
                    ->description('Thiết lập cách gói hiển thị trên trang VIP. Quyền lợi đã cấu hình sẽ hiển thị tự động; chỉ thêm ghi chú khác để tránh trùng lặp.')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'xl' => 4])
                    ->schema([
                        TextInput::make('tagline')
                            ->label('Mô tả ngắn (tagline)')
                            ->placeholder('Tối ưu chi phí & ưu tiên duyệt rút cho khách săn sale đều đặn')
                            ->maxLength(180)
                            ->columnSpan(['default' => 1, 'xl' => 2]),

                        TextInput::make('badge_text')
                            ->label('Nhãn nổi bật (badge)')
                            ->placeholder('Phổ biến nhất')
                            ->maxLength(40),

                        Toggle::make('is_popular')
                            ->label('Đánh dấu gói phổ biến')
                            ->default(false)
                            ->inline(false),

                        TextInput::make('sort_order')
                            ->label('Thứ tự hiển thị')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(65535)
                            ->default(0)
                            ->required(),

                        Repeater::make('perks_json')
                            ->label('Ghi chú bổ sung tùy chọn (không lặp lại thông số cấu hình phía trên)')
                            ->simple(
                                TextInput::make('perk')
                                    ->label('Nội dung ghi chú bổ sung')
                                    ->placeholder('Ví dụ: Hỗ trợ đối soát đơn hàng nhanh qua kênh CSKH riêng')
                                    ->required()
                                    ->maxLength(220),
                            )
                            ->addActionLabel('Thêm ghi chú bổ sung')
                            ->defaultItems(0)
                            ->reorderable()
                            ->columnSpan(['default' => 1, 'xl' => 3]),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }

    private static function numericMoneyValue(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $value);

        return $digits === '' ? null : (int) $digits;
    }
}

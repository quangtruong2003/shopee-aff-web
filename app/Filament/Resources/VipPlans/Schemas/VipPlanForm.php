<?php

namespace App\Filament\Resources\VipPlans\Schemas;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class VipPlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin gói VIP')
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

                        TextInput::make('tagline')
                            ->label('Mô tả ngắn (tagline)')
                            ->placeholder('Tối ưu chi phí & ưu tiên duyệt rút cho khách săn sale đều đặn')
                            ->maxLength(180)
                            ->columnSpanFull(),

                        TextInput::make('badge_text')
                            ->label('Nhãn nổi bật (badge)')
                            ->placeholder('Phổ biến nhất')
                            ->maxLength(40),

                        TextInput::make('duration_days')
                            ->label('Thời hạn gói')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->default(30)
                            ->suffix('ngày')
                            ->required(),

                        TextInput::make('price_vnd')
                            ->label('Giá bán (VNĐ)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('original_price_vnd')
                            ->label('Giá gốc gạch ngang (tùy chọn)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->suffix('đ')
                            ->helperText('Để trống nếu không hiển thị giá gạch ngang.'),
                    ]),

                Section::make('Quyền lợi hoàn tiền & Rút tiền')
                    ->description('Mức tăng thưởng hoàn tiền vẫn chịu ràng buộc bởi Guardrail biên lợi nhuận tối thiểu trong Cài đặt.')
                    ->columns(3)
                    ->schema([
                        TextInput::make('cashback_boost_percent')
                            ->label('Tăng tỷ lệ hoàn tiền')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(50)
                            ->default(5)
                            ->suffix('%')
                            ->required(),

                        TextInput::make('monthly_boost_cap_vnd')
                            ->label('Trần thưởng thêm / tháng')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(100000)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('first_withdrawal_min_vnd')
                            ->label('Hạn mức rút lần đầu riêng (tùy chọn)')
                            ->numeric()
                            ->integer()
                            ->minValue(1000)
                            ->suffix('đ')
                            ->helperText('Để trống để dùng mức mặc định hệ thống.'),

                        Toggle::make('zero_withdrawal_fee')
                            ->label('Miễn phí rút tiền (0đ)')
                            ->default(true)
                            ->inline(false),

                        Toggle::make('priority_withdrawal')
                            ->label('Ưu tiên duyệt lệnh rút')
                            ->default(false)
                            ->inline(false),

                        Toggle::make('is_popular')
                            ->label('Đánh dấu gói phổ biến')
                            ->default(false)
                            ->inline(false),

                        Toggle::make('is_active')
                            ->label('Đang mở bán')
                            ->default(true)
                            ->inline(false),

                        TextInput::make('sort_order')
                            ->label('Thứ tự hiển thị')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(65535)
                            ->default(0)
                            ->required(),
                    ]),

                Section::make('Danh sách quyền lợi hiển thị')
                    ->description('Hiển thị dạng gạch đầu dòng trên thẻ giá gói VIP cho thành viên.')
                    ->schema([
                        Repeater::make('perks_json')
                            ->label('Quyền lợi chi tiết')
                            ->simple(
                                TextInput::make('perk')
                                    ->label('Nội dung quyền lợi')
                                    ->placeholder('Ví dụ: Cộng thêm +8% tỷ lệ hoàn tiền trên mọi đơn hàng hợp lệ')
                                    ->required()
                                    ->maxLength(220),
                            )
                            ->addActionLabel('Thêm quyền lợi')
                            ->defaultItems(0)
                            ->reorderable()
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

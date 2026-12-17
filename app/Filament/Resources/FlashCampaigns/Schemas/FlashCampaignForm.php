<?php

namespace App\Filament\Resources\FlashCampaigns\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class FlashCampaignForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Nội dung chiến dịch Flash Boost')
                    ->description('Chiến dịch đang chạy sẽ hiển thị banner đếm ngược trên trang chủ & trang săn deal, tự động cộng thưởng hoàn tiền cho đơn hàng hợp lệ.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label('Tiêu đề chiến dịch')
                            ->placeholder('Ví dụ: Giờ Vàng Flash Sale 12.12 — Tăng +8% Hoàn Tiền')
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
                            ->placeholder('Để trống để áp dụng toàn sàn Shopee')
                            ->maxLength(80),

                        TextInput::make('cta_url')
                            ->label('Đường dẫn nút hành động (CTA URL)')
                            ->placeholder('/san-deal-shopee')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                Section::make('Mức thưởng, Giới hạn & Khung giờ')
                    ->columns(3)
                    ->schema([
                        TextInput::make('boost_percent')
                            ->label('Tăng tỷ lệ hoàn tiền')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(50)
                            ->default(5)
                            ->suffix('%')
                            ->required(),

                        TextInput::make('max_bonus_per_order_vnd')
                            ->label('Thưởng tối đa / đơn hàng')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(50000)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('min_order_amount_vnd')
                            ->label('Giá trị đơn tối thiểu')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->suffix('đ')
                            ->required(),

                        TextInput::make('max_claims')
                            ->label('Giới hạn số suất áp dụng')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->helperText('Để trống nếu không giới hạn số suất.'),

                        TextInput::make('budget_cap_vnd')
                            ->label('Ngân sách tối đa chiến dịch')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->suffix('đ')
                            ->helperText('Để trống nếu dùng ngân sách KM chung.'),

                        Toggle::make('is_active')
                            ->label('Đang kích hoạt')
                            ->default(true)
                            ->inline(false),

                        DateTimePicker::make('starts_at')
                            ->label('Bắt đầu')
                            ->required(),

                        DateTimePicker::make('ends_at')
                            ->label('Kết thúc')
                            ->required()
                            ->after('starts_at'),
                    ]),
            ]);
    }
}

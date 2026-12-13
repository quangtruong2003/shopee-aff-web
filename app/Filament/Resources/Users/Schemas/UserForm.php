<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Models\AppSetting;
use App\Support\VietnamBanks;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin tài khoản & Phân quyền')
                    ->description('Số dư ví không được chỉnh trực tiếp tại đây — hãy dùng nút "Điều chỉnh ví" để ghi nhận đầy đủ vào sổ cái bất biến.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Họ tên')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),

                        TextInput::make('telegram_id')
                            ->label('Telegram ID')
                            ->numeric()
                            ->integer()
                            ->unique(ignoreRecord: true),

                        TextInput::make('telegram_username')
                            ->label('Telegram Username')
                            ->prefix('@')
                            ->maxLength(100)
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? ltrim(trim($state), '@') : null),

                        TextInput::make('custom_cashback_rate')
                            ->label('Tỷ lệ hoàn tiền riêng VIP (%)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->helperText('Để trống để áp dụng tỷ lệ mặc định hệ thống.'),

                        Toggle::make('withdrawal_locked')
                            ->label('Khóa chức năng rút tiền')
                            ->helperText('Bật để chặn thành viên tạo lệnh rút mới khi cần kiểm tra gian lận / clawback.')
                            ->inline(false),

                        Toggle::make('is_admin')
                            ->label('Quản trị viên (Admin)')
                            ->helperText('Cho phép truy cập trang quản trị /admin và lệnh Admin trên Bot Telegram.')
                            ->inline(false),

                        AdminStepUp::passwordField()
                            ->visible(fn (): bool => AppSetting::current()->operationalReauthRequired())
                            ->required(fn (): bool => AppSetting::current()->operationalReauthRequired())
                            ->columnSpanFull(),
                    ]),

                Section::make('Thông tin ngân hàng thụ hưởng (VietQR)')
                    ->columns(2)
                    ->schema([
                        Select::make('bank_code')
                            ->label('Ngân hàng')
                            ->options(VietnamBanks::options())
                            ->disabled()
                            ->dehydrated(false)
                            ->searchable()
                            ->placeholder('Chưa thiết lập'),

                        TextInput::make('bank_account_number')
                            ->label('Số tài khoản')
                            ->disabled()
                            ->dehydrated(false)
                            ->maxLength(50)
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? VietnamBanks::normalizeAccountNumber($state) : null),

                        TextInput::make('bank_account_name')
                            ->label('Tên chủ tài khoản (IN HOA không dấu)')
                            ->disabled()
                            ->dehydrated(false)
                            ->maxLength(120)
                            ->columnSpanFull()
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? VietnamBanks::normalizeAccountName($state) : null),
                    ]),
            ]);
    }
}

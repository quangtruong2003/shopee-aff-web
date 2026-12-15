<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\VietnamBanks;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Số dư ví hiện tại')
                    ->description('Số dư ví chỉ đọc để bảo vệ tính bất biến của sổ cái. Dùng nút "Điều chỉnh ví" ở góc trên để cộng hoặc trừ tiền kèm lý do.')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('wallet_pending_summary')
                            ->label('Ví Chờ duyệt')
                            ->state(fn (?User $record): string => number_format((int) ($record?->pending_balance ?? 0), 0, ',', '.').'đ')
                            ->weight('bold'),

                        TextEntry::make('wallet_available_summary')
                            ->label('Ví Khả dụng')
                            ->state(fn (?User $record): string => number_format((int) ($record?->available_balance ?? 0), 0, ',', '.').'đ')
                            ->color(fn (?User $record): string => ((int) ($record?->available_balance ?? 0)) < 0 ? 'danger' : (((int) ($record?->available_balance ?? 0)) > 0 ? 'success' : 'gray'))
                            ->weight('bold'),
                    ]),

                Section::make('Thông tin tài khoản & Phân quyền')
                    ->description('Quản lý thông tin định danh, tỷ lệ hoàn VIP, trạng thái khóa rút và quyền quản trị của thành viên.')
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
                            ->helperText('Bật để chặn thành viên tạo lệnh rút mới khi cần kiểm tra gian lận hoặc truy thu.')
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
                    ->description('Tài khoản ngân hàng do thành viên tự thiết lập và xác minh bảo mật trong hồ sơ cá nhân. Quản trị viên chỉ xem để đối soát chuyển khoản.')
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

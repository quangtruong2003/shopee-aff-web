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
use Illuminate\Support\Facades\DB;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        $isMerged = static fn (?User $record): bool => $record?->merged_into_user_id !== null;

        return $schema
            ->components([
                Section::make('Cảnh báo tài khoản đã hợp nhất')
                    ->description('Tài khoản này đã hợp nhất sang tài khoản chính nên bị khóa chỉnh sửa để bảo toàn lịch sử đối soát và sổ cái.')
                    ->visible(fn (?User $record): bool => $isMerged($record))
                    ->schema([
                        TextEntry::make('merged_notice')
                            ->label('Tài khoản đích hiện tại')
                            ->state(fn (?User $record): string => $record?->merged_into_user_id ? "Đã hợp nhất vào u{$record->merged_into_user_id}" : '—')
                            ->badge()
                            ->color('warning'),
                    ]),

                Section::make('Số dư ví hiện tại & Định danh liên kết')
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

                        TextEntry::make('linked_providers_summary')
                            ->label('Kênh đăng nhập đã liên kết')
                            ->state(static function (?User $record): string {
                                if (! $record instanceof User) {
                                    return '—';
                                }
                                $providers = [];
                                if (filled($record->telegram_id)) {
                                    $providers[] = 'Telegram';
                                }
                                if (filled($record->google_id)) {
                                    $providers[] = 'Google';
                                }

                                return $providers !== [] ? implode(' + ', $providers) : 'Email / Mật khẩu';
                            })
                            ->badge()
                            ->color('info'),

                        TextEntry::make('email_verified_summary')
                            ->label('Trạng thái xác minh email')
                            ->state(fn (?User $record): string => $record?->email_verified_at !== null
                                ? 'Đã xác minh ('.$record->email_verified_at->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y').')'
                                : 'Chưa xác minh')
                            ->badge()
                            ->color(fn (?User $record): string => $record?->email_verified_at !== null ? 'success' : 'gray'),

                        TextEntry::make('attribution_aliases_summary')
                            ->label('Mã ghi nhận & Hợp nhất')
                            ->state(static function (?User $record): string {
                                if (! $record instanceof User) {
                                    return '—';
                                }
                                if ($record->merged_into_user_id !== null) {
                                    return "Đã hợp nhất vào u{$record->merged_into_user_id}";
                                }
                                $aliasCount = DB::table('attribution_aliases')
                                    ->where('canonical_user_id', $record->id)
                                    ->count();

                                return $aliasCount > 0
                                    ? "Đang giữ {$aliasCount} bí danh ghi nhận từ tài khoản cũ"
                                    : 'Tài khoản gốc (chưa có bí danh hợp nhất)';
                            })
                            ->columnSpanFull(),
                    ]),

                Section::make('Thông tin tài khoản & Phân quyền')
                    ->description('Quản lý thông tin định danh, tỷ lệ hoàn VIP, trạng thái khóa rút và quyền quản trị của thành viên. Thay đổi email sẽ đặt lại trạng thái xác minh email.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Họ tên')
                            ->required()
                            ->disabled($isMerged)
                            ->maxLength(255),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->unique(ignoreRecord: true)
                            ->disabled($isMerged)
                            ->helperText('Nếu thay đổi email, trạng thái xác minh email sẽ tự động đặt lại về chưa xác minh.')
                            ->maxLength(255),

                        TextInput::make('telegram_id')
                            ->label('Telegram ID')
                            ->numeric()
                            ->integer()
                            ->disabled($isMerged)
                            ->unique(ignoreRecord: true),

                        TextInput::make('telegram_username')
                            ->label('Telegram Username')
                            ->prefix('@')
                            ->disabled($isMerged)
                            ->maxLength(100)
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? ltrim(trim($state), '@') : null),

                        TextInput::make('custom_cashback_rate')
                            ->label('Tỷ lệ hoàn tiền riêng VIP (%)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->disabled($isMerged)
                            ->helperText('Để trống để áp dụng tỷ lệ mặc định hệ thống.'),

                        Toggle::make('withdrawal_locked')
                            ->label('Khóa chức năng rút tiền')
                            ->helperText('Bật để chặn thành viên tạo lệnh rút mới khi cần kiểm tra gian lận hoặc truy thu.')
                            ->disabled($isMerged)
                            ->inline(false),

                        Toggle::make('is_admin')
                            ->label('Quản trị viên (Admin)')
                            ->helperText('Cho phép truy cập trang quản trị /admin và lệnh Admin trên Bot Telegram.')
                            ->disabled($isMerged)
                            ->inline(false),

                        AdminStepUp::passwordField()
                            ->visible(fn (?User $record): bool => ! $isMerged($record) && AppSetting::current()->operationalReauthRequired())
                            ->required(fn (?User $record): bool => ! $isMerged($record) && AppSetting::current()->operationalReauthRequired())
                            ->columnSpanFull(),
                    ]),

                Section::make('Thông tin ngân hàng thụ hưởng (VietQR)')
                    ->description('Tài khoản ngân hàng do thành viên tự thiết lập và xác minh bảo mật trong hồ sơ cá nhân. Số tài khoản được che bớt trên trang này để hạn chế lộ dữ liệu nhạy cảm.')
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
                            ->label('Số tài khoản (đã che)')
                            ->disabled()
                            ->dehydrated(false)
                            ->maxLength(50)
                            ->placeholder('Chưa thiết lập'),

                        TextInput::make('bank_account_name')
                            ->label('Tên chủ tài khoản (IN HOA không dấu)')
                            ->disabled()
                            ->dehydrated(false)
                            ->maxLength(120)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

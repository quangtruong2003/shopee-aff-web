<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Users\UserResource;
use App\Models\AppSetting;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Support\VietnamBanks;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class UserForm
{
    public static function maxAllowedCustomCashbackRate(?AppSetting $settings = null): int
    {
        $minMargin = ($settings ?? AppSetting::current())->effectiveMinPlatformMarginPercent();

        return max(0, 100 - $minMargin);
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->extraAttributes(['class' => 'admin-member-context-grid'])
            ->components([
                Section::make('Số dư ví hiện tại')
                    ->description('Chỉ đọc để bảo vệ sổ cái. Điều chỉnh phải kèm lý do.')
                    ->extraAttributes(['class' => 'admin-member-wallet-summary'])
                    ->compact()
                    ->columns(['default' => 1, 'sm' => 2])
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
                    ])
                    ->footerActions([
                        UserResource::makeAdjustWalletAction()
                            // WebKit permits pointer activation without focusing the button.
                            // Let Filament restore this exact trigger when its dialog closes.
                            ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })']),
                    ]),

                Section::make('Thông tin ngân hàng thụ hưởng (VietQR)')
                    ->description('Thành viên tự thiết lập, xác minh bảo mật trong hồ sơ. Quản trị viên chỉ xem để đối soát chuyển khoản.')
                    ->extraAttributes(['class' => 'admin-member-bank-summary'])
                    ->compact()
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('bank_code')
                            ->label('Ngân hàng')
                            ->state(fn (?User $record): ?string => VietnamBanks::options()[$record?->bank_code] ?? $record?->bank_code)
                            ->placeholder('Chưa thiết lập'),

                        TextEntry::make('bank_account_number')
                            ->label('Số tài khoản')
                            ->state(fn (?User $record): ?string => $record?->bank_account_number)
                            ->placeholder('Chưa thiết lập')
                            ->wrap(),

                        TextEntry::make('bank_account_name')
                            ->label('Tên chủ tài khoản (IN HOA không dấu)')
                            ->state(fn (?User $record): ?string => $record?->bank_account_name)
                            ->placeholder('Chưa thiết lập')
                            ->columnSpanFull()
                            ->wrap(),
                    ]),

                Section::make('Thông tin tài khoản & Phân quyền')
                    ->description('Định danh, tỷ lệ hoàn VIP, khóa rút và quyền quản trị.')
                    ->extraAttributes(['class' => 'admin-member-identity'])
                    ->compact()
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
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
                            ->maxValue(fn (): int => self::maxAllowedCustomCashbackRate())
                            ->suffix('%')
                            ->helperText(function (): string {
                                $settings = AppSetting::current();
                                $minMargin = $settings->effectiveMinPlatformMarginPercent();
                                $maxRate = self::maxAllowedCustomCashbackRate($settings);

                                return "Để trống để áp dụng tỷ lệ mặc định hệ thống. Tối đa {$maxRate}% theo sàn biên lợi nhuận nền tảng tối thiểu ({$minMargin}%).";
                            }),

                        Toggle::make('withdrawal_locked')
                            ->label('Khóa chức năng rút tiền')
                            ->helperText('Bật để chặn thành viên tạo lệnh rút mới khi cần kiểm tra gian lận hoặc truy thu.')
                            ->inline(false),

                        Toggle::make('is_admin')
                            ->label('Quản trị viên (Admin)')
                            ->helperText('Cho phép truy cập trang quản trị /admin và lệnh Admin trên Bot Telegram.')
                            ->inline(false),

                        AdminStepUp::passwordField()
                            ->dehydrated(true)
                            ->visible(fn (): bool => AppSetting::current()->operationalReauthRequired())
                            ->required(fn (): bool => AppSetting::current()->operationalReauthRequired())
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 1]),
                    ]),

                Section::make('Chương trình giới thiệu & Gói VIP')
                    ->description('Cập nhật hạng cộng tác viên hoặc đóng băng chương trình giới thiệu. Mọi thay đổi đều được ghi nhận đầy đủ trong Nhật ký quản trị.')
                    ->compact()
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                    ->schema([
                        TextEntry::make('referral_code_summary')
                            ->label('Mã giới thiệu cá nhân')
                            ->state(fn (?User $record): string => (string) ($record?->referral_code ?? '—'))
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->badge()
                            ->color('gray'),

                        TextEntry::make('active_vip_summary')
                            ->label('Gói VIP hiện tại')
                            ->badge()
                            ->state(function (?User $record): string {
                                if ($record === null) {
                                    return 'Chưa kích hoạt VIP';
                                }

                                $record->loadMissing('activeVipSubscription.vipPlan');
                                $sub = $record->activeVipSubscription;
                                if ($sub === null || ! $sub->isCurrentlyActive()) {
                                    return 'Chưa kích hoạt VIP';
                                }

                                $planName = $sub->vipPlan?->name ?? 'VIP';
                                $boost = (int) $sub->cashback_boost_percent_snapshot;
                                $endsFmt = $sub->ends_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');

                                return $endsFmt !== null
                                    ? "{$planName} (+{$boost}%) · đến {$endsFmt}"
                                    : "{$planName} (+{$boost}%)";
                            })
                            ->color(function (?User $record): string {
                                if ($record === null) {
                                    return 'gray';
                                }

                                $record->loadMissing('activeVipSubscription.vipPlan');

                                return $record->hasActiveVip() ? 'success' : 'gray';
                            }),

                        Select::make('referral_tier')
                            ->label('Hạng cộng tác viên')
                            ->options([
                                ReferralCommission::TIER_BRONZE => 'Đồng (Bronze)',
                                ReferralCommission::TIER_SILVER => 'Bạc (Silver)',
                                ReferralCommission::TIER_GOLD => 'Vàng (Gold)',
                                ReferralCommission::TIER_DIAMOND => 'Kim Cương (Diamond)',
                            ])
                            ->default(ReferralCommission::TIER_BRONZE)
                            ->required()
                            ->helperText('Thay đổi hạng sẽ ghi đè trực tiếp và lưu nhật ký kiểm toán.'),

                        Toggle::make('referral_frozen')
                            ->label('Đóng băng hoa hồng giới thiệu')
                            ->helperText('Bật để tạm dừng nhận và mở khóa hoa hồng giới thiệu khi kiểm tra gian lận (không chặn rút tiền hoàn từ đơn Shopee hợp lệ của thành viên).')
                            ->inline(false),

                        TextEntry::make('referral_frozen_meta')
                            ->label('Thông tin đóng băng hiện tại')
                            ->visible(fn (?User $record): bool => (bool) ($record?->isReferralFrozen() ?? false))
                            ->state(function (?User $record): string {
                                if ($record === null || ! $record->isReferralFrozen()) {
                                    return '—';
                                }

                                $time = $record->referral_frozen_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—';
                                $reason = trim((string) ($record->referral_frozen_reason ?? ''));

                                return $reason !== '' ? "{$reason} (từ {$time})" : "Đang đóng băng từ {$time}";
                            })
                            ->color('danger')
                            ->columnSpanFull(),

                        Textarea::make('referral_moderation_reason')
                            ->label('Lý do thay đổi hạng / đóng băng (lưu nhật ký kiểm toán)')
                            ->placeholder('Ví dụ: Nâng hạng đối tác KOC chiến lược hoặc đóng băng để xác minh chống gian lận')
                            ->rows(2)
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

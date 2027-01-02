<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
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
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(string $purpose): AdminLoadingRegion
    {
        return self::layout()->loadingRegion($purpose);
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            editRootVariant: 'member-edit-root',
            children: [
                Node::section(
                    heading: 'Số dư ví hiện tại',
                    description: 'Chỉ đọc để bảo vệ sổ cái. Điều chỉnh phải kèm lý do.',
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2]),
                    readyVariant: 'member-wallet-section',
                    configureReady: static fn (Section $section): Section => $section->footerActions([
                        UserResource::makeAdjustWalletAction()
                            ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })']),
                    ]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Ví Chờ duyệt',
                            make: static fn (string $label): TextEntry => TextEntry::make('wallet_pending_summary')
                                ->label($label)
                                ->state(fn (?User $record): string => number_format((int) ($record?->pending_balance ?? 0), 0, ',', '.').'đ')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ví Khả dụng',
                            make: static fn (string $label): TextEntry => TextEntry::make('wallet_available_summary')
                                ->label($label)
                                ->state(fn (?User $record): string => number_format((int) ($record?->available_balance ?? 0), 0, ',', '.').'đ')
                                ->color(fn (?User $record): string => ((int) ($record?->available_balance ?? 0)) < 0 ? 'danger' : (((int) ($record?->available_balance ?? 0)) > 0 ? 'success' : 'gray'))
                                ->weight('bold'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Thông tin ngân hàng thụ hưởng (VietQR)',
                    description: 'Thành viên tự thiết lập, xác minh bảo mật trong hồ sơ. Quản trị viên chỉ xem để đối soát chuyển khoản.',
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2]),
                    readyVariant: 'member-bank-section',
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Ngân hàng',
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_code')
                                ->label($label)
                                ->state(fn (?User $record): ?string => VietnamBanks::options()[$record?->bank_code] ?? $record?->bank_code)
                                ->placeholder('Chưa thiết lập'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Số tài khoản',
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_account_number')
                                ->label($label)
                                ->state(fn (?User $record): ?string => $record?->bank_account_number)
                                ->placeholder('Chưa thiết lập')
                                ->wrap(),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tên chủ tài khoản (IN HOA không dấu)',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_account_name')
                                ->label($label)
                                ->state(fn (?User $record): ?string => $record?->bank_account_name)
                                ->placeholder('Chưa thiết lập')
                                ->columnSpanFull()
                                ->wrap(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Thông tin tài khoản & Phân quyền',
                    description: 'Định danh, tỷ lệ hoàn VIP, khóa rút và quyền quản trị.',
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 4]),
                    span: $full,
                    readyVariant: 'member-identity-section',
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Họ tên',
                            make: static fn (string $label): TextInput => TextInput::make('name')
                                ->label($label)
                                ->required()
                                ->maxLength(255),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Email',
                            make: static fn (string $label): TextInput => TextInput::make('email')
                                ->label($label)
                                ->email()
                                ->unique(ignoreRecord: true)
                                ->maxLength(255),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Telegram ID',
                            make: static fn (string $label): TextInput => TextInput::make('telegram_id')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->unique(ignoreRecord: true),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Telegram Username',
                            make: static fn (string $label): TextInput => TextInput::make('telegram_username')
                                ->label($label)
                                ->prefix('@')
                                ->maxLength(100)
                                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? ltrim(trim($state), '@') : null),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Tỷ lệ hoàn tiền riêng VIP (%)',
                            helper: 'Để trống để áp dụng tỷ lệ mặc định hệ thống. Tối đa theo sàn biên lợi nhuận nền tảng tối thiểu.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('custom_cashback_rate')
                                ->label($label)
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
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Khóa chức năng rút tiền',
                            helper: 'Bật để chặn thành viên tạo lệnh rút mới khi cần kiểm tra gian lận hoặc truy thu.',
                            make: static fn (string $label, ?string $helper): Toggle => Toggle::make('withdrawal_locked')
                                ->label($label)
                                ->helperText($helper)
                                ->inline(false),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Quản trị viên (Admin)',
                            helper: 'Cho phép truy cập trang quản trị /admin và lệnh Admin trên Bot Telegram.',
                            make: static fn (string $label, ?string $helper): Toggle => Toggle::make('is_admin')
                                ->label($label)
                                ->helperText($helper)
                                ->inline(false),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextInput => AdminStepUp::passwordField()
                                ->dehydrated(true)
                                ->visible(fn (): bool => AppSetting::current()->operationalReauthRequired())
                                ->required(fn (): bool => AppSetting::current()->operationalReauthRequired())
                                ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 1]),
                            span: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 1]),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Chương trình giới thiệu & Gói VIP',
                    description: 'Cập nhật hạng cộng tác viên hoặc đóng băng chương trình giới thiệu. Mọi thay đổi đều được ghi nhận đầy đủ trong Nhật ký quản trị.',
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 4]),
                    span: $full,
                    readyVariant: 'compact-section',
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Mã giới thiệu cá nhân',
                            make: static fn (string $label): TextEntry => TextEntry::make('referral_code_summary')
                                ->label($label)
                                ->state(fn (?User $record): string => (string) ($record?->referral_code ?? '—'))
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->badge()
                                ->color('gray'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Gói VIP hiện tại',
                            make: static fn (string $label): TextEntry => TextEntry::make('active_vip_summary')
                                ->label($label)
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
                        ),
                        Node::field(
                            kind: 'select',
                            label: 'Hạng cộng tác viên',
                            helper: 'Thay đổi hạng sẽ ghi đè trực tiếp và lưu nhật ký kiểm toán.',
                            make: static fn (string $label, ?string $helper): Select => Select::make('referral_tier')
                                ->label($label)
                                ->options([
                                    ReferralCommission::TIER_BRONZE => 'Đồng (Bronze)',
                                    ReferralCommission::TIER_SILVER => 'Bạc (Silver)',
                                    ReferralCommission::TIER_GOLD => 'Vàng (Gold)',
                                    ReferralCommission::TIER_DIAMOND => 'Kim Cương (Diamond)',
                                ])
                                ->default(ReferralCommission::TIER_BRONZE)
                                ->required()
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Đóng băng hoa hồng giới thiệu',
                            helper: 'Bật để tạm dừng nhận và mở khóa hoa hồng giới thiệu khi kiểm tra gian lận (không chặn rút tiền hoàn từ đơn Shopee hợp lệ của thành viên).',
                            make: static fn (string $label, ?string $helper): Toggle => Toggle::make('referral_frozen')
                                ->label($label)
                                ->helperText($helper)
                                ->inline(false),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('referral_frozen_meta')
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
                            span: $full,
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Lý do thay đổi hạng / đóng băng (lưu nhật ký kiểm toán)',
                            rows: 2,
                            span: $full,
                            make: static fn (string $label, ?string $helper, ?int $rows): Textarea => Textarea::make('referral_moderation_reason')
                                ->label($label)
                                ->placeholder('Ví dụ: Nâng hạng đối tác KOC chiến lược hoặc đóng băng để xác minh chống gian lận')
                                ->rows($rows)
                                ->maxLength(255)
                                ->columnSpanFull(),
                        ),
                    ],
                ),
            ],
        );
    }
}

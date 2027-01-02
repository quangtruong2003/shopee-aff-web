<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\ReferralCommission;
use App\Models\User;
use Closure;
use Filament\Actions\EditAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    private const LAYOUT_OWNER = 'users';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'name' => [
                'label' => 'Họ tên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('semibold')
                    ->searchable(),
            ],
            'id' => [
                'label' => 'Mã',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state): string => "u{$state}")
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $trimmed = trim($search);

                        if (preg_match('/^[uU]?(\d+)$/', $trimmed, $matches) === 1) {
                            return $query->where('id', (int) $matches[1]);
                        }

                        return $query->whereRaw('1 = 0');
                    })
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick(),
            ],
            'available_balance' => [
                'label' => 'Ví Khả dụng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'success' : 'gray'))
                    ->weight('bold'),
            ],
            'withdrawal_locked' => [
                'label' => 'Khóa rút',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(static fn (bool $state): string => $state ? 'Đang khóa rút tiền' : 'Không khóa rút tiền')
                    ->icon(static fn (bool $state): Heroicon => $state ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedLockOpen)
                    ->color(static fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->wrap(),
            ],
            'pending_balance' => [
                'label' => 'Ví Chờ duyệt',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'email' => [
                'label' => 'Email',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'referral_code' => [
                'label' => 'Mã GT',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable(),
            ],
            'referral_tier' => [
                'label' => 'Hạng CTV',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ReferralCommission::tierLabelFor((string) ($state ?: ReferralCommission::TIER_BRONZE)))
                    ->color(fn (?string $state): string => match ($state ?: ReferralCommission::TIER_BRONZE) {
                        ReferralCommission::TIER_DIAMOND => 'primary',
                        ReferralCommission::TIER_GOLD => 'warning',
                        ReferralCommission::TIER_SILVER => 'info',
                        default => 'gray',
                    }),
            ],
            'active_vip' => [
                'label' => 'Gói VIP',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->getStateUsing(function (User $record): string {
                        $sub = $record->activeVipSubscription;
                        if ($sub === null || ! $sub->isCurrentlyActive()) {
                            return '—';
                        }

                        $planName = $sub->vipPlan?->name ?? 'VIP';
                        $boost = (int) $sub->cashback_boost_percent_snapshot;

                        return $boost > 0 ? "{$planName} (+{$boost}%)" : $planName;
                    })
                    ->color(function (User $record): string {
                        $sub = $record->activeVipSubscription;

                        return $sub !== null && $sub->isCurrentlyActive() ? 'success' : 'gray';
                    })
                    ->tooltip(function (User $record): ?string {
                        $sub = $record->activeVipSubscription;
                        if ($sub === null || ! $sub->isCurrentlyActive()) {
                            return null;
                        }

                        return $sub->ends_at !== null
                            ? 'Hết hạn VIP: '.$sub->ends_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i')
                            : 'VIP đang hoạt động';
                    }),
            ],
            'referral_frozen' => [
                'label' => 'Đóng băng GT',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang đóng băng' : 'Bình thường')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->tooltip(fn (User $record): ?string => $record->isReferralFrozen() ? $record->referral_frozen_reason : null),
            ],
            'telegram_username' => [
                'label' => 'Telegram',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'lines',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.ltrim($state, '@') : null)
                    ->description(fn (User $record): ?string => $record->telegram_id ? "ID: {$record->telegram_id}" : null)
                    ->placeholder('—')
                    ->searchable(['telegram_username', 'telegram_id']),
            ],
            'custom_cashback_rate' => [
                'label' => '% VIP riêng',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?int $state): ?string => $state !== null ? "{$state}%" : null)
                    ->placeholder('Mặc định')
                    ->color('warning'),
            ],
            'is_admin' => [
                'label' => 'Quản trị',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'icon',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): IconColumn => IconColumn::make($name)
                    ->label($label)
                    ->boolean(),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['activeVipSubscription.vipPlan']))
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm kiếm')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('referral_tier')
                    ->label('Hạng CTV')
                    ->options([
                        ReferralCommission::TIER_BRONZE => 'Đồng',
                        ReferralCommission::TIER_SILVER => 'Bạc',
                        ReferralCommission::TIER_GOLD => 'Vàng',
                        ReferralCommission::TIER_DIAMOND => 'Kim Cương',
                    ]),
                TernaryFilter::make('active_vip')
                    ->label('Gói VIP đang hoạt động')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('activeVipSubscription'),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('activeVipSubscription'),
                    ),
                TernaryFilter::make('referral_frozen')
                    ->label('Đóng băng giới thiệu'),
                TernaryFilter::make('is_admin')
                    ->label('Quyền quản trị'),
                TernaryFilter::make('withdrawal_locked')
                    ->label('Khóa rút tiền'),
                TernaryFilter::make('vip_rate')
                    ->label('Tỷ lệ hoàn VIP riêng')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('custom_cashback_rate'),
                        false: fn (Builder $query): Builder => $query->whereNull('custom_cashback_rate'),
                    ),
            ])
            ->recordActions([
                EditAction::make()
                    ->extraAttributes(static fn (): array => UserForm::loadingRegion('edit')->navigationAttributes(), merge: true),
                UserResource::makeAdjustWalletAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có thành viên nào',
            description: 'Danh sách tài khoản thành viên và số dư ví sẽ hiển thị tại đây.',
            icon: Heroicon::OutlinedUsers,
        );
    }
}

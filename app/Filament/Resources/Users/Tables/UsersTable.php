<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\ReferralCommission;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['activeVipSubscription.vipPlan']))
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm kiếm')
            ->columns([
                TextColumn::make('name')
                    ->label('Họ tên')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('id')
                    ->label('Mã')
                    ->formatStateUsing(fn (int $state): string => "u{$state}")
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $trimmed = trim($search);

                        if (preg_match('/^[uU]?(\d+)$/', $trimmed, $matches) === 1) {
                            return $query->where('id', (int) $matches[1]);
                        }

                        return $query->whereRaw('1 = 0');
                    })
                    ->sortable()
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick(),

                AdminTable::vndColumn('available_balance', 'Ví Khả dụng')
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'success' : 'gray'))
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('withdrawal_locked')
                    ->label('Khóa rút')
                    ->formatStateUsing(static fn (bool $state): string => $state ? 'Đang khóa rút tiền' : 'Không khóa rút tiền')
                    ->icon(static fn (bool $state): Heroicon => $state ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedLockOpen)
                    ->color(static fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->wrap()
                    ->toggleable(),

                AdminTable::vndColumn('pending_balance', 'Ví Chờ duyệt')
                    ->sortable(),

                TextColumn::make('email')
                    ->label('Email')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('referral_code')
                    ->label('Mã GT')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('referral_tier')
                    ->label('Hạng CTV')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ReferralCommission::tierLabelFor((string) ($state ?: ReferralCommission::TIER_BRONZE)))
                    ->color(fn (?string $state): string => match ($state ?: ReferralCommission::TIER_BRONZE) {
                        ReferralCommission::TIER_DIAMOND => 'primary',
                        ReferralCommission::TIER_GOLD => 'warning',
                        ReferralCommission::TIER_SILVER => 'info',
                        default => 'gray',
                    })
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('active_vip')
                    ->label('Gói VIP')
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
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('referral_frozen')
                    ->label('Đóng băng GT')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang đóng băng' : 'Bình thường')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->tooltip(fn (User $record): ?string => $record->isReferralFrozen() ? $record->referral_frozen_reason : null)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('telegram_username')
                    ->label('Telegram')
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.ltrim($state, '@') : null)
                    ->description(fn (User $record): ?string => $record->telegram_id ? "ID: {$record->telegram_id}" : null)
                    ->placeholder('—')
                    ->searchable(['telegram_username', 'telegram_id'])
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('custom_cashback_rate')
                    ->label('% VIP riêng')
                    ->badge()
                    ->formatStateUsing(fn (?int $state): ?string => $state !== null ? "{$state}%" : null)
                    ->placeholder('Mặc định')
                    ->color('warning')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_admin')
                    ->label('Quản trị')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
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
                EditAction::make(),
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

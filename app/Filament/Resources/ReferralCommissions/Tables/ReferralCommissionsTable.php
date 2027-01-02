<?php

namespace App\Filament\Resources\ReferralCommissions\Tables;

use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use App\Filament\Resources\ReferralCommissions\Schemas\ReferralCommissionInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\ReferralCommission;
use Closure;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ReferralCommissionsTable
{
    private const LAYOUT_OWNER = 'referral-commissions';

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
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, minRem?: float|int, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'referrer.name' => [
                'label' => 'Người mời',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'minRem' => 9.5,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                    ->searchable(),
            ],
            'commission_vnd' => [
                'label' => 'Hoa hồng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->color(fn (ReferralCommission $record): string => $record->status === ReferralCommission::STATUS_REVERSED ? 'danger' : 'success')
                    ->weight('bold'),
            ],
            'status' => [
                'label' => 'Trạng thái',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::STATUS_PENDING => 'warning',
                        ReferralCommission::STATUS_HOLDING => 'info',
                        ReferralCommission::STATUS_AVAILABLE => 'success',
                        ReferralCommission::STATUS_REVERSED => 'danger',
                        default => 'gray',
                    }),
            ],
            'hold_until' => [
                'label' => 'Hết tạm giữ',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'referredUser.name' => [
                'label' => 'Người được mời',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'minRem' => 8.6,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                    ->searchable(),
            ],
            'source_type' => [
                'label' => 'Nguồn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->sourceTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::SOURCE_ORDER => 'primary',
                        ReferralCommission::SOURCE_ACTIVATION_BONUS => 'info',
                        ReferralCommission::SOURCE_VIP_CASH => 'warning',
                        default => 'gray',
                    }),
            ],
            'tier_key' => [
                'label' => 'Hạng',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->tierLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::TIER_DIAMOND => 'primary',
                        ReferralCommission::TIER_GOLD => 'warning',
                        ReferralCommission::TIER_SILVER => 'info',
                        default => 'gray',
                    }),
            ],
            'rate_percent' => [
                'label' => 'Tỷ lệ',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric()
                    ->formatStateUsing(fn (int $state): string => "{$state}%"),
            ],
            'base_amount_vnd' => [
                'label' => 'Giá trị gốc',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'margin_guardrail_applied' => [
                'label' => 'Guardrail',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Cắt biên LN' : 'Chuẩn')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'gray'),
            ],
            'reversal_reason' => [
                'label' => 'Lý do thu hồi',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(36)
                    ->tooltip(fn (ReferralCommission $record): ?string => $record->reversal_reason)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'created_at' => [
                'label' => 'Ngày tạo',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm người mời, người được mời, khóa đối soát, lý do thu hồi...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        ReferralCommission::STATUS_PENDING => 'Chờ duyệt',
                        ReferralCommission::STATUS_HOLDING => 'Đang tạm giữ',
                        ReferralCommission::STATUS_AVAILABLE => 'Đã cộng ví',
                        ReferralCommission::STATUS_REVERSED => 'Đã thu hồi',
                    ]),
                SelectFilter::make('source_type')
                    ->label('Nguồn hoa hồng')
                    ->options([
                        ReferralCommission::SOURCE_ORDER => 'Đơn hàng Shopee',
                        ReferralCommission::SOURCE_ACTIVATION_BONUS => 'Thưởng kích hoạt bạn mới',
                        ReferralCommission::SOURCE_VIP_CASH => 'Nâng cấp gói VIP',
                    ]),
                SelectFilter::make('tier_key')
                    ->label('Hạng CTV')
                    ->options([
                        ReferralCommission::TIER_BRONZE => 'Đồng',
                        ReferralCommission::TIER_SILVER => 'Bạc',
                        ReferralCommission::TIER_GOLD => 'Vàng',
                        ReferralCommission::TIER_DIAMOND => 'Kim Cương',
                    ]),
                TernaryFilter::make('margin_guardrail_applied')
                    ->label('Guardrail biên lợi nhuận')
                    ->trueLabel('Đã bị cắt giảm')
                    ->falseLabel('Không bị cắt giảm'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(static fn (): array => ReferralCommissionInfolist::loadingRegion()->navigationAttributes(), merge: true),
                ReferralCommissionResource::makeReverseCommissionAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có hoa hồng giới thiệu nào',
            description: 'Hoa hồng từ đơn hàng, thưởng kích hoạt bạn mới và gói VIP tiền mặt sẽ xuất hiện tại đây.',
            icon: Heroicon::OutlinedCurrencyDollar,
        );
    }
}

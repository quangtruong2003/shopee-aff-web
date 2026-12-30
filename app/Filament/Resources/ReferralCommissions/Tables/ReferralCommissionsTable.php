<?php

namespace App\Filament\Resources\ReferralCommissions\Tables;

use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use App\Filament\Support\AdminTable;
use App\Models\ReferralCommission;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ReferralCommissionsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm người mời, người được mời, khóa đối soát, lý do thu hồi...')
            ->columns([
                TextColumn::make('referrer.name')
                    ->label('Người mời')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                    ->searchable(),

                TextColumn::make('referredUser.name')
                    ->label('Người được mời')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                    ->searchable(),

                TextColumn::make('source_type')
                    ->label('Nguồn')
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->sourceTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::SOURCE_ORDER => 'primary',
                        ReferralCommission::SOURCE_ACTIVATION_BONUS => 'info',
                        ReferralCommission::SOURCE_VIP_CASH => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tier_key')
                    ->label('Hạng')
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->tierLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::TIER_DIAMOND => 'primary',
                        ReferralCommission::TIER_GOLD => 'warning',
                        ReferralCommission::TIER_SILVER => 'info',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('rate_percent')
                    ->label('Tỷ lệ')
                    ->numeric()
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state): string => "{$state}%")
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('base_amount_vnd', 'Giá trị gốc')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('commission_vnd', 'Hoa hồng')
                    ->color(fn (ReferralCommission $record): string => $record->status === ReferralCommission::STATUS_REVERSED ? 'danger' : 'success')
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('margin_guardrail_applied')
                    ->label('Guardrail')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Cắt biên LN' : 'Chuẩn')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        ReferralCommission::STATUS_PENDING => 'warning',
                        ReferralCommission::STATUS_HOLDING => 'info',
                        ReferralCommission::STATUS_AVAILABLE => 'success',
                        ReferralCommission::STATUS_REVERSED => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('hold_until')
                    ->label('Hết tạm giữ')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('reversal_reason')
                    ->label('Lý do thu hồi')
                    ->limit(36)
                    ->tooltip(fn (ReferralCommission $record): ?string => $record->reversal_reason)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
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
                ActionGroup::make([
                    ReferralCommissionResource::makeReverseCommissionAction(),
                    ViewAction::make()->label('Xem hồ sơ'),

                ])->label('Xử lý')->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có hoa hồng giới thiệu nào',
            description: 'Hoa hồng từ đơn hàng, thưởng kích hoạt bạn mới và gói VIP tiền mặt sẽ xuất hiện tại đây.',
            icon: Heroicon::OutlinedCurrencyDollar,
        );
    }
}

<?php

namespace App\Filament\Resources\PromoCodes\Tables;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Support\AdminTable;
use App\Models\PromoCode;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PromoCodesTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm mã KM')
            ->columns([
                TextColumn::make('code')
                    ->label('Mã KM')
                    ->weight('bold')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->description(fn (PromoCode $record, TextColumn $column): ?string => $column->getTable()->getColumn('name')?->isToggledHidden() ? $record->name : null)
                    ->searchable(['code', 'name'])
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Tên chương trình')
                    ->limit(36)
                    ->tooltip(fn (PromoCode $record): string => $record->name)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('is_active')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(function (bool $state, PromoCode $record): string {
                        if (! $state) {
                            return 'Tạm tắt';
                        }

                        return $record->isLiveNow() ? 'Đang chạy' : 'Ngoài khung giờ';
                    })
                    ->color(function (bool $state, PromoCode $record): string {
                        if (! $state) {
                            return 'gray';
                        }

                        return $record->isLiveNow() ? 'success' : 'warning';
                    })
                    ->sortable(),

                TextColumn::make('reward_value')
                    ->label('Ưu đãi')
                    ->weight('bold')
                    ->alignEnd()
                    ->description(fn (PromoCode $record, TextColumn $column): ?string => $column->getTable()->getColumn('reward_type')?->isToggledHidden() ? $record->rewardTypeLabel() : null)
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->reward_type === PromoCode::REWARD_FIXED_WALLET_BONUS
                        ? number_format($state, 0, ',', '.').'đ'
                        : ($record->reward_type === PromoCode::REWARD_CASHBACK_BOOST_TICKET ? "+{$state}%" : "-{$state}%")),

                TextColumn::make('reward_type')
                    ->label('Loại ưu đãi')
                    ->badge()
                    ->formatStateUsing(fn (string $state, PromoCode $record): string => $record->rewardTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        PromoCode::REWARD_CASHBACK_BOOST_TICKET => 'primary',
                        PromoCode::REWARD_FIXED_WALLET_BONUS => 'success',
                        PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('used_count')
                    ->label('Lượt dùng')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->max_total_uses !== null
                        ? number_format($state, 0, ',', '.').' / '.number_format((int) $record->max_total_uses, 0, ',', '.')
                        : number_format($state, 0, ',', '.').' / ∞')
                    ->description(function (PromoCode $record): ?string {
                        $remaining = $record->remainingUses();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').' lượt' : null;
                    })
                    ->sortable(),

                TextColumn::make('budget_spent_vnd')
                    ->label('Chi / ngân sách')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->budget_cap_vnd !== null
                        ? number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->budget_cap_vnd, 0, ',', '.').'đ'
                        : number_format($state, 0, ',', '.').'đ / ∞')
                    ->description(function (PromoCode $record): ?string {
                        $remaining = $record->remainingBudgetVnd();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').'đ' : null;
                    })
                    ->sortable(),

                TextColumn::make('starts_at')
                    ->label('Bắt đầu')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Ngay lập tức')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('ends_at')
                    ->label('Kết thúc')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Không giới hạn')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('reward_type')
                    ->label('Loại phần thưởng')
                    ->options([
                        PromoCode::REWARD_CASHBACK_BOOST_TICKET => 'Vé tăng hoàn tiền',
                        PromoCode::REWARD_FIXED_WALLET_BONUS => 'Thưởng tiền vào ví',
                        PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'Giảm giá gói VIP',
                    ]),
                TernaryFilter::make('is_active')
                    ->label('Đang kích hoạt'),
                TernaryFilter::make('vip_only')
                    ->label('Chỉ thành viên VIP'),
                TernaryFilter::make('first_order_only')
                    ->label('Chỉ đơn đầu tiên'),
            ])
            ->recordActions([
                EditAction::make(),
                PromoCodeResource::makeDeleteAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có mã khuyến mãi nào',
            description: 'Tạo mã khuyến mãi mới để tặng vé tăng hoàn tiền, thưởng ví hoặc giảm giá gói VIP.',
            icon: Heroicon::OutlinedTicket,
            primaryActions: [
                Action::make('createPromoCode')
                    ->label('Tạo mã khuyến mãi')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => PromoCodeResource::getUrl('create'))
                    ->visible(fn (): bool => PromoCodeResource::canCreate()),
            ],
        );
    }
}

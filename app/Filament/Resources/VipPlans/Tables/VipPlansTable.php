<?php

namespace App\Filament\Resources\VipPlans\Tables;

use App\Filament\Resources\VipPlans\VipPlanResource;
use App\Filament\Support\AdminTable;
use App\Models\VipPlan;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class VipPlansTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('sort_order', 'asc')
            ->searchPlaceholder('Tìm tên gói, mã hoặc nhãn')
            ->columns([
                TextColumn::make('name')
                    ->label('Tên gói')
                    ->weight('bold')
                    ->description(fn (VipPlan $record): ?string => $record->tagline)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('is_active')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang mở bán' : 'Ngừng mở bán')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->sortable(),

                AdminTable::vndColumn('price_vnd', 'Giá bán')
                    ->formatStateUsing(fn (int $state, VipPlan $record): string => number_format($state, 0, ',', '.')." đ / {$record->duration_days} ngày")
                    ->weight('bold')
                    ->description(fn (VipPlan $record): ?string => $record->original_price_vnd !== null && (int) $record->original_price_vnd > (int) $record->price_vnd
                        ? 'Giá gốc: '.number_format((int) $record->original_price_vnd, 0, ',', '.').' đ'
                        : null)
                    ->sortable(),

                TextColumn::make('duration_days')
                    ->label('Thời hạn')
                    ->formatStateUsing(fn (int $state): string => "{$state} ngày")
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cashback_boost_percent')
                    ->label('Tăng hoàn')
                    ->formatStateUsing(fn (int $state): string => "+{$state}%")
                    ->alignEnd()
                    ->sortable(),

                AdminTable::vndColumn('monthly_boost_cap_vnd', 'Trần mỗi tháng')
                    ->sortable(),

                TextColumn::make('subscriptions_count')
                    ->label('Lượt mua')
                    ->numeric()
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('zero_withdrawal_fee')
                    ->label('Miễn phí rút tiền')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Có' : 'Không')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('is_popular')
                    ->label('Gói phổ biến')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Có' : 'Không')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('badge_text')
                    ->label('Nhãn')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('slug')
                    ->label('Mã gói (slug)')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('sort_order')
                    ->label('Thứ tự hiển thị')
                    ->numeric()
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Trạng thái mở bán'),
                TernaryFilter::make('is_popular')
                    ->label('Gói phổ biến'),
            ])
            ->recordActions([
                EditAction::make(),
                VipPlanResource::makeDeleteAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có gói VIP nào',
            description: 'Tạo các gói VIP (tháng, quý, năm) để thành viên nâng cấp bằng số dư ví hoặc VietQR.',
            icon: Heroicon::OutlinedStar,
            primaryActions: [
                Action::make('createVipPlan')
                    ->label('Tạo gói VIP')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => VipPlanResource::getUrl('create'))
                    ->visible(fn (): bool => VipPlanResource::canCreate()),
            ],
        );
    }
}

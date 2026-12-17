<?php

namespace App\Filament\Resources\VipPlans\Tables;

use App\Filament\Resources\VipPlans\VipPlanResource;
use App\Filament\Support\AdminTable;
use App\Models\VipPlan;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class VipPlansTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('sort_order', 'asc')
            ->searchPlaceholder('Tìm tên gói VIP, slug hoặc nhãn...')
            ->columns([
                TextColumn::make('sort_order')
                    ->label('#')
                    ->numeric()
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Tên gói')
                    ->weight('bold')
                    ->description(fn (VipPlan $record): ?string => $record->tagline)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('slug')
                    ->label('Slug')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('badge_text')
                    ->label('Nhãn')
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('duration_days')
                    ->label('Thời hạn')
                    ->formatStateUsing(fn (int $state): string => "{$state} ngày")
                    ->alignEnd()
                    ->sortable(),

                AdminTable::vndColumn('price_vnd', 'Giá bán')
                    ->weight('bold')
                    ->color('success')
                    ->description(fn (VipPlan $record): ?string => $record->original_price_vnd !== null && (int) $record->original_price_vnd > (int) $record->price_vnd
                        ? 'Gốc: '.number_format((int) $record->original_price_vnd, 0, ',', '.').'đ'
                        : null)
                    ->sortable(),

                TextColumn::make('cashback_boost_percent')
                    ->label('Tăng hoàn')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (int $state): string => "+{$state}%")
                    ->sortable(),

                AdminTable::vndColumn('monthly_boost_cap_vnd', 'Trần/tháng')
                    ->sortable(),

                TextColumn::make('subscriptions_count')
                    ->label('Lượt mua')
                    ->numeric()
                    ->alignEnd()
                    ->sortable(),

                IconColumn::make('zero_withdrawal_fee')
                    ->label('Phí 0đ')
                    ->boolean()
                    ->toggleable(),

                IconColumn::make('is_popular')
                    ->label('Phổ biến')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')
                    ->label('Mở bán')
                    ->boolean()
                    ->sortable(),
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

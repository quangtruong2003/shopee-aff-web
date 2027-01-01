<?php

namespace App\Filament\Resources\FlashCampaigns\Tables;

use App\Filament\Resources\FlashCampaigns\FlashCampaignResource;
use App\Filament\Support\AdminTable;
use App\Models\AppSetting;
use App\Models\FlashCampaign;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class FlashCampaignsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('starts_at', 'desc')
            ->searchPlaceholder('Tìm kiếm')
            ->columns([
                TextColumn::make('title')
                    ->label('Chiến dịch')
                    ->weight('bold')
                    ->limit(40)
                    ->description(fn (FlashCampaign $record): ?string => $record->subtitle)
                    ->tooltip(fn (FlashCampaign $record): string => $record->title)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('slug')
                    ->label('Slug')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('is_active')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(function (bool $state, FlashCampaign $record): string {
                        if (! $state) {
                            return 'Tạm tắt';
                        }

                        if (! $record->isLiveNow()) {
                            return $record->starts_at !== null && $record->starts_at->isFuture()
                                ? 'Sắp diễn ra'
                                : 'Đã kết thúc';
                        }

                        return $record->hasCapacity() ? 'Đang chạy' : 'Hết suất / NS';
                    })
                    ->color(function (bool $state, FlashCampaign $record): string {
                        if (! $state) {
                            return 'gray';
                        }

                        if (! $record->isLiveNow()) {
                            return $record->starts_at !== null && $record->starts_at->isFuture() ? 'info' : 'gray';
                        }

                        return $record->hasCapacity() ? 'success' : 'warning';
                    })
                    ->sortable(),

                TextColumn::make('boost_percent')
                    ->label('Mức cộng yêu cầu')
                    ->formatStateUsing(fn (int $state): string => "+{$state}%")
                    ->color(fn (int $state): string => $state > AppSetting::current()->flashBoostCeilingFromDefaultCashbackPercent() ? 'warning' : 'gray')
                    ->description(static fn (): string => 'Trần theo hoàn gốc mặc định +'.AppSetting::current()->flashBoostCeilingFromDefaultCashbackPercent().'%; thực tế có thể thấp hơn.')
                    ->wrap()
                    ->sortable(),

                AdminTable::vndColumn('max_bonus_per_order_vnd', 'Trần/đơn')
                    ->sortable(),

                TextColumn::make('claimed_count')
                    ->label('Suất đã dùng')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state, FlashCampaign $record): string => $record->max_claims !== null
                        ? number_format($state, 0, ',', '.').' / '.number_format((int) $record->max_claims, 0, ',', '.')
                        : number_format($state, 0, ',', '.').' / ∞')
                    ->description(function (FlashCampaign $record): ?string {
                        $remaining = $record->remainingSlots();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').' suất' : null;
                    })
                    ->sortable(),

                TextColumn::make('budget_spent_vnd')
                    ->label('Chi / ngân sách')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state, FlashCampaign $record): string => $record->budget_cap_vnd !== null
                        ? number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->budget_cap_vnd, 0, ',', '.').'đ'
                        : number_format($state, 0, ',', '.').'đ / ∞')
                    ->description(function (FlashCampaign $record): ?string {
                        $remaining = $record->remainingBudgetVnd();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').'đ' : null;
                    })
                    ->sortable(),

                TextColumn::make('starts_at')
                    ->label('Bắt đầu')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('ends_at')
                    ->label('Kết thúc')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Đang kích hoạt'),
            ])
            ->recordActions([
                EditAction::make(),
                FlashCampaignResource::makeDeleteAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có chiến dịch Flash Boost nào',
            description: 'Tạo chiến dịch khung giờ vàng để kích thích chuyển đổi mua hàng trong các ngày sale lớn.',
            icon: Heroicon::OutlinedBolt,
            primaryActions: [
                Action::make('createFlashCampaign')
                    ->label('Tạo chiến dịch Flash')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => FlashCampaignResource::getUrl('create'))
                    ->visible(fn (): bool => FlashCampaignResource::canCreate()),
            ],
        );
    }
}

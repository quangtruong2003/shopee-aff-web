<?php

namespace App\Filament\Resources\Missions\Tables;

use App\Filament\Resources\Missions\MissionResource;
use App\Filament\Support\AdminTable;
use App\Models\Mission;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MissionsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('sort_order', 'asc')
            ->searchPlaceholder('Tìm tên nhiệm vụ, khóa định danh...')
            ->columns([
                TextColumn::make('title')
                    ->label('Nhiệm vụ')
                    ->weight('bold')
                    ->description(fn (Mission $record): string => $record->key)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('is_active')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang kích hoạt' : 'Tạm tắt')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->sortable(),

                TextColumn::make('mission_type')
                    ->label('Loại nhiệm vụ')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->missionTypeLabel()),

                TextColumn::make('target_count')
                    ->label('Mục tiêu')
                    ->numeric()
                    ->alignEnd()
                    ->description(fn (Mission $record): ?string => (int) $record->min_net_commission_vnd > 0
                        ? 'HH ròng ≥ '.number_format((int) $record->min_net_commission_vnd, 0, ',', '.').'đ'
                        : null),

                TextColumn::make('reward_type')
                    ->label('Loại thưởng')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->rewardTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        Mission::REWARD_WALLET_BONUS => 'success',
                        Mission::REWARD_BOOST_TICKET => 'primary',
                        Mission::REWARD_VIP_TRIAL_DAYS => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('reward_value')
                    ->label('Phần thưởng')
                    ->weight('bold')
                    ->alignEnd()
                    ->description(fn (Mission $record, TextColumn $column): ?string => $column->getTable()->getColumn('reward_type')?->isToggledHidden() ? $record->rewardTypeLabel() : null)
                    ->formatStateUsing(fn (int $state, Mission $record): string => match ($record->reward_type) {
                        Mission::REWARD_BOOST_TICKET => "+{$state}% ({$record->boost_ticket_ttl_hours}h)",
                        Mission::REWARD_VIP_TRIAL_DAYS => "{$state} ngày VIP",
                        default => number_format($state, 0, ',', '.').'đ',
                    }),

                TextColumn::make('period')
                    ->label('Chu kỳ')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->periodLabel()),

                TextColumn::make('claims_count')
                    ->label('Lượt nhận')
                    ->numeric()
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('sort_order')
                    ->label('Thứ tự hiển thị')
                    ->numeric()
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('mission_type')
                    ->label('Loại nhiệm vụ')
                    ->options([
                        Mission::TYPE_LINK_TELEGRAM => 'Liên kết Telegram',
                        Mission::TYPE_FIRST_UNLOCKED_ORDER => 'Đơn hoàn tiền đầu tiên',
                        Mission::TYPE_FIRST_QUALIFIED_REFERRAL => 'Giới thiệu bạn bè đầu tiên',
                        Mission::TYPE_MONTHLY_ORDERS => 'Đơn hàng tích lũy theo tháng',
                        Mission::TYPE_PROFILE_BANK_SETUP => 'Thiết lập tài khoản ngân hàng',
                    ]),

                SelectFilter::make('reward_type')
                    ->label('Loại thưởng')
                    ->options([
                        Mission::REWARD_WALLET_BONUS => 'Thưởng tiền vào ví',
                        Mission::REWARD_BOOST_TICKET => 'Vé tăng hoàn tiền',
                        Mission::REWARD_VIP_TRIAL_DAYS => 'Trải nghiệm VIP miễn phí',
                    ]),

                SelectFilter::make('period')
                    ->label('Chu kỳ')
                    ->options([
                        Mission::PERIOD_ONCE => 'Một lần duy nhất',
                        Mission::PERIOD_MONTHLY => 'Hàng tháng',
                    ]),

                TernaryFilter::make('is_active')
                    ->label('Đang kích hoạt'),
            ])
            ->recordActions([
                EditAction::make(),
                MissionResource::makeDeleteAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có nhiệm vụ nào',
            description: 'Tạo nhiệm vụ hoàn tiền và giới thiệu để tăng tỷ lệ gắn kết của thành viên.',
            icon: Heroicon::OutlinedTrophy,
            primaryActions: [
                Action::make('createMission')
                    ->label('Tạo nhiệm vụ')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => MissionResource::getUrl('create'))
                    ->visible(fn (): bool => MissionResource::canCreate()),
            ],
        );
    }
}

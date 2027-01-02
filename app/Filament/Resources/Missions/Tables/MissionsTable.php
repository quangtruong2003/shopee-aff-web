<?php

namespace App\Filament\Resources\Missions\Tables;

use App\Filament\Resources\Missions\MissionResource;
use App\Filament\Resources\Missions\Schemas\MissionForm;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\Mission;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MissionsTable
{
    private const LAYOUT_OWNER = 'missions';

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
            'title' => [
                'label' => 'Nhiệm vụ',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->description(fn (Mission $record): string => $record->key)
                    ->searchable(),
            ],
            'is_active' => [
                'label' => 'Trạng thái',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang kích hoạt' : 'Tạm tắt')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ],
            'reward_value' => [
                'label' => 'Phần thưởng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->description(fn (Mission $record, TextColumn $column): ?string => $column->getTable()->getColumn('reward_type')?->isToggledHidden() ? $record->rewardTypeLabel() : null)
                    ->formatStateUsing(fn (int $state, Mission $record): string => match ($record->reward_type) {
                        Mission::REWARD_BOOST_TICKET => "+{$state}% ({$record->boost_ticket_ttl_hours}h)",
                        Mission::REWARD_VIP_TRIAL_DAYS => "{$state} ngày VIP",
                        default => number_format($state, 0, ',', '.').'đ',
                    }),
            ],
            'reward_type' => [
                'label' => 'Loại thưởng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->rewardTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        Mission::REWARD_WALLET_BONUS => 'success',
                        Mission::REWARD_BOOST_TICKET => 'primary',
                        Mission::REWARD_VIP_TRIAL_DAYS => 'warning',
                        default => 'gray',
                    }),
            ],
            'target_count' => [
                'label' => 'Mục tiêu',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric()
                    ->description(fn (Mission $record): ?string => (int) $record->min_net_commission_vnd > 0
                        ? 'HH ròng ≥ '.number_format((int) $record->min_net_commission_vnd, 0, ',', '.').'đ'
                        : null),
            ],
            'mission_type' => [
                'label' => 'Loại nhiệm vụ',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->missionTypeLabel()),
            ],
            'period' => [
                'label' => 'Chu kỳ',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state, Mission $record): string => $record->periodLabel()),
            ],
            'claims_count' => [
                'label' => 'Lượt nhận',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric(),
            ],
            'sort_order' => [
                'label' => 'Thứ tự hiển thị',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric(),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('sort_order', 'asc')
            ->searchPlaceholder('Tìm kiếm')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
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
                EditAction::make()
                    ->extraAttributes(static fn (): array => MissionForm::loadingRegion('edit')->navigationAttributes(), merge: true),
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
                    ->extraAttributes(static fn (): array => MissionForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => MissionResource::canCreate()),
            ],
        );
    }
}

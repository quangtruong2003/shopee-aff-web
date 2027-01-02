<?php

namespace App\Filament\Resources\PromoCodes\Tables;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Resources\PromoCodes\Schemas\PromoCodeForm;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\PromoCode;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PromoCodesTable
{
    private const LAYOUT_OWNER = 'promo-codes';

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
            'code' => [
                'label' => 'Mã KM',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->description(fn (PromoCode $record, TextColumn $column): ?string => $column->getTable()->getColumn('name')?->isToggledHidden() ? $record->name : null)
                    ->searchable(['code', 'name']),
            ],
            'name' => [
                'label' => 'Tên chương trình',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(36)
                    ->tooltip(fn (PromoCode $record): string => $record->name),
            ],
            'is_active' => [
                'label' => 'Trạng thái',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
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
                    }),
            ],
            'reward_value' => [
                'label' => 'Ưu đãi',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->description(fn (PromoCode $record, TextColumn $column): ?string => $column->getTable()->getColumn('reward_type')?->isToggledHidden() ? $record->rewardTypeLabel() : null)
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->reward_type === PromoCode::REWARD_FIXED_WALLET_BONUS
                        ? number_format($state, 0, ',', '.').'đ'
                        : ($record->reward_type === PromoCode::REWARD_CASHBACK_BOOST_TICKET ? "+{$state}%" : "-{$state}%")),
            ],
            'reward_type' => [
                'label' => 'Loại ưu đãi',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, PromoCode $record): string => $record->rewardTypeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        PromoCode::REWARD_CASHBACK_BOOST_TICKET => 'primary',
                        PromoCode::REWARD_FIXED_WALLET_BONUS => 'success',
                        PromoCode::REWARD_VIP_DISCOUNT_PERCENT => 'warning',
                        default => 'gray',
                    }),
            ],
            'used_count' => [
                'label' => 'Lượt dùng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->max_total_uses !== null
                        ? number_format($state, 0, ',', '.').' / '.number_format((int) $record->max_total_uses, 0, ',', '.')
                        : number_format($state, 0, ',', '.').' / ∞')
                    ->description(function (PromoCode $record): ?string {
                        $remaining = $record->remainingUses();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').' lượt' : null;
                    }),
            ],
            'budget_spent_vnd' => [
                'label' => 'Chi / ngân sách',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state, PromoCode $record): string => $record->budget_cap_vnd !== null
                        ? number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->budget_cap_vnd, 0, ',', '.').'đ'
                        : number_format($state, 0, ',', '.').'đ / ∞')
                    ->description(function (PromoCode $record): ?string {
                        $remaining = $record->remainingBudgetVnd();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').'đ' : null;
                    }),
            ],
            'starts_at' => [
                'label' => 'Bắt đầu',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Ngay lập tức'),
            ],
            'ends_at' => [
                'label' => 'Kết thúc',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Không giới hạn'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm mã KM')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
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
                EditAction::make()
                    ->extraAttributes(static fn (): array => PromoCodeForm::loadingRegion('edit')->navigationAttributes(), merge: true),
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
                    ->extraAttributes(static fn (): array => PromoCodeForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => PromoCodeResource::canCreate()),
            ],
        );
    }
}

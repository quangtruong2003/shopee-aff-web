<?php

namespace App\Filament\Resources\VipPlans\Tables;

use App\Filament\Resources\VipPlans\Schemas\VipPlanForm;
use App\Filament\Resources\VipPlans\VipPlanResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\VipPlan;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class VipPlansTable
{
    private const LAYOUT_OWNER = 'vip-plans';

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
            'name' => [
                'label' => 'Tên gói',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->description(fn (VipPlan $record): ?string => $record->tagline)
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
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Đang mở bán' : 'Ngừng mở bán')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ],
            'price_vnd' => [
                'label' => 'Giá bán',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->formatStateUsing(fn (int $state, VipPlan $record): string => number_format($state, 0, ',', '.')." đ / {$record->duration_days} ngày")
                    ->weight('bold')
                    ->description(fn (VipPlan $record): ?string => $record->original_price_vnd !== null && (int) $record->original_price_vnd > (int) $record->price_vnd
                        ? 'Giá gốc: '.number_format((int) $record->original_price_vnd, 0, ',', '.').' đ'
                        : null),
            ],
            'duration_days' => [
                'label' => 'Thời hạn',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state): string => "{$state} ngày"),
            ],
            'cashback_boost_percent' => [
                'label' => 'Tăng hoàn',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state): string => "+{$state}%"),
            ],
            'monthly_boost_cap_vnd' => [
                'label' => 'Trần mỗi tháng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'subscriptions_count' => [
                'label' => 'Lượt mua',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric(),
            ],
            'zero_withdrawal_fee' => [
                'label' => 'Miễn phí rút tiền',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Có' : 'Không'),
            ],
            'is_popular' => [
                'label' => 'Gói phổ biến',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Có' : 'Không'),
            ],
            'badge_text' => [
                'label' => 'Nhãn',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—'),
            ],
            'slug' => [
                'label' => 'Mã gói (slug)',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable(),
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
            ->searchPlaceholder('Tìm tên gói, mã hoặc nhãn')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Trạng thái mở bán'),
                TernaryFilter::make('is_popular')
                    ->label('Gói phổ biến'),
            ])
            ->recordActions([
                EditAction::make()
                    ->extraAttributes(static fn (): array => VipPlanForm::loadingRegion('edit')->navigationAttributes(), merge: true),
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
                    ->extraAttributes(static fn (): array => VipPlanForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => VipPlanResource::canCreate()),
            ],
        );
    }
}

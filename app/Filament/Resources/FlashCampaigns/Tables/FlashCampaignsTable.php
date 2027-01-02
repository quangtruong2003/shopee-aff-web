<?php

namespace App\Filament\Resources\FlashCampaigns\Tables;

use App\Filament\Resources\FlashCampaigns\FlashCampaignResource;
use App\Filament\Resources\FlashCampaigns\Schemas\FlashCampaignForm;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\FlashCampaign;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class FlashCampaignsTable
{
    private const LAYOUT_OWNER = 'flash-campaigns';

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
                'label' => 'Chiến dịch',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('bold')
                    ->limit(40)
                    ->description(fn (FlashCampaign $record): ?string => $record->subtitle)
                    ->tooltip(fn (FlashCampaign $record): string => $record->title)
                    ->searchable(),
            ],
            'slug' => [
                'label' => 'Slug',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray')
                    ->searchable(),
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
                    }),
            ],
            'boost_percent' => [
                'label' => 'Mức cộng yêu cầu',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state): string => "+{$state}%")
                    ->color(fn (int $state): string => $state > AppSetting::current()->flashBoostCeilingFromDefaultCashbackPercent() ? 'warning' : 'gray')
                    ->description(static fn (): string => 'Trần theo hoàn gốc mặc định +'.AppSetting::current()->flashBoostCeilingFromDefaultCashbackPercent().'%; thực tế có thể thấp hơn.')
                    ->wrap(),
            ],
            'max_bonus_per_order_vnd' => [
                'label' => 'Trần/đơn',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'claimed_count' => [
                'label' => 'Suất đã dùng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state, FlashCampaign $record): string => $record->max_claims !== null
                        ? number_format($state, 0, ',', '.').' / '.number_format((int) $record->max_claims, 0, ',', '.')
                        : number_format($state, 0, ',', '.').' / ∞')
                    ->description(function (FlashCampaign $record): ?string {
                        $remaining = $record->remainingSlots();

                        return $remaining !== null ? 'Còn '.number_format($remaining, 0, ',', '.').' suất' : null;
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
                    ->formatStateUsing(fn (int $state, FlashCampaign $record): string => $record->budget_cap_vnd !== null
                        ? number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->budget_cap_vnd, 0, ',', '.').'đ'
                        : number_format($state, 0, ',', '.').'đ / ∞')
                    ->description(function (FlashCampaign $record): ?string {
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
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
            'ends_at' => [
                'label' => 'Kết thúc',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('starts_at', 'desc')
            ->searchPlaceholder('Tìm kiếm')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Đang kích hoạt'),
            ])
            ->recordActions([
                EditAction::make()
                    ->extraAttributes(static fn (): array => FlashCampaignForm::loadingRegion('edit')->navigationAttributes(), merge: true),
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
                    ->extraAttributes(static fn (): array => FlashCampaignForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => FlashCampaignResource::canCreate()),
            ],
        );
    }
}

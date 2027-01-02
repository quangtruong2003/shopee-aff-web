<?php

namespace App\Filament\Resources\ImportBatches\Tables;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\ImportBatches\Schemas\ImportBatchInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\ImportBatch;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ImportBatchesTable
{
    private const LAYOUT_OWNER = 'import-batches';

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
            'id' => [
                'label' => 'Mã đợt',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)->label($label),
            ],
            'created_at' => [
                'label' => 'Thời gian',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
            'filename' => [
                'label' => 'Tên tệp',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('semibold')
                    ->tooltip(fn (ImportBatch $record): string => $record->filename)
                    ->searchable(),
            ],
            'uploader.name' => [
                'label' => 'Người tải lên',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('Hệ thống')
                    ->searchable(),
            ],
            'total_rows' => [
                'label' => 'Tổng dòng',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)->label($label),
            ],
            'inserted_rows' => [
                'label' => 'Mới',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('success'),
            ],
            'updated_rows' => [
                'label' => 'Cập nhật',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('info'),
            ],
            'cancelled_rows' => [
                'label' => 'Hủy',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray'),
            ],
            'clawback_rows' => [
                'label' => 'Truy thu',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
            ],
            'skipped_rows' => [
                'label' => 'Bỏ qua',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)->label($label),
            ],
            'total_delta_vnd' => [
                'label' => 'Biến động hoàn',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->formatStateUsing(fn (int $state): string => ($state >= 0 ? '+' : '').number_format($state, 0, ',', '.').' đ')
                    ->color(fn (int $state): string => $state >= 0 ? 'success' : 'danger')
                    ->weight('bold'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm báo cáo')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(static fn (): array => self::viewLoadingAttributes(), merge: true),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có đợt import nào',
            description: 'Lịch sử đối soát sẽ được ghi lại mỗi khi bạn tải tệp báo cáo hoặc đồng bộ đơn hàng từ Shopee.',
            icon: Heroicon::OutlinedDocumentArrowUp,
            primaryActions: [
                Action::make('importNewEmpty')
                    ->label('Import báo cáo mới')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->color('primary')
                    ->url(ImportShopeeReport::getUrl())
                    ->extraAttributes(ImportShopeeReport::loadingRegion()->navigationAttributes(), merge: true),
            ],
        );
    }

    /** @return array<string, string> */
    private static function viewLoadingAttributes(): array
    {
        return ImportBatchInfolist::loadingRegion()->navigationAttributes();
    }
}

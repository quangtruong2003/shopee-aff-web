<?php

namespace App\Filament\Resources\ImportBatches\Tables;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Support\AdminTable;
use App\Models\ImportBatch;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ImportBatchesTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm tên tệp báo cáo, người tải lên...')
            ->columns([
                TextColumn::make('id')
                    ->label('Đợt · thời gian')
                    ->formatStateUsing(fn (int $state): string => "#{$state}")
                    ->description(fn (ImportBatch $record): string => $record->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—')
                    ->sortable(),

                TextColumn::make('filename')
                    ->label('Nguồn · tệp')
                    ->limit(28)
                    ->wrap()
                    ->tooltip(fn (ImportBatch $record): string => $record->filename)
                    ->description(fn (ImportBatch $record): string => $record->sourceLabel())
                    ->searchable(),

                TextColumn::make('uploader.name')
                    ->label('Người thực hiện')
                    ->placeholder('Hệ thống')
                    ->wrap()
                    ->searchable()
                    ->visibleFrom('lg'),

                TextColumn::make('total_rows')
                    ->label('Kết quả theo dòng')
                    ->wrap()
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' dòng')
                    ->description(function (ImportBatch $record): string {
                        $parts = [
                            'Mới '.number_format($record->inserted_rows, 0, ',', '.'),
                            'Cập nhật '.number_format($record->updated_rows, 0, ',', '.'),
                            'Hủy '.number_format($record->cancelled_rows, 0, ',', '.'),
                            'Truy thu '.number_format($record->clawback_rows, 0, ',', '.'),
                        ];
                        if ($record->skipped_rows > 0) {
                            $parts[] = 'Bỏ qua '.number_format($record->skipped_rows, 0, ',', '.');
                        }

                        return implode(' · ', $parts);
                    })
                    ->sortable(),

                TextColumn::make('error_rows')
                    ->label('Lỗi dòng')
                    ->badge()
                    ->getStateUsing(fn (ImportBatch $record): string => $record->errorRowCount() > 0
                        ? number_format($record->errorRowCount(), 0, ',', '.').' lỗi'
                        : 'Không lỗi')
                    ->color(fn (ImportBatch $record): string => $record->errorRowCount() > 0 ? 'danger' : 'success'),

                AdminTable::vndColumn('total_delta_vnd', 'Biến động hoàn')
                    ->wrap()
                    ->formatStateUsing(fn (int $state): string => AdminTable::money($state, signed: true))
                    ->color(fn (int $state): string => $state >= 0 ? 'success' : 'danger')
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('inserted_rows')
                    ->label('Mới')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_rows')
                    ->label('Cập nhật')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cancelled_rows')
                    ->label('Hủy')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('clawback_rows')
                    ->label('Truy thu')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('skipped_rows')
                    ->label('Bỏ qua')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ViewAction::make(),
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
                    ->url(ImportShopeeReport::getUrl()),
            ],
        );
    }
}

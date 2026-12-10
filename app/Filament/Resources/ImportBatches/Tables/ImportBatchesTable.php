<?php

namespace App\Filament\Resources\ImportBatches\Tables;

use App\Models\ImportBatch;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ImportBatchesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('#')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Thời gian')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('filename')
                    ->label('Tên tệp')
                    ->limit(38)
                    ->tooltip(fn (ImportBatch $record): string => $record->filename)
                    ->searchable(),

                TextColumn::make('uploader.name')
                    ->label('Người tải lên')
                    ->placeholder('Hệ thống')
                    ->searchable(),

                TextColumn::make('total_rows')
                    ->label('Tổng dòng')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('inserted_rows')
                    ->label('Mới')
                    ->badge()
                    ->color('success')
                    ->alignEnd(),

                TextColumn::make('updated_rows')
                    ->label('Cập nhật')
                    ->badge()
                    ->color('info')
                    ->alignEnd(),

                TextColumn::make('cancelled_rows')
                    ->label('Hủy')
                    ->badge()
                    ->color('gray')
                    ->alignEnd(),

                TextColumn::make('clawback_rows')
                    ->label('Clawback')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->alignEnd(),

                TextColumn::make('skipped_rows')
                    ->label('Bỏ qua')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('total_delta_vnd')
                    ->label('Biến động hoàn')
                    ->formatStateUsing(fn (int $state): string => ($state >= 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                    ->color(fn (int $state): string => $state >= 0 ? 'success' : 'danger')
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}

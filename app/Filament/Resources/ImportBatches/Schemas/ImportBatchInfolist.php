<?php

namespace App\Filament\Resources\ImportBatches\Schemas;

use App\Models\ImportBatch;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ImportBatchInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thống kê chi tiết theo dòng')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 3, 'lg' => 6])
                    ->schema([
                        TextEntry::make('total_rows')->label('Tổng dòng')->weight('bold'),
                        TextEntry::make('inserted_rows')->label('Đơn mới')->badge()->color('success'),
                        TextEntry::make('updated_rows')->label('Cập nhật')->badge()->color('info'),
                        TextEntry::make('cancelled_rows')->label('Đơn hủy')->badge()->color('gray'),
                        TextEntry::make('clawback_rows')
                            ->label('Truy thu')
                            ->badge()
                            ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
                        TextEntry::make('skipped_rows')->label('Bỏ qua')->badge()->color('warning'),

                        TextEntry::make('total_delta_vnd')
                            ->label('Tổng biến động tiền hoàn')
                            ->formatStateUsing(fn (int $state): string => ($state >= 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                            ->color(fn (int $state): string => $state >= 0 ? 'success' : 'danger')
                            ->weight('bold')
                            ->columnSpanFull(),
                    ]),

                Section::make('Tổng quan đợt Import')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('id')
                            ->label('Đợt #')
                            ->formatStateUsing(fn (int $state): string => "#{$state}")
                            ->weight('bold'),

                        TextEntry::make('filename')
                            ->label('Tên tệp')
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2]),

                        TextEntry::make('uploader.name')
                            ->label('Người thực hiện')
                            ->placeholder('Hệ thống'),

                        TextEntry::make('created_at')
                            ->label('Thời điểm import')
                            ->dateTime('d/m/Y H:i:s'),
                    ]),

                Section::make('Bản đồ cột & Nhật ký lỗi')
                    ->schema([
                        KeyValueEntry::make('summary_json.detected_columns')
                            ->label('Bản đồ cột tự động nhận diện')
                            ->keyLabel('Trường chuẩn')
                            ->valueLabel('Tên cột trong tệp'),

                        TextEntry::make('summary_errors')
                            ->label('Danh sách dòng lỗi')
                            ->state(function (ImportBatch $record): string {
                                $errors = $record->summary_json['errors'] ?? [];
                                if (empty($errors)) {
                                    return 'Không có lỗi dòng nào.';
                                }

                                return collect($errors)
                                    ->map(fn (array $e): string => 'Dòng '.($e['row'] ?? '?').': '.($e['reason'] ?? ''))
                                    ->implode("\n");
                            })
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

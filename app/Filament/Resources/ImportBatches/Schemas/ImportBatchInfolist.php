<?php

namespace App\Filament\Resources\ImportBatches\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\ImportBatch;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class ImportBatchInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return self::layout()->loadingRegion('detail');
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Thống kê chi tiết theo dòng',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 3, 'lg' => 6]),
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Tổng dòng',
                            make: static fn (string $label): TextEntry => TextEntry::make('total_rows')->label($label)->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Đơn mới',
                            make: static fn (string $label): TextEntry => TextEntry::make('inserted_rows')->label($label)->badge()->color('success'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Cập nhật',
                            make: static fn (string $label): TextEntry => TextEntry::make('updated_rows')->label($label)->badge()->color('info'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Đơn hủy',
                            make: static fn (string $label): TextEntry => TextEntry::make('cancelled_rows')->label($label)->badge()->color('gray'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Truy thu',
                            make: static fn (string $label): TextEntry => TextEntry::make('clawback_rows')
                                ->label($label)
                                ->badge()
                                ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Bỏ qua',
                            make: static fn (string $label): TextEntry => TextEntry::make('skipped_rows')->label($label)->badge()->color('warning'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tổng biến động tiền hoàn',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('total_delta_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => ($state >= 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                                ->color(fn (int $state): string => $state >= 0 ? 'success' : 'danger')
                                ->weight('bold')
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Tổng quan đợt Import',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Đợt #',
                            make: static fn (string $label): TextEntry => TextEntry::make('id')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => "#{$state}")
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tên tệp',
                            span: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 2]),
                            make: static fn (string $label): TextEntry => TextEntry::make('filename')
                                ->label($label)
                                ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2]),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người thực hiện',
                            make: static fn (string $label): TextEntry => TextEntry::make('uploader.name')
                                ->label($label)
                                ->placeholder('Hệ thống'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm import',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Bản đồ cột & Nhật ký lỗi',
                    description: null,
                    columns: Tracks::fixed(1),
                    children: [
                        Node::entry(
                            kind: 'panel',
                            label: 'Bản đồ cột tự động nhận diện',
                            make: static fn (?string $label): KeyValueEntry => KeyValueEntry::make('summary_json.detected_columns')
                                ->label($label)
                                ->keyLabel('Trường chuẩn')
                                ->valueLabel('Tên cột trong tệp'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Danh sách dòng lỗi',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('summary_errors')
                                ->label($label)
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
                        ),
                    ],
                ),
            ],
        );
    }
}

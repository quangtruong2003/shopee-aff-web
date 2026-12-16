<?php

namespace App\Filament\Resources\CashbackOrders\Schemas;

use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\CashbackOrder;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CashbackOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin đơn hàng Shopee')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('order_id')
                            ->label('Mã đơn hàng')
                            ->copyable()
                            ->weight('bold'),

                        TextEntry::make('item_id')
                            ->label('Mã sản phẩm (Item ID)')
                            ->placeholder('—'),

                        TextEntry::make('model_id')
                            ->label('Mã phân loại (Model ID)')
                            ->placeholder('—'),

                        TextEntry::make('item_name')
                            ->label('Tên sản phẩm')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('shopee_status')
                            ->label('Trạng thái Shopee')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                                'pending', 'processing', 'chờ xác nhận' => 'Chờ xác nhận',
                                'completed', 'hoàn thành', 'đã hoàn thành' => 'Hoàn thành',
                                'cancelled', 'canceled', 'invalid', 'đã hủy', 'không hợp lệ' => 'Đã hủy',
                                'unpaid', 'chưa thanh toán' => 'Chưa thanh toán',
                                default => filled($state) ? (string) $state : '—',
                            })
                            ->color(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                                'completed', 'hoàn thành', 'đã hoàn thành' => 'success',
                                'pending', 'processing', 'chờ xác nhận' => 'warning',
                                'cancelled', 'canceled', 'invalid', 'đã hủy', 'không hợp lệ' => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('payout_status')
                            ->label('Trạng thái hoàn tiền')
                            ->badge()
                            ->formatStateUsing(fn (string $state, CashbackOrder $record): string => $record->payoutStatusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                CashbackOrder::PAYOUT_PENDING => 'warning',
                                CashbackOrder::PAYOUT_READY => 'info',
                                CashbackOrder::PAYOUT_UNLOCKED => 'success',
                                CashbackOrder::PAYOUT_CLAWBACK => 'danger',
                                default => 'gray',
                            }),

                        IconEntry::make('has_clawback')
                            ->label('Cảnh báo truy thu')
                            ->boolean()
                            ->trueColor('danger')
                            ->falseColor('success'),
                    ]),

                Section::make('Kế toán hoàn tiền')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('order_amount_vnd')
                            ->label('Giá trị đơn hàng')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('net_commission_vnd')
                            ->label('Hoa hồng ròng Shopee')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->weight('bold'),

                        TextEntry::make('cashback_rate_percent')
                            ->label('Tỷ lệ hoàn đã khóa')
                            ->formatStateUsing(fn (int $state): string => "{$state}%")
                            ->badge()
                            ->color('primary'),

                        TextEntry::make('cashback_amount_vnd')
                            ->label('Tiền hoàn cho thành viên')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->color('success')
                            ->weight('bold'),

                        TextEntry::make('unlocked_amount_vnd')
                            ->label('Đã mở khóa sang ví Khả dụng')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('unlocked_at')
                            ->label('Thời điểm mở khóa')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chưa mở khóa'),
                    ]),

                Section::make('Gán thành viên & Tracking Sub ID')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('Khách vãng lai'),

                        TextEntry::make('converted_link_id')
                            ->label('Link chuyển đổi #')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "#{$state}" : '—')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveConvertedLinkUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('—'),

                        TextEntry::make('import_batch_id')
                            ->label('Đợt Import gần nhất')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "Đợt #{$state}" : '—')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveImportBatchUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('—'),

                        TextEntry::make('sub1')->label('sub1')->placeholder('—'),
                        TextEntry::make('sub2')->label('sub2')->placeholder('—'),
                        TextEntry::make('sub3')->label('sub3')->placeholder('—'),
                        TextEntry::make('sub4')->label('sub4')->placeholder('—'),
                        TextEntry::make('sub5')->label('sub5')->placeholder('—'),
                        TextEntry::make('ordered_at')->label('Ngày đặt hàng')->dateTime('d/m/Y H:i:s')->placeholder('—'),
                    ]),
            ]);
    }

    private static function resolveUserUrl(CashbackOrder $record): ?string
    {
        if ($record->user_id === null || $record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }

    private static function resolveConvertedLinkUrl(CashbackOrder $record): ?string
    {
        if ($record->converted_link_id === null || $record->convertedLink === null || ! ConvertedLinkResource::canView($record->convertedLink)) {
            return null;
        }

        return ConvertedLinkResource::getUrl('view', ['record' => $record->converted_link_id]);
    }

    private static function resolveImportBatchUrl(CashbackOrder $record): ?string
    {
        if ($record->import_batch_id === null || $record->importBatch === null || ! ImportBatchResource::canView($record->importBatch)) {
            return null;
        }

        return ImportBatchResource::getUrl('view', ['record' => $record->import_batch_id]);
    }
}

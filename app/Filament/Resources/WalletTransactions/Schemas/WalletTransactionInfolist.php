<?php

namespace App\Filament\Resources\WalletTransactions\Schemas;

use App\Models\WalletTransaction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class WalletTransactionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Bản ghi sổ cái bất biến')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('id')
                            ->label('Mã giao dịch')
                            ->formatStateUsing(fn (int $state): string => "#{$state}"),

                        TextEntry::make('created_at')
                            ->label('Thời gian ghi nhận')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}"),

                        TextEntry::make('type')
                            ->label('Loại nghiệp vụ')
                            ->badge()
                            ->formatStateUsing(fn (string $state, WalletTransaction $record): string => $record->typeLabel())
                            ->color(fn (string $state): string => match ($state) {
                                WalletTransaction::TYPE_PENDING_ADD,
                                WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
                                WalletTransaction::TYPE_WITHDRAWAL_REFUND => 'success',
                                WalletTransaction::TYPE_CLAWBACK_DEDUCT,
                                WalletTransaction::TYPE_WITHDRAWAL_HOLD => 'danger',
                                default => 'warning',
                            }),

                        TextEntry::make('balance_bucket')
                            ->label('Loại ví')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'Ví Chờ duyệt' : 'Ví Khả dụng')
                            ->color(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'warning' : 'info'),

                        TextEntry::make('creator.name')
                            ->label('Người thực hiện')
                            ->placeholder('Hệ thống'),

                        TextEntry::make('balance_before')
                            ->label('Số dư trước GD')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('amount_vnd')
                            ->label('Biến động')
                            ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                            ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                            ->weight('bold'),

                        TextEntry::make('balance_after')
                            ->label('Số dư sau GD')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->weight('bold'),

                        TextEntry::make('reference_type')
                            ->label('Đối tượng tham chiếu')
                            ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $state ? class_basename($state)." #{$record->reference_id}" : '—')
                            ->placeholder('—'),

                        TextEntry::make('note')
                            ->label('Ghi chú / Lý do')
                            ->placeholder('—')
                            ->columnSpan(2),
                    ]),
            ]);
    }
}

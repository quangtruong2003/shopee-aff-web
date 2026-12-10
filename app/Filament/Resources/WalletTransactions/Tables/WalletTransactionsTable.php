<?php

namespace App\Filament\Resources\WalletTransactions\Tables;

use App\Models\WalletTransaction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WalletTransactionsTable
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
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable(),

                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                    ->searchable(),

                TextColumn::make('type')
                    ->label('Nghiệp vụ')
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

                TextColumn::make('balance_bucket')
                    ->label('Loại ví')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'Chờ duyệt' : 'Khả dụng')
                    ->color(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'warning' : 'info'),

                TextColumn::make('amount_vnd')
                    ->label('Biến động')
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('balance_before')
                    ->label('Trước GD')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('balance_after')
                    ->label('Sau GD')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('note')
                    ->label('Ghi chú')
                    ->limit(45)
                    ->tooltip(fn (WalletTransaction $record): ?string => $record->note)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('creator.name')
                    ->label('Thực hiện bởi')
                    ->placeholder('Hệ thống')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Loại nghiệp vụ')
                    ->options([
                        WalletTransaction::TYPE_PENDING_ADD => 'Ghi nhận hoàn tiền',
                        WalletTransaction::TYPE_PENDING_ADJUST => 'Điều chỉnh chờ duyệt',
                        WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE => 'Mở khóa khả dụng',
                        WalletTransaction::TYPE_CLAWBACK_DEDUCT => 'Truy thu (Clawback)',
                        WalletTransaction::TYPE_WITHDRAWAL_HOLD => 'Tạm giữ rút tiền',
                        WalletTransaction::TYPE_WITHDRAWAL_REFUND => 'Hoàn tiền lệnh rút',
                        WalletTransaction::TYPE_ADMIN_ADJUST => 'Admin điều chỉnh',
                    ]),

                SelectFilter::make('balance_bucket')
                    ->label('Loại ví')
                    ->options([
                        WalletTransaction::BUCKET_PENDING => 'Ví Chờ duyệt (pending)',
                        WalletTransaction::BUCKET_AVAILABLE => 'Ví Khả dụng (available)',
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}

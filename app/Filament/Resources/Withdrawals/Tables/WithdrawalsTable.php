<?php

namespace App\Filament\Resources\Withdrawals\Tables;

use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WithdrawalsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('transfer_code')
                    ->label('Mã CK')
                    ->searchable()
                    ->copyable()
                    ->weight('bold'),

                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, Withdrawal $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                    ->searchable(),

                TextColumn::make('amount_vnd')
                    ->label('Số tiền rút')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('fee_vnd')
                    ->label('Phí')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('net_amount_vnd')
                    ->label('Thực chuyển')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->color('success')
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('bank_code')
                    ->label('Ngân hàng thụ hưởng')
                    ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->bankName())
                    ->description(fn (Withdrawal $record): string => "{$record->bank_account_number} · {$record->bank_account_name}")
                    ->searchable(['bank_code', 'bank_account_number', 'bank_account_name']),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        Withdrawal::STATUS_PENDING => 'warning',
                        Withdrawal::STATUS_PAID => 'success',
                        Withdrawal::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('processed_at')
                    ->label('Ngày xử lý')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        Withdrawal::STATUS_PENDING => 'Chờ duyệt',
                        Withdrawal::STATUS_PAID => 'Đã chuyển khoản',
                        Withdrawal::STATUS_REJECTED => 'Đã từ chối',
                    ]),
            ])
            ->recordActions([
                WithdrawalResource::makeVietQrApproveAction(),
                WithdrawalResource::makeRejectAction(),
                ViewAction::make(),
            ]);
    }
}

<?php

namespace App\Filament\Resources\WalletTransactions\Tables;

use App\Models\WalletTransaction;
use Carbon\Carbon;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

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
                        WalletTransaction::TYPE_PENDING_ADD => 'Ghi nhận tiền hoàn',
                        WalletTransaction::TYPE_PENDING_ADJUST => 'Điều chỉnh tiền chờ duyệt',
                        WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE => 'Cộng tiền hoàn khả dụng',
                        WalletTransaction::TYPE_CLAWBACK_DEDUCT => 'Thu hồi tiền hoàn',
                        WalletTransaction::TYPE_WITHDRAWAL_HOLD => 'Tạm giữ lệnh rút',
                        WalletTransaction::TYPE_WITHDRAWAL_REFUND => 'Hoàn lại tiền rút',
                        WalletTransaction::TYPE_ADMIN_ADJUST => 'Điều chỉnh số dư',
                    ]),

                SelectFilter::make('balance_bucket')
                    ->label('Loại ví')
                    ->options([
                        WalletTransaction::BUCKET_PENDING => 'Ví Chờ duyệt',
                        WalletTransaction::BUCKET_AVAILABLE => 'Ví Khả dụng',
                    ]),

                Filter::make('created_at')
                    ->label('Khoảng ngày ghi nhận')
                    ->schema([
                        DatePicker::make('from')->label('Từ ngày'),
                        DatePicker::make('until')->label('Đến ngày'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                fn (Builder $q): Builder => $q->whereDate('created_at', '>=', (string) $data['from']),
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                fn (Builder $q): Builder => $q->whereDate('created_at', '<=', (string) $data['until']),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('Từ '.Carbon::parse((string) $data['from'])->format('d/m/Y'))
                                ->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('Đến '.Carbon::parse((string) $data['until'])->format('d/m/Y'))
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->emptyStateHeading('Chưa có giao dịch sổ cái nào')
            ->emptyStateDescription('Mọi biến động tiền hoàn, mở khóa số dư, rút tiền và điều chỉnh ví đều được ghi bất biến tại đây.')
            ->emptyStateIcon(Heroicon::OutlinedBookOpen)
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}

<?php

namespace App\Filament\Resources\WalletTransactions\Tables;

use App\Filament\Resources\WalletTransactions\Schemas\WalletTransactionInfolist;
use App\Filament\Support\AdminTable;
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
        $table = $table
            ->defaultSort('id', 'desc')
            ->deferFilters(true)
            ->searchPlaceholder('Tìm thành viên, ghi chú giao dịch...')
            ->columns([
                TextColumn::make('type')
                    ->label('Nghiệp vụ')
                    ->wrap()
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
                    ->alignEnd()
                    ->weight('bold')
                    ->formatStateUsing(fn (int $state): string => AdminTable::money($state, signed: true))
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                    ->sortable(),

                TextColumn::make('balance_after')
                    ->label('Số dư sau GD')
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state): string => AdminTable::money($state))
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                    ->searchable(),

                TextColumn::make('reference_type')
                    ->label('Tham chiếu')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => WalletTransactionInfolist::formatReferenceLabel($state, $record->reference_id))
                    ->url(fn (WalletTransaction $record): ?string => WalletTransactionInfolist::resolveReferenceUrl($record))
                    ->color(fn (WalletTransaction $record): ?string => WalletTransactionInfolist::resolveReferenceUrl($record) !== null ? 'primary' : null)
                    ->placeholder('—'),

                TextColumn::make('created_at')
                    ->label('Thời gian')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('id')
                    ->label('#')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('balance_before', 'Trước GD')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('note')
                    ->label('Ghi chú')
                    ->limit(45)
                    ->tooltip(fn (WalletTransaction $record): ?string => $record->note)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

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
            ->recordActions([
                ViewAction::make(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có giao dịch sổ cái nào',
            description: 'Mọi biến động tiền hoàn, mở khóa số dư, rút tiền và điều chỉnh ví đều được ghi bất biến tại đây.',
            icon: Heroicon::OutlinedBookOpen,
        );
    }
}

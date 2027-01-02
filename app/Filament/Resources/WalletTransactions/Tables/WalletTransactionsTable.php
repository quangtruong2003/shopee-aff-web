<?php

namespace App\Filament\Resources\WalletTransactions\Tables;

use App\Filament\Resources\WalletTransactions\Schemas\WalletTransactionInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Closure;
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
    private const LAYOUT_OWNER = 'wallet-transactions';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            afterActions: self::recordActionFactories() !== [],
            densityFamily: 'finance',
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines', hiddenByDefault?: true, column: Closure(string, string): TextColumn}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'id' => [
                'label' => '#',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)->label($label),
            ],
            'created_at' => [
                'label' => 'Thời gian',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i:s'),
            ],
            'user.name' => [
                'label' => 'Thành viên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                    ->searchable(),
            ],
            'type' => [
                'label' => 'Nghiệp vụ',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state, WalletTransaction $record): string => $record->typeLabel())
                    ->color(fn (string $state): string => match ($state) {
                        WalletTransaction::TYPE_PENDING_ADD,
                        WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
                        WalletTransaction::TYPE_WITHDRAWAL_REFUND => 'success',
                        WalletTransaction::TYPE_CLAWBACK_DEDUCT,
                        WalletTransaction::TYPE_WITHDRAWAL_HOLD => 'danger',
                        default => 'warning',
                    }),
            ],
            'balance_bucket' => [
                'label' => 'Loại ví',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'Chờ duyệt' : 'Khả dụng')
                    ->color(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'warning' : 'info'),
            ],
            'amount_vnd' => [
                'label' => 'Biến động',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '').number_format($state, 0, ',', '.').' đ')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                    ->weight('bold'),
            ],
            'balance_before' => [
                'label' => 'Trước GD',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'balance_after' => [
                'label' => 'Sau GD',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label),
            ],
            'note' => [
                'label' => 'Ghi chú',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(45)
                    ->tooltip(fn (WalletTransaction $record): ?string => $record->note)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'creator.name' => [
                'label' => 'Thực hiện bởi',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('Hệ thống'),
            ],
        ];
    }

    /** @return list<Closure(): ViewAction> */
    private static function recordActionFactories(): array
    {
        return [static fn (): ViewAction => ViewAction::make()
            ->extraAttributes(static fn (): array => WalletTransactionInfolist::loadingRegion()->navigationAttributes(), merge: true)];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->deferFilters(true)
            ->searchPlaceholder('Tìm giao dịch')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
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
            ->recordActions(array_map(static fn (Closure $make): ViewAction => $make(), self::recordActionFactories()));

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có giao dịch sổ cái nào',
            description: 'Mọi biến động tiền hoàn, mở khóa số dư, rút tiền và điều chỉnh ví đều được ghi bất biến tại đây.',
            icon: Heroicon::OutlinedBookOpen,
        );
    }
}

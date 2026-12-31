<?php

namespace App\Filament\Resources\WalletTransactions\Schemas;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\CashbackOrder;
use App\Models\ImportBatch;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class WalletTransactionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Biến động số dư')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 3])
                    ->schema([
                        TextEntry::make('balance_before')
                            ->label('Số dư trước giao dịch')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('amount_vnd')
                            ->label('Biến động')
                            ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                            ->color(fn (int $state): ?string => match (true) {
                                $state > 0 => 'success',
                                $state < 0 => 'danger',
                                default => null,
                            })
                            ->weight('bold'),

                        TextEntry::make('balance_after')
                            ->label('Số dư sau giao dịch')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->weight('bold'),
                    ]),

                Section::make('Bản ghi sổ cái bất biến')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('id')
                            ->label('Mã giao dịch')
                            ->formatStateUsing(fn (int $state): string => "#{$state}"),

                        TextEntry::make('created_at')
                            ->label('Thời gian ghi nhận')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                            ->url(fn (WalletTransaction $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (WalletTransaction $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (WalletTransaction $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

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

                        TextEntry::make('reference_type')
                            ->label('Chứng từ tham chiếu')
                            ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => self::formatReferenceLabel($state, $record->reference_id))
                            ->url(fn (WalletTransaction $record): ?string => self::resolveReferenceUrl($record))
                            ->color(fn (WalletTransaction $record): ?string => self::resolveReferenceUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (WalletTransaction $record): ?Heroicon => self::resolveReferenceUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('—'),

                        TextEntry::make('note')
                            ->label('Ghi chú / Lý do')
                            ->placeholder('—')
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2]),
                    ]),
            ]);
    }

    private static function resolveUserUrl(WalletTransaction $record): ?string
    {
        if ($record->user_id === null || $record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }

    private static function formatReferenceLabel(?string $referenceType, mixed $referenceId): string
    {
        if (blank($referenceType) || blank($referenceId)) {
            return '—';
        }

        $label = match ($referenceType) {
            CashbackOrder::class, 'CashbackOrder' => 'Đơn hoàn tiền',
            Withdrawal::class, 'Withdrawal' => 'Lệnh rút tiền',
            ImportBatch::class, 'ImportBatch' => 'Đợt Import',
            default => class_basename($referenceType),
        };

        return "{$label} #{$referenceId}";
    }

    private static function resolveReferenceUrl(WalletTransaction $record): ?string
    {
        if (blank($record->reference_type) || blank($record->reference_id)) {
            return null;
        }

        return match ($record->reference_type) {
            CashbackOrder::class, 'CashbackOrder' => CashbackOrderResource::getUrl('view', ['record' => $record->reference_id]),
            Withdrawal::class, 'Withdrawal' => WithdrawalResource::getUrl('view', ['record' => $record->reference_id]),
            ImportBatch::class, 'ImportBatch' => ImportBatchResource::getUrl('view', ['record' => $record->reference_id]),
            default => null,
        };
    }
}

<?php

namespace App\Filament\Resources\WalletTransactions\Schemas;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\CashbackOrder;
use App\Models\ImportBatch;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class WalletTransactionInfolist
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
        $twoNoteSpan = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 2]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Biến động số dư',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 3]),
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Số dư trước giao dịch',
                            make: static fn (string $label): TextEntry => TextEntry::make('balance_before')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Biến động',
                            make: static fn (string $label): TextEntry => TextEntry::make('amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '').number_format($state, 0, ',', '.').'đ')
                                ->color(fn (int $state): ?string => match (true) {
                                    $state > 0 => 'success',
                                    $state < 0 => 'danger',
                                    default => null,
                                })
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Số dư sau giao dịch',
                            make: static fn (string $label): TextEntry => TextEntry::make('balance_after')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->weight('bold'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Bản ghi sổ cái bất biến',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]),
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Mã giao dịch',
                            make: static fn (string $label): TextEntry => TextEntry::make('id')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => "#{$state}"),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời gian ghi nhận',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('user.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                                ->url(fn (WalletTransaction $record): ?string => self::resolveUserUrl($record))
                                ->color(fn (WalletTransaction $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (WalletTransaction $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Loại nghiệp vụ',
                            make: static fn (string $label): TextEntry => TextEntry::make('type')
                                ->label($label)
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
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Loại ví',
                            make: static fn (string $label): TextEntry => TextEntry::make('balance_bucket')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'Ví Chờ duyệt' : 'Ví Khả dụng')
                                ->color(fn (string $state): string => $state === WalletTransaction::BUCKET_PENDING ? 'warning' : 'info'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người thực hiện',
                            make: static fn (string $label): TextEntry => TextEntry::make('creator.name')
                                ->label($label)
                                ->placeholder('Hệ thống'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Chứng từ tham chiếu',
                            make: static fn (string $label): TextEntry => TextEntry::make('reference_type')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, WalletTransaction $record): string => self::formatReferenceLabel($state, $record->reference_id))
                                ->url(fn (WalletTransaction $record): ?string => self::resolveReferenceUrl($record))
                                ->color(fn (WalletTransaction $record): ?string => self::resolveReferenceUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (WalletTransaction $record): ?Heroicon => self::resolveReferenceUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ghi chú / Lý do',
                            span: $twoNoteSpan,
                            make: static fn (string $label): TextEntry => TextEntry::make('note')
                                ->label($label)
                                ->placeholder('—')
                                ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2]),
                        ),
                    ],
                ),
            ],
        );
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

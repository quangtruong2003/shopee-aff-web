<?php

namespace App\Filament\Resources\Withdrawals\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Models\Withdrawal;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class WithdrawalInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Mã VietQR & Thông tin chuyển khoản')
                    ->description('Quét mã VietQR bằng ứng dụng ngân hàng — số tiền, số tài khoản, tên chủ tài khoản và nội dung CK đã được điền sẵn.')
                    ->schema([
                        ViewEntry::make('vietqr_preview')
                            ->hiddenLabel()
                            ->view('filament.partials.vietqr-preview')
                            ->columnSpanFull(),
                    ]),

                Section::make('Chi tiết lệnh rút tiền')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('transfer_code')
                            ->label('Mã chuyển khoản')
                            ->copyable()
                            ->weight('bold'),

                        TextEntry::make('status')
                            ->label('Trạng thái')
                            ->badge()
                            ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->statusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                Withdrawal::STATUS_PENDING => 'warning',
                                Withdrawal::STATUS_PAID => 'success',
                                Withdrawal::STATUS_REJECTED => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, Withdrawal $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                            ->url(fn (Withdrawal $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (Withdrawal $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (Withdrawal $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('amount_vnd')
                            ->label('Số tiền yêu cầu rút')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('fee_vnd')
                            ->label('Phí rút')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('net_amount_vnd')
                            ->label('Số tiền thực chuyển')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->color('success')
                            ->weight('bold'),

                        TextEntry::make('created_at')
                            ->label('Thời điểm tạo lệnh')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('processor.name')
                            ->label('Người xử lý')
                            ->placeholder('Chưa xử lý'),

                        TextEntry::make('processed_at')
                            ->label('Thời điểm xử lý')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chưa xử lý'),

                        TextEntry::make('admin_note')
                            ->label('Ghi chú Admin / Lý do từ chối')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function resolveUserUrl(Withdrawal $record): ?string
    {
        if ($record->user_id === null || $record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }
}

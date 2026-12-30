<?php

namespace App\Filament\Resources\Withdrawals\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\Withdrawal;
use App\Services\ReferralFraudService;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Throwable;

class WithdrawalInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Kiểm tra trước khi chuyển')
                    ->description('Đối chiếu người nhận, số thực chuyển và nội dung chuyển khoản trước khi xác nhận.')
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

                        TextEntry::make('risk')
                            ->label('Cảnh báo rủi ro')
                            ->badge()
                            ->state(fn (Withdrawal $record): string => self::riskLabel($record))
                            ->color(fn (Withdrawal $record): string => self::riskTone($record)),

                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, Withdrawal $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                            ->url(fn (Withdrawal $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (Withdrawal $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (Withdrawal $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('created_at')
                            ->label('Thời điểm tạo lệnh')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('amount_vnd')
                            ->label('Số tiền yêu cầu rút')
                            ->formatStateUsing(fn (int $state): string => AdminTable::money($state)),

                        TextEntry::make('fee_vnd')
                            ->label('Phí rút')
                            ->formatStateUsing(fn (int $state): string => AdminTable::money($state)),

                        TextEntry::make('net_amount_vnd')
                            ->label('Số tiền thực chuyển')
                            ->formatStateUsing(fn (int $state): string => AdminTable::money($state))
                            ->color('success')
                            ->weight('bold'),

                        TextEntry::make('bank_code')
                            ->label('Ngân hàng thụ hưởng')
                            ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->bankName()),
                    ]),

                Section::make('Người thụ hưởng & VietQR')
                    ->description('Quét mã hoặc chép từng trường; mọi giá trị bằng chữ vẫn đọc và chọn thủ công được.')
                    ->schema([
                        ViewEntry::make('vietqr_preview')
                            ->hiddenLabel()
                            ->view('filament.partials.vietqr-preview')
                            ->columnSpanFull(),
                    ]),

                Section::make('Xử lý & ghi chú')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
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

    /**
     * @return array{score: int, level: string, badges: array<int, string>}
     */
    private static function riskSummary(Withdrawal $record): array
    {
        $empty = ['score' => 0, 'level' => 'low', 'badges' => []];

        if ($record->user === null) {
            return $empty;
        }

        try {
            $summary = app(ReferralFraudService::class)->withdrawalRiskSummary($record->user);

            return [
                'score' => (int) ($summary['score'] ?? 0),
                'level' => (string) ($summary['level'] ?? 'low'),
                'badges' => array_values(array_map('strval', (array) ($summary['badges'] ?? []))),
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    private static function riskLabel(Withdrawal $record): string
    {
        $summary = self::riskSummary($record);
        if ($summary['level'] === 'high' || $summary['level'] === 'medium') {
            return ($summary['level'] === 'high' ? 'Rủi ro cao' : 'Rủi ro trung bình')." ({$summary['score']})";
        }

        return 'Không có cảnh báo';
    }

    private static function riskTone(Withdrawal $record): string
    {
        return match (self::riskSummary($record)['level']) {
            'high' => 'danger',
            'medium' => 'warning',
            default => 'gray',
        };
    }
}

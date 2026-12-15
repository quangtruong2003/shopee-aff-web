<?php

namespace App\Filament\Resources\Withdrawals\Tables;

use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use App\Support\VietnamBanks;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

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
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return self::applyBankSearch($query, $search);
                    }),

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
            ->emptyStateHeading('Chưa có lệnh rút tiền nào')
            ->emptyStateDescription('Các yêu cầu rút tiền từ thành viên sẽ hiển thị tại đây để đối soát và chuyển khoản VietQR.')
            ->emptyStateIcon(Heroicon::OutlinedBanknotes)
            ->recordActions([
                WithdrawalResource::makeVietQrApproveAction(),
                WithdrawalResource::makeRejectAction(),
                ViewAction::make(),
            ]);
    }

    /**
     * Searches bank code, bank label, and encrypted beneficiary details (account number & holder name)
     * across the most recent 2,000 withdrawal records.
     */
    private static function applyBankSearch(Builder $query, string $search): Builder
    {
        $needle = trim($search);
        if ($needle === '') {
            return $query;
        }

        $normalizedNeedle = strtolower(VietnamBanks::stripVietnameseDiacritics($needle));
        $digitsNeedle = VietnamBanks::normalizeAccountNumber($needle);
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle);

        $matchedBankCodes = [];
        foreach (VietnamBanks::all() as $code => $bank) {
            $haystack = strtolower(VietnamBanks::stripVietnameseDiacritics("{$code} {$bank['short_name']} {$bank['name']}"));
            if (str_contains($haystack, $normalizedNeedle)) {
                $matchedBankCodes[] = $code;
            }
        }

        $matchedEncryptedIds = [];
        $candidates = Withdrawal::query()
            ->latest('id')
            ->limit(2000)
            ->get(['id', 'bank_account_number', 'bank_account_name']);

        foreach ($candidates as $candidate) {
            try {
                $accountNumber = VietnamBanks::normalizeAccountNumber((string) $candidate->bank_account_number);
                $accountName = strtolower(VietnamBanks::stripVietnameseDiacritics((string) $candidate->bank_account_name));

                $matchesAccount = $digitsNeedle !== '' && str_contains($accountNumber, $digitsNeedle);
                $matchesName = $normalizedNeedle !== '' && str_contains($accountName, $normalizedNeedle);

                if ($matchesAccount || $matchesName) {
                    $matchedEncryptedIds[] = $candidate->id;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $query->where(function (Builder $subQuery) use ($escaped, $matchedBankCodes, $matchedEncryptedIds): void {
            $subQuery->whereRaw("bank_code LIKE ? ESCAPE '!'", ["%{$escaped}%"]);

            if ($matchedBankCodes !== []) {
                $subQuery->orWhereIn('bank_code', $matchedBankCodes);
            }

            if ($matchedEncryptedIds !== []) {
                $subQuery->orWhereIn('id', $matchedEncryptedIds);
            }
        });
    }
}

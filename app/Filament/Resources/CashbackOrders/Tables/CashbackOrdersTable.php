<?php

namespace App\Filament\Resources\CashbackOrders\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Services\WalletService;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class CashbackOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order_id')
                    ->label('Mã đơn')
                    ->searchable()
                    ->copyable()
                    ->weight('medium'),

                TextColumn::make('item_id')
                    ->label('Mã SP')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('item_name')
                    ->label('Sản phẩm')
                    ->limit(36)
                    ->tooltip(fn (CashbackOrder $record): ?string => $record->item_name)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : ($record->sub1 ?: 'Khách vãng lai'))
                    ->placeholder('Khách vãng lai')
                    ->searchable(),

                TextColumn::make('shopee_status')
                    ->label('TT Shopee')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('payout_status')
                    ->label('Trạng thái hoàn')
                    ->badge()
                    ->formatStateUsing(fn (string $state, CashbackOrder $record): string => $record->payoutStatusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        CashbackOrder::PAYOUT_PENDING => 'warning',
                        CashbackOrder::PAYOUT_READY => 'info',
                        CashbackOrder::PAYOUT_UNLOCKED => 'success',
                        CashbackOrder::PAYOUT_CLAWBACK => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('attribution_review')
                    ->label('Đối soát')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Cần xác minh' : '—')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'gray'),

                TextColumn::make('has_clawback')
                    ->label('Clawback')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'CLAWBACK' : '—')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray'),

                TextColumn::make('net_commission_vnd')
                    ->label('HH ròng')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('cashback_rate_percent')
                    ->label('Tỷ lệ')
                    ->formatStateUsing(fn (int $state): string => "{$state}%")
                    ->alignEnd(),

                TextColumn::make('cashback_amount_vnd')
                    ->label('Tiền hoàn')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('ordered_at')
                    ->label('Ngày đặt')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('payout_status')
                    ->label('Trạng thái hoàn')
                    ->options([
                        CashbackOrder::PAYOUT_PENDING => 'Chờ duyệt (pending)',
                        CashbackOrder::PAYOUT_READY => 'Chờ chốt kỳ (ready)',
                        CashbackOrder::PAYOUT_UNLOCKED => 'Đã cộng ví (unlocked)',
                        CashbackOrder::PAYOUT_CANCELLED => 'Đã hủy (cancelled)',
                        CashbackOrder::PAYOUT_CLAWBACK => 'Truy thu (clawback)',
                    ]),

                TernaryFilter::make('attribution_review')->label('Cần đối soát người nhận'),

                TernaryFilter::make('has_clawback')
                    ->label('Cảnh báo Clawback')
                    ->trueLabel('Chỉ đơn có Clawback')
                    ->falseLabel('Không có Clawback'),
            ])
            ->recordActions([
                CashbackOrderResource::makeReviewAttributionAction(),
                CashbackOrderResource::makeUnlockOrderAction(),
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('unlockOrders')
                    ->label('Chốt kỳ & Mở khóa tiền')
                    ->icon(Heroicon::OutlinedLockOpen)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Chốt kỳ & Mở khóa tiền hàng loạt')
                    ->modalDescription(fn (): string => 'Mở khóa tất cả các đơn đang ở trạng thái "Chờ chốt kỳ" (ready) trong danh sách đã chọn sang ví Khả dụng của thành viên. Các đơn khác sẽ tự động bỏ qua.'.(AdminStepUp::graceNotice() ? ' '.AdminStepUp::graceNotice() : ''))
                    ->modalSubmitActionLabel('Xác nhận chốt kỳ')
                    ->schema([AdminStepUp::passwordField(graceEligible: true)])
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data): void {
                        /** @var User $admin */
                        $admin = auth()->user();

                        // Record only when the password was actually validated in this
                        // request: on the grace-skip path a fresh proof exists and
                        // must NOT be refreshed (fixed 10-min window, no sliding).
                        if (! AdminStepUp::hasFreshProof($admin)) {
                            AdminStepUp::recordProof($admin);
                        }

                        try {
                            $result = app(WalletService::class)->unlockOrders($records, $admin);
                            $amtFmt = number_format($result['total_unlocked_vnd'], 0, ',', '.').'đ';

                            if ($result['unlocked_count'] > 0) {
                                Notification::make()
                                    ->title("Đã mở khóa {$result['unlocked_count']} đơn ({$amtFmt})")
                                    ->body("Bỏ qua {$result['skipped_count']} đơn không ở trạng thái Chờ chốt kỳ.")
                                    ->success()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Không có đơn nào được mở khóa')
                                    ->body("Đã bỏ qua {$result['skipped_count']} đơn vì không ở trạng thái Chờ chốt kỳ.")
                                    ->warning()
                                    ->send();
                            }
                        } catch (Throwable $e) {
                            report($e);

                            Notification::make()
                                ->title('Không thể mở khóa các đơn đã chọn. Vui lòng thử lại sau.')
                                ->danger()
                                ->send();
                        }
                    }),
            ]);
    }
}

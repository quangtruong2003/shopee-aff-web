<?php

namespace App\Filament\Resources\CashbackOrders\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Support\AdminTable;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Services\WalletService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

class CashbackOrdersTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm mã đơn, mã SP, tên sản phẩm, thành viên...')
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
                    ->label('Trạng thái Shopee')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                        'pending', 'processing', 'chờ xác nhận' => 'Chờ xác nhận',
                        'completed', 'hoàn thành', 'đã hoàn thành' => 'Hoàn thành',
                        'cancelled', 'canceled', 'invalid', 'đã hủy', 'không hợp lệ' => 'Đã hủy',
                        'unpaid', 'chưa thanh toán' => 'Chưa thanh toán',
                        default => filled($state) ? (string) $state : '—',
                    })
                    ->color(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                        'completed', 'hoàn thành', 'đã hoàn thành' => 'success',
                        'pending', 'processing', 'chờ xác nhận' => 'warning',
                        'cancelled', 'canceled', 'invalid', 'đã hủy', 'không hợp lệ' => 'danger',
                        default => 'gray',
                    }),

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
                    ->label('Cần đối soát')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Cần xác minh' : '—')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('has_clawback')
                    ->label('Truy thu')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Có truy thu' : '—')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('net_commission_vnd', 'Hoa hồng ròng')
                    ->sortable(),

                TextColumn::make('cashback_rate_percent')
                    ->label('Tỷ lệ hoàn')
                    ->numeric()
                    ->formatStateUsing(fn (int $state): string => "{$state}%")
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('cashback_amount_vnd', 'Tiền hoàn')
                    ->weight('bold')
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
                        CashbackOrder::PAYOUT_PENDING => 'Chờ duyệt',
                        CashbackOrder::PAYOUT_READY => 'Chờ chốt kỳ',
                        CashbackOrder::PAYOUT_UNLOCKED => 'Đã cộng ví',
                        CashbackOrder::PAYOUT_CANCELLED => 'Đã hủy',
                        CashbackOrder::PAYOUT_CLAWBACK => 'Truy thu',
                    ]),

                TernaryFilter::make('attribution_review')->label('Cần đối soát người nhận'),

                TernaryFilter::make('has_clawback')
                    ->label('Cảnh báo truy thu')
                    ->trueLabel('Chỉ đơn có truy thu')
                    ->falseLabel('Không có truy thu'),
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
                    ->modalDescription(fn (): string => 'Mở khóa tất cả các đơn đang ở trạng thái "Chờ chốt kỳ" trong danh sách đã chọn sang ví Khả dụng của thành viên. Các đơn ở trạng thái khác sẽ tự động bỏ qua.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
                    ->modalSubmitActionLabel('Xác nhận chốt kỳ')
                    ->schema([AdminStepUp::operationalPasswordField()])
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data, Action $action): void {
                        /** @var User $admin */
                        $admin = auth()->user();

                        AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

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
                        } catch (DomainException|ValidationException $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();

                            $action->halt();
                        } catch (Throwable $e) {
                            report($e);

                            Notification::make()
                                ->title('Không thể mở khóa các đơn đã chọn. Vui lòng thử lại sau.')
                                ->danger()
                                ->send();

                            $action->halt();
                        }
                    }),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có đơn hoàn tiền nào',
            description: 'Đơn hàng sẽ xuất hiện tại đây sau khi bạn tải tệp báo cáo hoặc đồng bộ đơn từ mục Import & Đồng bộ đơn.',
            icon: Heroicon::OutlinedShoppingBag,
            primaryActions: [
                Action::make('importReportEmpty')
                    ->label('Import báo cáo Shopee')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->color('primary')
                    ->url(ImportShopeeReport::getUrl()),
            ],
        );
    }
}

<?php

namespace App\Filament\Resources\CashbackOrders\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Support\AdminTable;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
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
use Illuminate\Database\Eloquent\Builder;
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
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => filled($record->shopee_status) ? $record->shopeeStatusLabel() : '—')
                    ->placeholder('—')
                    ->color(fn (?string $state, CashbackOrder $record): string => self::filamentColorForTone($record->shopeeStatusTone()))
                    ->description(fn (CashbackOrder $record): ?string => self::distinctItemStatusNote($record)),

                TextColumn::make('shopee_item_status')
                    ->label('Trạng thái SP')
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->itemStatusLabel() ?? '—')
                    ->placeholder('—')
                    ->color(fn (?string $state): string => filled($state) ? self::filamentColorForTone(CashbackOrder::toneForShopeeStatus($state)) : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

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

                TextColumn::make('sync_source')
                    ->label('Nguồn đồng bộ')
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->syncSourceLabel() ?? '—')
                    ->placeholder('—')
                    ->color(fn (?string $state): string => match ($state) {
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'info',
                        CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'success',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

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

                AdminTable::vndColumn('gross_commission_vnd', 'Hoa hồng gộp')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('mcn_fee_vnd', 'Phí MCN')
                    ->sortable()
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

                AdminTable::vndColumn('boost_amount_vnd', 'Thưởng Boost')
                    ->description(fn (CashbackOrder $record): ?string => $record->boostSourceLabel())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('ordered_at')
                    ->label('Ngày đặt')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('last_synced_at')
                    ->label('Đồng bộ lúc')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('shopee_status')
                    ->label('Trạng thái Shopee')
                    ->options([
                        'unpaid' => 'Chưa thanh toán',
                        'pending' => 'Chờ xác nhận / Đang xử lý',
                        'paid' => 'Đã thanh toán',
                        'completed' => 'Hoàn thành',
                        'cancelled' => 'Đã hủy',
                        'invalid' => 'Không hợp lệ',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyNormalizedStatusFilter($query, 'shopee_status', $data['value'] ?? null)),

                SelectFilter::make('shopee_item_status')
                    ->label('Trạng thái sản phẩm')
                    ->options([
                        'unpaid' => 'Chưa thanh toán',
                        'pending' => 'Chờ xác nhận / Đang xử lý',
                        'paid' => 'Đã thanh toán',
                        'completed' => 'Hoàn thành',
                        'cancelled' => 'Đã hủy',
                        'invalid' => 'Không hợp lệ',
                        'returned' => 'Hoàn / trả hàng',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyNormalizedStatusFilter($query, 'shopee_item_status', $data['value'] ?? null)),

                SelectFilter::make('payout_status')
                    ->label('Trạng thái hoàn')
                    ->options([
                        CashbackOrder::PAYOUT_PENDING => 'Chờ duyệt',
                        CashbackOrder::PAYOUT_READY => 'Chờ chốt kỳ',
                        CashbackOrder::PAYOUT_UNLOCKED => 'Đã cộng ví',
                        CashbackOrder::PAYOUT_CANCELLED => 'Đã hủy',
                        CashbackOrder::PAYOUT_CLAWBACK => 'Truy thu',
                    ]),

                SelectFilter::make('sync_source')
                    ->label('Nguồn đồng bộ')
                    ->options([
                        CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Shopee Worker',
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
                        CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Shopee Open API',
                        CashbackOrderEvent::SOURCE_CSV => 'File CSV',
                        CashbackOrderEvent::SOURCE_XLSX => 'File XLSX',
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

    public static function filamentColorForTone(string $tone): string
    {
        return match ($tone) {
            'success' => 'success',
            'warning' => 'warning',
            'info' => 'info',
            'danger' => 'danger',
            default => 'gray',
        };
    }

    private static function distinctItemStatusNote(CashbackOrder $record): ?string
    {
        $itemLabel = $record->itemStatusLabel();
        if ($itemLabel === null) {
            return null;
        }

        if ($itemLabel === $record->shopeeStatusLabel()) {
            return null;
        }

        return "SP: {$itemLabel}";
    }

    /**
     * @param  Builder<CashbackOrder>  $query
     * @return Builder<CashbackOrder>
     */
    private static function applyNormalizedStatusFilter(Builder $query, string $column, ?string $value): Builder
    {
        if (! is_string($value) || trim($value) === '') {
            return $query;
        }

        $include = [];
        $exclude = [];

        switch ($value) {
            case 'unpaid':
                $include = ['unpaid', 'chưa thanh toán', 'Chưa thanh toán', 'chua thanh toan', 'chờ thanh toán', 'Chờ thanh toán'];
                break;

            case 'pending':
                $include = [
                    'pending', 'processing', 'incomplete', 'unverified',
                    'chưa hoàn thành', 'Chưa hoàn thành', 'chua hoan thanh',
                    'đang chờ', 'Đang chờ', 'đang xử lý', 'Đang xử lý',
                    'chờ xác nhận', 'Chờ xác nhận', 'chờ duyệt', 'Chờ duyệt',
                ];
                $exclude = ['cancel', 'hủy', 'Hủy', 'invalid', 'không hợp lệ', 'Không hợp lệ', 'fraud', 'gian lận', 'Gian lận'];
                break;

            case 'paid':
                $include = ['paid', 'đã thanh toán', 'Đã thanh toán', 'da thanh toan'];
                $exclude = ['unpaid', 'chưa thanh toán', 'Chưa thanh toán', 'chua thanh toan'];
                break;

            case 'completed':
                $include = [
                    'complet', 'hoàn thành', 'Hoàn thành', 'hoan thanh',
                    'validat', 'verif', 'đã xác nhận', 'Đã xác nhận',
                    'hợp lệ', 'Hợp lệ', 'approved',
                ];
                $exclude = [
                    'incomplete', 'unverified', 'chưa hoàn thành', 'Chưa hoàn thành', 'chua hoan thanh',
                    'invalid', 'không hợp lệ', 'Không hợp lệ', 'khong hop le',
                    'cancel', 'hủy', 'Hủy', 'fraud', 'gian lận', 'Gian lận',
                ];
                break;

            case 'cancelled':
                $include = [
                    'cancel', 'đã hủy', 'Đã hủy', 'hủy', 'Hủy', 'da huy',
                    'return', 'trả hàng', 'Trả hàng', 'tra hang',
                    'refund', 'hoàn tiền', 'Hoàn tiền', 'hoan tien',
                    'failed', 'thất bại', 'Thất bại', 'void',
                ];
                break;

            case 'invalid':
                $include = [
                    'invalid', 'không hợp lệ', 'Không hợp lệ', 'khong hop le',
                    'fraud', 'gian lận', 'Gian lận', 'reject', 'từ chối', 'Từ chối',
                ];
                break;

            case 'returned':
                $include = ['return', 'trả hàng', 'Trả hàng', 'tra hang', 'refund', 'hoàn tiền', 'Hoàn tiền', 'hoan tien'];
                break;

            default:
                return $query;
        }

        return $query->where(function (Builder $sub) use ($column, $include, $exclude): void {
            $sub->whereNotNull($column)
                ->where(function (Builder $inc) use ($column, $include): void {
                    foreach ($include as $pattern) {
                        $inc->orWhere($column, 'like', "%{$pattern}%");
                    }
                });

            foreach ($exclude as $pattern) {
                $sub->where($column, 'not like', "%{$pattern}%");
            }
        });
    }
}

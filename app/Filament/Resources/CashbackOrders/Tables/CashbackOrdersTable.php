<?php

namespace App\Filament\Resources\CashbackOrders\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Schemas\CashbackOrderInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Services\OrderImageResolver;
use App\Services\WalletService;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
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
    private const LAYOUT_OWNER = 'cashback-orders';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            tabs: ['short', 'medium', 'medium', 'medium'],
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            tabLabels: ['Tất cả', 'Chờ xác nhận', 'Cần đối soát', 'Có truy thu'],
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'group_image_url' => [
                'label' => 'Ảnh',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'image',
                'column' => static fn (string $name, string $label): ImageColumn => ImageColumn::make($name)
                    ->label($label)
                    ->square()
                    ->imageSize(44)
                    ->extraAttributes(['class' => 'shopee-order-thumb'])
                    ->state(fn (CashbackOrder $record): ?string => OrderImageResolver::sanitizeUrl(
                        is_string($record->getAttribute('group_image_url')) ? $record->getAttribute('group_image_url') : (is_string($record->item_image_url) ? $record->item_image_url : null)
                    )),
            ],
            'order_id' => [
                'label' => 'Mã đơn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->extraHeaderAttributes(['class' => 'admin-ledger-identity'])
                    ->extraCellAttributes(['class' => 'admin-ledger-identity'])
                    ->label($label)
                    ->searchable()
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->weight('semibold')
                    ->description(fn (CashbackOrder $record): ?string => self::groupCountDescription($record)),
            ],
            'item_name' => [
                'label' => 'Sản phẩm',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(36)
                    ->tooltip(fn (CashbackOrder $record): ?string => $record->item_name)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'payout_status' => [
                'label' => 'Trạng thái hoàn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, CashbackOrder $record): string => self::groupMixedPayout($record)
                        ? 'Nhiều trạng thái'
                        : $record->buyerPayoutLabel())
                    ->color(fn (string $state, CashbackOrder $record): string => self::groupMixedPayout($record)
                        ? 'gray'
                        : match ($record->payout_status) {
                            CashbackOrder::PAYOUT_PENDING => 'warning',
                            CashbackOrder::PAYOUT_READY => 'info',
                            CashbackOrder::PAYOUT_UNLOCKED => 'success',
                            CashbackOrder::PAYOUT_CLAWBACK => 'danger',
                            default => 'gray',
                        }),
            ],
            'cashback_amount_vnd' => [
                'label' => 'Tiền hoàn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_cashback_total'))
                    ->description(fn (CashbackOrder $record): string => 'Đã cộng: '.self::formatGroupVnd($record, 'group_unlocked_total').' · Còn chờ: '.self::formatGroupVnd($record, 'group_remaining_total'))
                    ->weight('bold'),
            ],
            'user.name' => [
                'label' => 'Thành viên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                    ->placeholder('Khách vãng lai')
                    ->searchable(),
            ],
            'shopee_status' => [
                'label' => 'Trạng thái Shopee',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => self::groupMixedShopee($record)
                        ? 'Nhiều trạng thái'
                        : (filled($record->shopee_status) ? $record->shopeeStatusLabel() : '—'))
                    ->placeholder('—')
                    ->color(fn (?string $state, CashbackOrder $record): string => self::groupMixedShopee($record)
                        ? 'gray'
                        : self::filamentColorForTone($record->shopeeStatusTone()))
                    ->description(fn (CashbackOrder $record): ?string => self::groupMixedShopee($record) ? null : self::distinctItemStatusNote($record)),
            ],
            'shopee_item_status' => [
                'label' => 'Trạng thái SP',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->itemStatusLabel() ?? '—')
                    ->placeholder('—')
                    ->color(fn (?string $state): string => filled($state) ? self::filamentColorForTone(CashbackOrder::toneForShopeeStatus($state)) : 'gray'),
            ],
            'commission_certainty' => [
                'label' => 'Xác nhận hoa hồng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->commissionCertaintyLabel())
                    ->color(fn (?string $state): string => match ($state) {
                        CashbackOrder::CERTAINTY_CONFIRMED => 'success',
                        CashbackOrder::CERTAINTY_ESTIMATED => 'warning',
                        CashbackOrder::CERTAINTY_CONFLICTING => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (CashbackOrder $record): ?string => self::certaintyDescription($record)),
            ],
            'sync_source' => [
                'label' => 'Nguồn đồng bộ',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->syncSourceLabel() ?? '—')
                    ->placeholder('—')
                    ->color(fn (?string $state): string => match ($state) {
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'info',
                        CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'success',
                        default => 'gray',
                    }),
            ],
            'attribution_review' => [
                'label' => 'Cần đối soát',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (bool $state, CashbackOrder $record): string => (int) ($record->group_review_count ?? 0) > 0 ? 'Cần xác minh' : '—')
                    ->color(fn (bool $state, CashbackOrder $record): string => (int) ($record->group_review_count ?? 0) > 0 ? 'warning' : 'gray'),
            ],
            'has_clawback' => [
                'label' => 'Truy thu',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (bool $state, CashbackOrder $record): string => (int) ($record->group_clawback_count ?? 0) > 0 ? 'Có truy thu' : '—')
                    ->color(fn (bool $state, CashbackOrder $record): string => (int) ($record->group_clawback_count ?? 0) > 0 ? 'danger' : 'gray'),
            ],
            'gross_commission_vnd' => [
                'label' => 'Tổng HH',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_gross_total')),
            ],
            'shopee_commission_vnd' => [
                'label' => 'Shopee',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_shopee_total')),
            ],
            'xtra_commission_vnd' => [
                'label' => 'Xtra',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_xtra_total')),
            ],
            'mcn_fee_vnd' => [
                'label' => 'Phí MCN',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_mcn_total')),
            ],
            'net_commission_vnd' => [
                'label' => 'Hoa hồng ròng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_net_total')),
            ],
            'cashback_rate_percent' => [
                'label' => 'Tỷ lệ hoàn',
                'width' => 'short',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->numeric()
                    ->formatStateUsing(fn (int $state): string => "{$state}%"),
            ],
            'boost_amount_vnd' => [
                'label' => 'Thưởng Boost',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn ($state, CashbackOrder $record): string => self::formatGroupVnd($record, 'group_boost_total'))
                    ->description(fn (CashbackOrder $record): ?string => $record->boostSourceLabel()),
            ],
            'ordered_at' => [
                'label' => 'Ngày đặt',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'last_synced_at' => [
                'label' => 'Đồng bộ lúc',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'last_reconciled_checked_at' => [
                'label' => 'Kiểm tra gần nhất',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Chưa kiểm tra'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm đơn hàng')
            ->searchUsing(fn (Builder $query, string $search): Builder => self::applyGroupSearch($query, $search))
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('payout_status')
                    ->label('Trạng thái hoàn')
                    ->options([
                        CashbackOrder::PAYOUT_PENDING => 'Dự kiến',
                        CashbackOrder::PAYOUT_READY => 'Chờ xác nhận hoa hồng',
                        CashbackOrder::PAYOUT_UNLOCKED => 'Đã cộng ví',
                        CashbackOrder::PAYOUT_CANCELLED => 'Đã hủy',
                        CashbackOrder::PAYOUT_CLAWBACK => 'Thu hồi',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyGroupPayoutFilter($query, $data['value'] ?? null)),
                SelectFilter::make('commission_certainty')
                    ->label('Xác nhận hoa hồng')
                    ->options([
                        CashbackOrder::CERTAINTY_CONFIRMED => 'Đã xác nhận',
                        CashbackOrder::CERTAINTY_ESTIMATED => 'Dự kiến',
                        CashbackOrder::CERTAINTY_UNCONFIRMED => 'Chờ xác nhận hoa hồng',
                        CashbackOrder::CERTAINTY_CONFLICTING => 'Sai lệch dữ liệu',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyGroupExactFilter($query, 'commission_certainty', $data['value'] ?? null)),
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
                    ->query(fn (Builder $query, array $data): Builder => self::applyGroupNormalizedStatusFilter($query, 'shopee_status', $data['value'] ?? null)),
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
                    ->query(fn (Builder $query, array $data): Builder => self::applyGroupNormalizedStatusFilter($query, 'shopee_item_status', $data['value'] ?? null)),
                SelectFilter::make('sync_source')
                    ->label('Nguồn đồng bộ')
                    ->options([
                        CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Shopee Worker',
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
                        CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Shopee Open API',
                        CashbackOrderEvent::SOURCE_CSV => 'File CSV',
                        CashbackOrderEvent::SOURCE_XLSX => 'File XLSX',
                        CashbackOrderEvent::SOURCE_HISTORICAL_RECONCILE => 'Đối soát lịch sử',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyGroupExactFilter($query, 'sync_source', $data['value'] ?? null)),
                TernaryFilter::make('attribution_review')
                    ->label('Cần đối soát người nhận')
                    ->queries(
                        true: fn (Builder $query): Builder => self::applyGroupBooleanFilter($query, 'attribution_review', true, ['user_id' => null]),
                        false: fn (Builder $query): Builder => self::applyGroupBooleanFilter($query, 'attribution_review', false, ['user_id' => null]),
                    ),
                TernaryFilter::make('has_clawback')
                    ->label('Cảnh báo truy thu')
                    ->trueLabel('Chỉ đơn có truy thu')
                    ->falseLabel('Không có truy thu')
                    ->queries(
                        true: fn (Builder $query): Builder => self::applyGroupBooleanFilter($query, 'has_clawback', true),
                        false: fn (Builder $query): Builder => self::applyGroupBooleanFilter($query, 'has_clawback', false),
                    ),
            ])
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(static fn (): array => CashbackOrderInfolist::loadingRegion()->navigationAttributes(), merge: true),
                ActionGroup::make([
                    CashbackOrderResource::makeReviewAttributionAction(),
                    CashbackOrderResource::makeUnlockOrderAction(),
                ])
                    ->label('Xử lý đơn')
                    ->icon(Heroicon::OutlinedEllipsisHorizontal)
                    ->color('gray')
                    ->button(),
            ])
            ->toolbarActions([
                BulkAction::make('unlockOrders')
                    ->label('Mở khóa phần đủ điều kiện')
                    ->icon(Heroicon::OutlinedLockOpen)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Mở khóa tiền hoàn đủ điều kiện hàng loạt')
                    ->modalDescription(fn (): string => 'Mở khóa các sản phẩm đủ điều kiện (hoàn thành, đã xác nhận hoa hồng, đúng chủ sở hữu) trong các đơn đã chọn sang ví Khả dụng. Sản phẩm chưa đủ căn cứ sẽ được giữ nguyên.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
                    ->modalSubmitActionLabel('Xác nhận mở khóa')
                    ->schema([AdminStepUp::operationalPasswordField()])
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data, Action $action): void {
                        /** @var User $admin */
                        $admin = auth()->user();

                        AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                        try {
                            $items = $records
                                ->flatMap(fn (CashbackOrder $record): Collection => CashbackOrderResource::eligibleUnlockItems($record))
                                ->unique(fn (CashbackOrder $item): int => (int) $item->getKey())
                                ->values();
                            $result = app(WalletService::class)->unlockOrders($items, $admin);
                            $amtFmt = number_format($result['total_unlocked_vnd'], 0, ',', '.').'đ';

                            if ($result['unlocked_count'] > 0) {
                                Notification::make()
                                    ->title("Đã mở khóa {$result['unlocked_count']} sản phẩm ({$amtFmt})")
                                    ->body("Bỏ qua {$result['skipped_count']} sản phẩm không đủ điều kiện.")
                                    ->success()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Không có sản phẩm nào được mở khóa')
                                    ->body('Các đơn đã chọn chưa có sản phẩm nào đủ điều kiện mở khóa.')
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
                    ->url(ImportShopeeReport::getUrl())
                    ->extraAttributes(ImportShopeeReport::loadingRegion()->navigationAttributes(), merge: true),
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

    public static function applyGroupPayoutFilter(Builder $query, ?string $value): Builder
    {
        if (! is_string($value) || trim($value) === '') {
            return $query;
        }

        return self::applyGroupExists($query, function ($sub) use ($value): void {
            $sub->where('payout_status', $value);
        });
    }

    public static function applyGroupReviewFilter(Builder $query): Builder
    {
        return self::applyGroupExists($query, function ($sub): void {
            $sub->where('attribution_review', true)->whereNull('user_id');
        });
    }

    public static function applyGroupClawbackFilter(Builder $query): Builder
    {
        return self::applyGroupExists($query, function ($sub): void {
            $sub->where('has_clawback', true);
        });
    }

    private static function groupMixedPayout(CashbackOrder $record): bool
    {
        $min = $record->getAttribute('group_payout_min');
        $max = $record->getAttribute('group_payout_max');

        return $min !== null && $max !== null && $min !== $max;
    }

    private static function groupMixedShopee(CashbackOrder $record): bool
    {
        $min = $record->getAttribute('group_shopee_min');
        $max = $record->getAttribute('group_shopee_max');

        return $min !== null && $max !== null && $min !== $max;
    }

    private static function groupCountDescription(CashbackOrder $record): ?string
    {
        $count = (int) ($record->group_item_count ?? 1);
        if ($count > 1) {
            return '+'.($count - 1).' sản phẩm khác';
        }

        $qty = max(1, (int) ($record->quantity ?? 1));

        return $qty > 1 ? 'Số lượng: '.$qty : null;
    }

    private static function certaintyDescription(CashbackOrder $record): ?string
    {
        $reason = $record->commissionCertaintyReasonLabel();
        if ($reason !== null) {
            return $reason;
        }

        return $record->last_reconciled_checked_at !== null
            ? 'Kiểm tra gần nhất: '.$record->last_reconciled_checked_at->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')
            : null;
    }

    private static function formatGroupVnd(CashbackOrder $record, string $attribute): string
    {
        $value = $record->getAttribute($attribute);
        if ($value === null || $value === '') {
            return '—';
        }

        return number_format((int) $value, 0, ',', '.').'đ';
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

    private static function applyGroupExactFilter(Builder $query, string $column, ?string $value): Builder
    {
        if (! is_string($value) || trim($value) === '') {
            return $query;
        }

        return self::applyGroupExists($query, function ($sub) use ($column, $value): void {
            $sub->where($column, $value);
        });
    }

    private static function applyGroupNormalizedStatusFilter(Builder $query, string $column, ?string $value): Builder
    {
        if (! is_string($value) || trim($value) === '') {
            return $query;
        }

        return self::applyGroupExists($query, function ($sub) use ($column, $value): void {
            self::applyNormalizedStatusConstraint($sub, $column, $value);
        });
    }

    private static function applyGroupBooleanFilter(
        Builder $query,
        string $column,
        bool $expected,
        array $extraWhere = [],
    ): Builder {
        $constraint = function ($sub) use ($column, $extraWhere): void {
            $sub->where($column, true);
            foreach ($extraWhere as $key => $value) {
                if ($value === null) {
                    $sub->whereNull($key);
                } else {
                    $sub->where($key, $value);
                }
            }
        };

        if ($expected) {
            return self::applyGroupExists($query, $constraint);
        }

        return self::applyGroupNotExists($query, $constraint);
    }

    private static function applyGroupSearch(Builder $query, string $search): Builder
    {
        $needle = trim($search);
        if ($needle === '') {
            return $query;
        }

        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($needle)).'%';

        return $query->where(function (Builder $outer) use ($pattern): void {
            self::applyGroupExists($outer, function ($sub) use ($pattern): void {
                $sub->where(function ($match) use ($pattern): void {
                    $match->whereRaw("LOWER(sibling.order_id) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(sibling.item_id) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(sibling.item_name) LIKE ? ESCAPE '!'", [$pattern]);
                });
            });
            $outer->orWhereHas('user', function (Builder $userQuery) use ($pattern): void {
                $userQuery->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$pattern]);
            });
        });
    }

    private static function applyGroupExists(Builder $query, Closure $constraint): Builder
    {
        $outerTable = $query->getModel()->getTable();

        return $query->whereExists(function ($sub) use ($outerTable, $constraint): void {
            self::buildGroupSubquery($sub, $outerTable);
            $constraint($sub);
        });
    }

    private static function applyGroupNotExists(Builder $query, Closure $constraint): Builder
    {
        $outerTable = $query->getModel()->getTable();

        return $query->whereNotExists(function ($sub) use ($outerTable, $constraint): void {
            self::buildGroupSubquery($sub, $outerTable);
            $constraint($sub);
        });
    }

    private static function buildGroupSubquery($sub, string $outerTable): void
    {
        $sub->selectRaw('1')
            ->from('cashback_orders as sibling')
            ->whereColumn('sibling.order_id', $outerTable.'.order_id')
            ->where(function ($owner) use ($outerTable): void {
                $owner->where(function ($attributed) use ($outerTable): void {
                    $attributed->whereNotNull('sibling.user_id')
                        ->whereColumn('sibling.user_id', $outerTable.'.user_id');
                })->orWhere(function ($unattributed) use ($outerTable): void {
                    $unattributed->whereNull('sibling.user_id')
                        ->whereColumn('sibling.id', $outerTable.'.id');
                });
            });
    }

    private static function applyNormalizedStatusConstraint($query, string $column, string $value): void
    {
        [$include, $exclude] = self::normalizedStatusConditions($value);
        if ($include === []) {
            return;
        }

        $query->whereNotNull('sibling.'.$column)
            ->where(function ($inc) use ($column, $include): void {
                foreach ($include as $pattern) {
                    $inc->orWhere('sibling.'.$column, 'like', "%{$pattern}%");
                }
            });

        foreach ($exclude as $pattern) {
            $query->where('sibling.'.$column, 'not like', "%{$pattern}%");
        }
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function normalizedStatusConditions(string $value): array
    {
        return match ($value) {
            'unpaid' => [
                ['unpaid', 'chưa thanh toán', 'Chưa thanh toán', 'chua thanh toan', 'chờ thanh toán', 'Chờ thanh toán'],
                [],
            ],
            'pending' => [
                [
                    'pending', 'processing', 'incomplete', 'unverified',
                    'chưa hoàn thành', 'Chưa hoàn thành', 'chua hoan thanh',
                    'đang chờ', 'Đang chờ', 'đang xử lý', 'Đang xử lý',
                    'chờ xác nhận', 'Chờ xác nhận', 'chờ duyệt', 'Chờ duyệt',
                ],
                ['cancel', 'hủy', 'Hủy', 'invalid', 'không hợp lệ', 'Không hợp lệ', 'fraud', 'gian lận', 'Gian lận'],
            ],
            'paid' => [
                ['paid', 'đã thanh toán', 'Đã thanh toán', 'da thanh toan'],
                ['unpaid', 'chưa thanh toán', 'Chưa thanh toán', 'chua thanh toan'],
            ],
            'completed' => [
                [
                    'complet', 'hoàn thành', 'Hoàn thành', 'hoan thanh',
                    'validat', 'verif', 'đã xác nhận', 'Đã xác nhận',
                    'hợp lệ', 'Hợp lệ', 'approved',
                ],
                [
                    'incomplete', 'unverified', 'chưa hoàn thành', 'Chưa hoàn thành', 'chua hoan thanh',
                    'invalid', 'không hợp lệ', 'Không hợp lệ', 'khong hop le',
                    'cancel', 'hủy', 'Hủy', 'fraud', 'gian lận', 'Gian lận',
                ],
            ],
            'cancelled' => [
                [
                    'cancel', 'đã hủy', 'Đã hủy', 'hủy', 'Hủy', 'da huy',
                    'return', 'trả hàng', 'Trả hàng', 'tra hang',
                    'refund', 'hoàn tiền', 'Hoàn tiền', 'hoan tien',
                    'failed', 'thất bại', 'Thất bại', 'void',
                ],
                [],
            ],
            'invalid' => [
                [
                    'invalid', 'không hợp lệ', 'Không hợp lệ', 'khong hop le',
                    'fraud', 'gian lận', 'Gian lận', 'reject', 'từ chối', 'Từ chối',
                ],
                [],
            ],
            'returned' => [
                ['return', 'trả hàng', 'Trả hàng', 'tra hang', 'refund', 'hoàn tiền', 'Hoàn tiền', 'hoan tien'],
                [],
            ],
            default => [[], []],
        };
    }
}

<?php

namespace App\Filament\Resources\CashbackOrders\Schemas;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ReferralCommission;
use App\Services\OrderImageResolver;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

class CashbackOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewEntry::make('group_summary')
                    ->hiddenLabel()
                    ->view('filament.partials.cashback-order-summary')
                    ->viewData(fn (CashbackOrder $record): array => [
                        'items' => CashbackOrderResource::groupItems($record),
                        'currentId' => (int) $record->getKey(),
                    ])
                    ->columnSpanFull(),

                Section::make('Sản phẩm trong đơn (nhóm)')
                    ->description(fn (CashbackOrder $record): string => 'Nhóm gồm các dòng cùng mã đơn và cùng chủ sở hữu. Dòng đang xem được đánh dấu; mỗi dòng giữ hoa hồng, trạng thái và lịch sử riêng.')
                    ->schema([
                        ViewEntry::make('group_items')
                            ->hiddenLabel()
                            ->view('filament.partials.cashback-order-items')
                            ->viewData(fn (CashbackOrder $record): array => [
                                'items' => self::loadGroupItems($record),
                                'currentId' => (int) $record->getKey(),
                            ])
                            ->columnSpanFull(),
                    ]),

                Section::make('Dòng đang xem — Thông tin Shopee')
                    ->description('Các trường dưới đây thuộc đúng dòng sản phẩm đang xem, không phải tổng cả nhóm.')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('order_id')
                            ->label('Mã đơn hàng')
                            ->copyable()
                            ->weight('bold'),

                        TextEntry::make('item_id')
                            ->label('Mã sản phẩm (Item ID)')
                            ->placeholder('—'),

                        TextEntry::make('model_id')
                            ->label('Mã phân loại (Model ID)')
                            ->placeholder('—'),

                        TextEntry::make('item_name')
                            ->label('Tên sản phẩm')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('quantity')
                            ->label('Số lượng')
                            ->formatStateUsing(fn (?int $state): string => number_format(max(1, (int) ($state ?? 1)), 0, ',', '.').' sản phẩm'),

                        TextEntry::make('buyer_type')
                            ->label('Loại người mua')
                            ->formatStateUsing(fn (?string $state): string => self::formatBuyerType($state))
                            ->placeholder('—'),

                        TextEntry::make('sync_source')
                            ->label('Nguồn đồng bộ')
                            ->badge()
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->syncSourceLabel() ?? '—')
                            ->placeholder('—')
                            ->color(fn (?string $state): string => match ($state) {
                                CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'info',
                                CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'success',
                                default => 'gray',
                            }),

                        TextEntry::make('shopee_status')
                            ->label('Trạng thái Shopee')
                            ->badge()
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => filled($record->shopee_status) ? $record->shopeeStatusLabel() : '—')
                            ->placeholder('—')
                            ->color(fn (?string $state, CashbackOrder $record): string => CashbackOrdersTable::filamentColorForTone($record->shopeeStatusTone())),

                        TextEntry::make('shopee_item_status')
                            ->label('Trạng thái sản phẩm')
                            ->badge()
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->itemStatusLabel() ?? '—')
                            ->placeholder('—')
                            ->color(fn (?string $state): string => filled($state) ? CashbackOrdersTable::filamentColorForTone(CashbackOrder::toneForShopeeStatus($state)) : 'gray'),

                        TextEntry::make('payout_status')
                            ->label('Trạng thái hoàn tiền')
                            ->badge()
                            ->formatStateUsing(fn (string $state, CashbackOrder $record): string => $record->payoutStatusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                CashbackOrder::PAYOUT_PENDING => 'warning',
                                CashbackOrder::PAYOUT_READY => 'info',
                                CashbackOrder::PAYOUT_UNLOCKED => 'success',
                                CashbackOrder::PAYOUT_CLAWBACK => 'danger',
                                default => 'gray',
                            }),

                        IconEntry::make('has_clawback')
                            ->label('Cảnh báo truy thu')
                            ->boolean()
                            ->trueColor('danger')
                            ->falseColor('success'),

                        TextEntry::make('invalid_reason')
                            ->label('Lý do hủy / không hợp lệ')
                            ->color('danger')
                            ->visible(fn (CashbackOrder $record): bool => filled($record->invalid_reason))
                            ->columnSpanFull(),
                    ]),

                Section::make('Dòng đang xem — Kế toán hoa hồng & Hoàn tiền')
                    ->description('Số liệu của riêng dòng đang xem. Tổng cả nhóm nằm ở phần tóm tắt phía trên.')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('order_amount_vnd')
                            ->label('Giá trị đơn hàng')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('gross_commission_vnd')
                            ->label('Hoa hồng gộp (trước MCN)')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                            ->placeholder('—'),

                        TextEntry::make('mcn_fee_vnd')
                            ->label('Phí quản lý MCN')
                            ->formatStateUsing(fn (?int $state): string => number_format((int) ($state ?? 0), 0, ',', '.').'đ'),

                        TextEntry::make('shopee_commission_vnd')
                            ->label('Hoa hồng Shopee (sau trần)')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                            ->placeholder('—'),

                        TextEntry::make('xtra_commission_vnd')
                            ->label('Hoa hồng Xtra (người bán)')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                            ->placeholder('—'),

                        TextEntry::make('commission_certainty')
                            ->label('Mức xác nhận hoa hồng')
                            ->badge()
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->commissionCertaintyLabel())
                            ->color(fn (?string $state): string => match ($state) {
                                CashbackOrder::CERTAINTY_CONFIRMED => 'success',
                                CashbackOrder::CERTAINTY_ESTIMATED => 'warning',
                                CashbackOrder::CERTAINTY_CONFLICTING => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('commission_certainty_reason')
                            ->label('Lý do chưa đủ căn cứ')
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->commissionCertaintyReasonLabel() ?? '—')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('commission_confirmed_at')
                            ->label('Xác nhận hoa hồng lúc')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('Chưa xác nhận'),

                        TextEntry::make('last_reconciled_checked_at')
                            ->label('Đối soát kiểm tra gần nhất')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('Chưa kiểm tra'),

                        TextEntry::make('net_commission_vnd')
                            ->label('Hoa hồng ròng')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->weight('bold'),

                        TextEntry::make('cashback_rate_percent')
                            ->label('Tỷ lệ hoàn đã khóa')
                            ->formatStateUsing(fn (int $state): string => "{$state}%")
                            ->badge()
                            ->color('primary'),

                        TextEntry::make('cashback_amount_vnd')
                            ->label('Tiền hoàn cho thành viên')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->color('success')
                            ->weight('bold'),

                        TextEntry::make('boost_amount_vnd')
                            ->label('Thưởng tăng hoàn tiền (Boost)')
                            ->formatStateUsing(fn (?int $state): string => number_format((int) ($state ?? 0), 0, ',', '.').'đ')
                            ->color(fn (?int $state): ?string => ((int) ($state ?? 0)) > 0 ? 'info' : null),

                        TextEntry::make('boost_source')
                            ->label('Nguồn thưởng Boost')
                            ->badge()
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->boostSourceLabel() ?? 'Không áp dụng')
                            ->placeholder('Không áp dụng')
                            ->color(fn (?string $state, CashbackOrder $record): string => $record->boostSourceLabel() !== null ? 'info' : 'gray'),

                        IconEntry::make('margin_guardrail_applied')
                            ->label('Áp dụng trần biên LN (Guardrail)')
                            ->boolean()
                            ->trueColor('warning')
                            ->falseColor('gray'),

                        TextEntry::make('unlocked_amount_vnd')
                            ->label('Đã mở khóa sang ví Khả dụng')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->weight('bold'),

                        TextEntry::make('referralCommission.status')
                            ->label('Trạng thái hoa hồng giới thiệu (CTV)')
                            ->badge()
                            ->visible(fn (CashbackOrder $record): bool => self::resolveReferralCommission($record) !== null)
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => self::resolveReferralCommission($record)?->statusLabel() ?? '—')
                            ->color(fn (?string $state): string => match ($state) {
                                ReferralCommission::STATUS_PENDING => 'warning',
                                ReferralCommission::STATUS_HOLDING => 'info',
                                ReferralCommission::STATUS_AVAILABLE => 'success',
                                ReferralCommission::STATUS_REVERSED => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('referralCommission.commission_vnd')
                            ->label('Hoa hồng giới thiệu (CTV)')
                            ->visible(fn (CashbackOrder $record): bool => self::resolveReferralCommission($record) !== null)
                            ->formatStateUsing(fn (?int $state, CashbackOrder $record): string => self::formatReferralCommissionDetail(self::resolveReferralCommission($record))),
                    ]),

                Section::make('Mốc thời gian đơn hàng & đồng bộ')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('clicked_at')
                            ->label('Thời điểm bấm link')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('—'),

                        TextEntry::make('ordered_at')
                            ->label('Thời điểm đặt hàng')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('—'),

                        TextEntry::make('completed_at')
                            ->label('Thời điểm Shopee hoàn thành')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('Chưa hoàn thành'),

                        TextEntry::make('unlocked_at')
                            ->label('Thời điểm mở khóa ví')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('Chưa mở khóa'),

                        TextEntry::make('last_synced_at')
                            ->label('Đồng bộ gần nhất')
                            ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                            ->placeholder('—'),
                    ]),

                Section::make('Dòng đang xem — Lịch sử trạng thái & biến động hoa hồng')
                    ->description('Nhật ký tự động ghi nhận từng lần đồng bộ, đổi trạng thái đơn/sản phẩm, biến động hoa hồng (gộp/MCN/ròng), thưởng Boost và mở khóa ví của dòng đang xem.')
                    ->schema([
                        ViewEntry::make('events_timeline')
                            ->hiddenLabel()
                            ->view('filament.partials.cashback-order-timeline')
                            ->viewData(fn (CashbackOrder $record): array => [
                                'events' => self::loadTimelineEvents($record),
                            ])
                            ->columnSpanFull(),
                    ]),

                Section::make('Gán thành viên & Tracking Sub ID')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('Khách vãng lai'),

                        TextEntry::make('converted_link_id')
                            ->label('Link chuyển đổi #')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "#{$state}" : '—')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveConvertedLinkUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('—'),

                        TextEntry::make('import_batch_id')
                            ->label('Đợt Import gần nhất')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "Đợt #{$state}" : '—')
                            ->url(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record))
                            ->color(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveImportBatchUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('—'),

                        TextEntry::make('sub1')->label('sub1')->placeholder('—'),
                        TextEntry::make('sub2')->label('sub2')->placeholder('—'),
                        TextEntry::make('sub3')->label('sub3')->placeholder('—'),
                        TextEntry::make('sub4')->label('sub4')->placeholder('—'),
                        TextEntry::make('sub5')->label('sub5')->placeholder('—'),
                    ]),
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function loadGroupItems(CashbackOrder $record): array
    {
        $items = CashbackOrderResource::groupItems($record);
        $images = app(OrderImageResolver::class)->resolveForOrders($items);

        return $items->map(function (CashbackOrder $item) use ($images): array {
            return [
                'id' => (int) $item->getKey(),
                'item_image_url' => $images[(int) $item->getKey()] ?? null,
                'item_id' => $item->item_id,
                'model_id' => $item->model_id,
                'item_name' => $item->item_name,
                'quantity' => $item->quantity,
                'payout_label' => $item->buyerPayoutLabel(),
                'shopee_status_label' => filled($item->shopee_status) ? $item->shopeeStatusLabel() : null,
                'item_status_label' => $item->itemStatusLabel(),
                'gross_commission_vnd' => $item->gross_commission_vnd,
                'shopee_commission_vnd' => $item->shopee_commission_vnd,
                'xtra_commission_vnd' => $item->xtra_commission_vnd,
                'mcn_fee_vnd' => $item->mcn_fee_vnd,
                'net_commission_vnd' => $item->net_commission_vnd,
                'cashback_amount_vnd' => $item->cashback_amount_vnd,
                'unlocked_amount_vnd' => $item->unlocked_amount_vnd,
                'certainty_label' => $item->commissionCertaintyLabel(),
                'certainty_reason' => $item->commissionCertaintyReasonLabel(),
                'last_reconciled_checked_at' => $item->last_reconciled_checked_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y'),
                'invalid_reason' => $item->invalid_reason,
            ];
        })->values()->all();
    }

    private static function formatBuyerType(?string $buyerType): string
    {
        $norm = strtoupper(trim((string) ($buyerType ?? '')));

        return match ($norm) {
            '' => '—',
            'NEW', 'NEW_BUYER' => 'Khách mới (NEW)',
            'EXISTING', 'EXISTING_BUYER', 'OLD' => 'Khách cũ (EXISTING)',
            default => trim((string) $buyerType),
        };
    }

    private static function resolveReferralCommission(CashbackOrder $record): ?ReferralCommission
    {
        if (! $record->relationLoaded('referralCommission')) {
            $record->load('referralCommission.referrer:id,name');
        }

        return $record->referralCommission;
    }

    private static function formatReferralCommissionDetail(?ReferralCommission $commission): string
    {
        if ($commission === null) {
            return '—';
        }

        $parts = [
            number_format((int) $commission->commission_vnd, 0, ',', '.').'đ',
            "Hạng {$commission->tierLabel()} ({$commission->rate_percent}%)",
        ];

        if ($commission->referrer !== null) {
            $parts[] = "CTV: {$commission->referrer->name} (u{$commission->referrer_id})";
        }

        return implode(' · ', $parts);
    }

    /**
     * @return Collection<int, CashbackOrderEvent>
     */
    private static function loadTimelineEvents(CashbackOrder $record): Collection
    {
        if (! $record->relationLoaded('events')) {
            $record->load([
                'events.actor:id,name',
                'events.importBatch:id,filename',
            ]);
        }

        return $record->events;
    }

    private static function resolveUserUrl(CashbackOrder $record): ?string
    {
        if ($record->user_id === null || $record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }

    private static function resolveConvertedLinkUrl(CashbackOrder $record): ?string
    {
        if ($record->converted_link_id === null || $record->convertedLink === null || ! ConvertedLinkResource::canView($record->convertedLink)) {
            return null;
        }

        return ConvertedLinkResource::getUrl('view', ['record' => $record->converted_link_id]);
    }

    private static function resolveImportBatchUrl(CashbackOrder $record): ?string
    {
        if ($record->import_batch_id === null || $record->importBatch === null || ! ImportBatchResource::canView($record->importBatch)) {
            return null;
        }

        return ImportBatchResource::getUrl('view', ['record' => $record->import_batch_id]);
    }
}

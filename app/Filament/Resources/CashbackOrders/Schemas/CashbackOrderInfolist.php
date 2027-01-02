<?php

namespace App\Filament\Resources\CashbackOrders\Schemas;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ReferralCommission;
use App\Services\OrderImageResolver;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

class CashbackOrderInfolist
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
        $two = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 2]);
        $three = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]);
        $four = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 4]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Đối soát tiền hoàn',
                    description: null,
                    columns: $four,
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section
                        ->description(fn (CashbackOrder $record): string => number_format((int) $record->group_item_count, 0, ',', '.').' dòng sản phẩm · Tổng theo đơn và người nhận'),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('user.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                                ->url(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record))
                                ->color(fn (CashbackOrder $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                                ->placeholder(fn (CashbackOrder $record): string => $record->attribution_review ? 'Chưa xác định' : 'Khách vãng lai'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tổng tiền hoàn',
                            make: static fn (string $label): TextEntry => TextEntry::make('group_cashback_total')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' đ')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đã cộng ví',
                            make: static fn (string $label): TextEntry => TextEntry::make('group_unlocked_total')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Còn chờ',
                            make: static fn (string $label): TextEntry => TextEntry::make('group_remaining_total')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' đ'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('group_review_count')
                                ->label('Cần xác minh người nhận')
                                ->formatStateUsing(fn (int $state): string => "{$state} dòng sản phẩm")
                                ->visible(fn (CashbackOrder $record): bool => $record->group_review_count > 0)
                                ->color('warning'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('group_clawback_count')
                                ->label('Có truy thu')
                                ->formatStateUsing(fn (int $state): string => "{$state} dòng sản phẩm")
                                ->visible(fn (CashbackOrder $record): bool => $record->group_clawback_count > 0)
                                ->color('danger'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Sản phẩm trong đơn',
                    description: 'Đối chiếu trạng thái và tiền hoàn của từng sản phẩm.',
                    columns: Tracks::fixed(1),
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section->footerActions([
                        CashbackOrderResource::makeUnlockOrderAction(),
                    ]),
                    children: [
                        Node::entry(
                            kind: 'panel',
                            label: null,
                            span: $full,
                            make: static fn (?string $label): ViewEntry => ViewEntry::make('group_items')
                                ->hiddenLabel()
                                ->view('filament.partials.cashback-order-items')
                                ->viewData(fn (CashbackOrder $record): array => ['items' => self::loadGroupItems($record)])
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Nguồn ghi nhận và mã theo dõi',
                    description: null,
                    columns: $three,
                    span: $full,
                    defaultCollapsed: true,
                    configureReady: static fn (Section $section): Section => $section
                        ->collapsible()
                        ->collapsed(fn (CashbackOrder $record): bool => ! ($record->attribution_review && $record->user_id === null))
                        ->footerActions([CashbackOrderResource::makeReviewAttributionAction()]),
                    children: [
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('converted_link_id')
                                ->visible(fn (CashbackOrder $record): bool => filled($record->converted_link_id))
                                ->label('Link chuyển đổi #')
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? "#{$state}" : '—')
                                ->url(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record))
                                ->color(fn (CashbackOrder $record): ?string => self::resolveConvertedLinkUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveConvertedLinkUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                                ->placeholder('—'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('import_batch_id')
                                ->visible(fn (CashbackOrder $record): bool => filled($record->import_batch_id))
                                ->label('Đợt Import gần nhất')
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? "Đợt #{$state}" : '—')
                                ->url(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record))
                                ->color(fn (CashbackOrder $record): ?string => self::resolveImportBatchUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (CashbackOrder $record): ?Heroicon => self::resolveImportBatchUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                                ->placeholder('—'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('sub1')->label('sub1')->visible(fn (CashbackOrder $record): bool => filled($record->getAttribute('sub1'))),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('sub2')->label('sub2')->visible(fn (CashbackOrder $record): bool => filled($record->getAttribute('sub2'))),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('sub3')->label('sub3')->visible(fn (CashbackOrder $record): bool => filled($record->getAttribute('sub3'))),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('sub4')->label('sub4')->visible(fn (CashbackOrder $record): bool => filled($record->getAttribute('sub4'))),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('sub5')->label('sub5')->visible(fn (CashbackOrder $record): bool => filled($record->getAttribute('sub5'))),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('missing_source_metadata')
                                ->hiddenLabel()
                                ->state('Chưa ghi nhận liên kết chuyển đổi, đợt nhập hoặc mã theo dõi sub1–sub5 cho dòng này.')
                                ->visible(fn (CashbackOrder $record): bool => collect($record->only(['converted_link_id', 'import_batch_id', 'sub1', 'sub2', 'sub3', 'sub4', 'sub5']))->doesntContain(fn (mixed $value): bool => filled($value)))
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Dòng sản phẩm đang xem',
                    description: null,
                    columns: $three,
                    configureReady: static fn (Section $section): Section => $section
                        ->description(fn (CashbackOrder $record): string => 'Chi tiết Shopee của bản ghi #'.$record->getKey().'.'),
                    children: [
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã đơn hàng',
                            make: static fn (string $label): TextEntry => TextEntry::make('order_id')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Mã sản phẩm (Item ID)',
                            make: static fn (string $label): TextEntry => TextEntry::make('item_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Mã phân loại (Model ID)',
                            make: static fn (string $label): TextEntry => TextEntry::make('model_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tên sản phẩm',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('item_name')->label($label)->placeholder('—')->columnSpanFull(),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Số lượng',
                            make: static fn (string $label): TextEntry => TextEntry::make('quantity')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => number_format(max(1, (int) ($state ?? 1)), 0, ',', '.').' sản phẩm'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Loại người mua',
                            make: static fn (string $label): TextEntry => TextEntry::make('buyer_type')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state): string => self::formatBuyerType($state))
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Nguồn đồng bộ',
                            make: static fn (string $label): TextEntry => TextEntry::make('sync_source')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->syncSourceLabel() ?? '—')
                                ->placeholder('—')
                                ->color(fn (?string $state): string => match ($state) {
                                    CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'info',
                                    CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'success',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái Shopee',
                            make: static fn (string $label): TextEntry => TextEntry::make('shopee_status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => filled($record->shopee_status) ? $record->shopeeStatusLabel() : '—')
                                ->placeholder('—')
                                ->color(fn (?string $state, CashbackOrder $record): string => CashbackOrdersTable::filamentColorForTone($record->shopeeStatusTone())),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái sản phẩm',
                            make: static fn (string $label): TextEntry => TextEntry::make('shopee_item_status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->itemStatusLabel() ?? '—')
                                ->placeholder('—')
                                ->color(fn (?string $state): string => filled($state) ? CashbackOrdersTable::filamentColorForTone(CashbackOrder::toneForShopeeStatus($state)) : 'gray'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái hoàn tiền',
                            make: static fn (string $label): TextEntry => TextEntry::make('payout_status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, CashbackOrder $record): string => $record->payoutStatusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    CashbackOrder::PAYOUT_PENDING => 'warning',
                                    CashbackOrder::PAYOUT_READY => 'info',
                                    CashbackOrder::PAYOUT_UNLOCKED => 'success',
                                    CashbackOrder::PAYOUT_CLAWBACK => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'icon',
                            label: 'Cảnh báo truy thu',
                            make: static fn (string $label): IconEntry => IconEntry::make('has_clawback')
                                ->label($label)
                                ->boolean()
                                ->trueColor('danger')
                                ->falseColor('success'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('invalid_reason')
                                ->label('Lý do hủy / không hợp lệ')
                                ->color('danger')
                                ->visible(fn (CashbackOrder $record): bool => filled($record->invalid_reason))
                                ->columnSpanFull(),
                            span: $full,
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Kế toán dòng sản phẩm',
                    description: 'Các khoản dưới đây thuộc riêng dòng đang xem, không phải tổng đơn.',
                    columns: $three,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Giá trị đơn hàng',
                            make: static fn (string $label): TextEntry => TextEntry::make('order_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng gộp (trước MCN)',
                            make: static fn (string $label): TextEntry => TextEntry::make('gross_commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Phí quản lý MCN',
                            make: static fn (string $label): TextEntry => TextEntry::make('mcn_fee_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => number_format((int) ($state ?? 0), 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng Shopee (sau trần)',
                            make: static fn (string $label): TextEntry => TextEntry::make('shopee_commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng Xtra (người bán)',
                            make: static fn (string $label): TextEntry => TextEntry::make('xtra_commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? number_format($state, 0, ',', '.').'đ' : '—')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Mức xác nhận hoa hồng',
                            make: static fn (string $label): TextEntry => TextEntry::make('commission_certainty')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->commissionCertaintyLabel())
                                ->color(fn (?string $state): string => match ($state) {
                                    CashbackOrder::CERTAINTY_CONFIRMED => 'success',
                                    CashbackOrder::CERTAINTY_ESTIMATED => 'warning',
                                    CashbackOrder::CERTAINTY_CONFLICTING => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Lý do chưa đủ căn cứ',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('commission_certainty_reason')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->commissionCertaintyReasonLabel() ?? '—')
                                ->placeholder('—')
                                ->columnSpanFull(),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Xác nhận hoa hồng lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('commission_confirmed_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('Chưa xác nhận'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đối soát kiểm tra gần nhất',
                            make: static fn (string $label): TextEntry => TextEntry::make('last_reconciled_checked_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('Chưa kiểm tra'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng ròng',
                            make: static fn (string $label): TextEntry => TextEntry::make('net_commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Tỷ lệ hoàn đã khóa',
                            make: static fn (string $label): TextEntry => TextEntry::make('cashback_rate_percent')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => "{$state}%")
                                ->badge()
                                ->color('primary'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tiền hoàn cho thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('cashback_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->color('success')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Còn lại sau hoàn và Boost',
                            make: static fn (string $label): TextEntry => TextEntry::make('retained_after_cashback')
                                ->label($label)
                                ->state(fn (CashbackOrder $record): int => $record->net_commission_vnd - $record->cashback_amount_vnd - $record->boost_amount_vnd)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->helperText('Chưa trừ hoa hồng giới thiệu và các chi phí khác.'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thưởng tăng hoàn tiền (Boost)',
                            make: static fn (string $label): TextEntry => TextEntry::make('boost_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => number_format((int) ($state ?? 0), 0, ',', '.').'đ')
                                ->color(fn (?int $state): ?string => ((int) ($state ?? 0)) > 0 ? 'info' : null),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Nguồn thưởng Boost',
                            make: static fn (string $label): TextEntry => TextEntry::make('boost_source')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state, CashbackOrder $record): string => $record->boostSourceLabel() ?? 'Không áp dụng')
                                ->placeholder('Không áp dụng')
                                ->color(fn (?string $state, CashbackOrder $record): string => $record->boostSourceLabel() !== null ? 'info' : 'gray'),
                        ),
                        Node::entry(
                            kind: 'icon',
                            label: 'Áp dụng trần biên LN (Guardrail)',
                            make: static fn (string $label): IconEntry => IconEntry::make('margin_guardrail_applied')
                                ->label($label)
                                ->boolean()
                                ->trueColor('warning')
                                ->falseColor('gray'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đã mở khóa sang ví Khả dụng',
                            make: static fn (string $label): TextEntry => TextEntry::make('unlocked_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->weight('bold'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('referralCommission.status')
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
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('referralCommission.commission_vnd')
                                ->label('Hoa hồng giới thiệu (CTV)')
                                ->visible(fn (CashbackOrder $record): bool => self::resolveReferralCommission($record) !== null)
                                ->formatStateUsing(fn (?int $state, CashbackOrder $record): string => self::formatReferralCommissionDetail(self::resolveReferralCommission($record))),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Mốc thời gian đơn hàng & đồng bộ',
                    description: null,
                    columns: $three,
                    defaultCollapsed: true,
                    configureReady: static fn (Section $section): Section => $section->collapsible()->collapsed(),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm bấm link',
                            make: static fn (string $label): TextEntry => TextEntry::make('clicked_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm đặt hàng',
                            make: static fn (string $label): TextEntry => TextEntry::make('ordered_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm Shopee hoàn thành',
                            make: static fn (string $label): TextEntry => TextEntry::make('completed_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('Chưa hoàn thành'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm mở khóa ví',
                            make: static fn (string $label): TextEntry => TextEntry::make('unlocked_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('Chưa mở khóa'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đồng bộ gần nhất',
                            make: static fn (string $label): TextEntry => TextEntry::make('last_synced_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s', 'Asia/Ho_Chi_Minh')
                                ->placeholder('—'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Lịch sử trạng thái & biến động hoa hồng',
                    description: 'Nhật ký tự động ghi nhận từng lần đồng bộ, đổi trạng thái đơn/sản phẩm, biến động hoa hồng (gộp/MCN/ròng), thưởng Boost và mở khóa ví.',
                    columns: Tracks::fixed(1),
                    children: [
                        Node::entry(
                            kind: 'panel',
                            label: null,
                            span: $full,
                            make: static fn (?string $label): ViewEntry => ViewEntry::make('events_timeline')
                                ->hiddenLabel()
                                ->view('filament.partials.cashback-order-timeline')
                                ->viewData(fn (CashbackOrder $record): array => ['events' => self::loadTimelineEvents($record)])
                                ->columnSpanFull(),
                        ),
                    ],
                ),
            ],
        );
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
                'item_image_url' => $images[(int) $item->getKey()] ?? null,
                'item_id' => $item->item_id,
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
                'has_clawback' => $item->has_clawback,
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

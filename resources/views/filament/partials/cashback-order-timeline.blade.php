@php
    use App\Filament\Resources\ImportBatches\ImportBatchResource;
    use App\Models\CashbackOrder;
    use App\Models\CashbackOrderEvent;

    /** @var \Illuminate\Support\Collection<int, CashbackOrderEvent> $timelineEvents */
    $timelineEvents = $events ?? collect();
@endphp

@if ($timelineEvents->isEmpty())
    <div class="admin-empty-state">
        <div class="admin-empty-state__icon" aria-hidden="true">
            <x-filament::icon icon="heroicon-o-clock" class="h-6 w-6" />
        </div>
        <div class="admin-empty-state__title">Chưa có lịch sử biến động</div>
        <p class="admin-empty-state__desc">
            Nhật ký sự kiện tự động ghi nhận mỗi lần đồng bộ đơn, thay đổi trạng thái, cập nhật hoa hồng hoặc mở khóa ví.
        </p>
    </div>
@else
    <ol class="admin-order-timeline" aria-label="Lịch sử trạng thái và biến động hoa hồng">
        @foreach ($timelineEvents as $event)
            @php
                $tone = match ($event->event_type) {
                    CashbackOrderEvent::TYPE_UNLOCKED => 'success',
                    CashbackOrderEvent::TYPE_CLAWBACK, CashbackOrderEvent::TYPE_CANCELLED => 'danger',
                    CashbackOrderEvent::TYPE_COMMISSION_CHANGED, CashbackOrderEvent::TYPE_BOOST_UPDATED => 'info',
                    CashbackOrderEvent::TYPE_ATTRIBUTION_APPROVED => 'warning',
                    default => CashbackOrder::toneForShopeeStatus($event->to_shopee_status),
                };

                $fromShopee = $event->from_shopee_status !== null ? CashbackOrder::labelForShopeeStatus($event->from_shopee_status) : null;
                $toShopee = $event->to_shopee_status !== null ? CashbackOrder::labelForShopeeStatus($event->to_shopee_status) : null;
                $showShopeeTransition = $toShopee !== null && ($fromShopee !== $toShopee || $event->event_type === CashbackOrderEvent::TYPE_SYNCED);

                $fromItem = CashbackOrder::labelForItemStatus($event->from_item_status);
                $toItem = CashbackOrder::labelForItemStatus($event->to_item_status);
                $showItemTransition = $toItem !== null && ($fromItem !== $toItem || ($event->event_type === CashbackOrderEvent::TYPE_SYNCED && $toItem !== $toShopee));

                $fromPayout = $event->from_payout_status !== null ? CashbackOrder::labelForPayoutStatus($event->from_payout_status) : null;
                $toPayout = $event->to_payout_status !== null ? CashbackOrder::labelForPayoutStatus($event->to_payout_status) : null;
                $showPayoutTransition = $toPayout !== null && ($fromPayout !== $toPayout || $event->event_type === CashbackOrderEvent::TYPE_SYNCED);

                $delta = (int) $event->cashback_delta_vnd;
                $batchUrl = ($event->import_batch_id !== null && $event->importBatch !== null && ImportBatchResource::canView($event->importBatch))
                    ? ImportBatchResource::getUrl('view', ['record' => $event->import_batch_id])
                    : null;
            @endphp

            <li class="admin-order-timeline__item admin-order-timeline__item--{{ $tone }}">
                <span class="admin-order-timeline__dot" aria-hidden="true"></span>
                <div class="admin-order-timeline__card">
                    <div class="admin-order-timeline__header">
                        <div class="admin-order-timeline__title-wrap">
                            <strong class="admin-order-timeline__title">{{ $event->eventLabel() }}</strong>
                            <span class="admin-sync-pill admin-sync-pill--neutral">{{ $event->sourceLabel() }}</span>
                        </div>
                        <time
                            class="admin-order-timeline__time"
                            @if ($event->occurred_at) datetime="{{ $event->occurred_at->toIso8601String() }}" @endif
                        >
                            {{ $event->occurred_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s') ?? '—' }}
                        </time>
                    </div>

                    @if ($showShopeeTransition || $showItemTransition || $showPayoutTransition)
                        <div class="admin-order-timeline__transitions">
                            @if ($showShopeeTransition)
                                <span class="admin-order-timeline__chip">
                                    <span>Shopee:</span>
                                    @if ($fromShopee !== null && $fromShopee !== $toShopee)
                                        <span>{{ $fromShopee }}</span>
                                        <span aria-hidden="true">→</span>
                                    @endif
                                    <strong>{{ $toShopee }}</strong>
                                </span>
                            @endif

                            @if ($showItemTransition)
                                <span class="admin-order-timeline__chip">
                                    <span>Sản phẩm:</span>
                                    @if ($fromItem !== null && $fromItem !== $toItem)
                                        <span>{{ $fromItem }}</span>
                                        <span aria-hidden="true">→</span>
                                    @endif
                                    <strong>{{ $toItem }}</strong>
                                </span>
                            @endif

                            @if ($showPayoutTransition)
                                <span class="admin-order-timeline__chip">
                                    <span>Hoàn tiền:</span>
                                    @if ($fromPayout !== null && $fromPayout !== $toPayout)
                                        <span>{{ $fromPayout }}</span>
                                        <span aria-hidden="true">→</span>
                                    @endif
                                    <strong>{{ $toPayout }}</strong>
                                </span>
                            @endif
                        </div>
                    @endif

                    <dl class="admin-order-timeline__metrics admin-readonly-pairs">
                        @if ($event->gross_commission_vnd !== null)
                            <div><dt>HH gộp:</dt> <dd><strong>{{ number_format((int) $event->gross_commission_vnd, 0, ',', '.') }}đ</strong></dd></div>
                        @endif
                        @if ($event->mcn_fee_vnd !== null && (int) $event->mcn_fee_vnd > 0)
                            <div><dt>Phí MCN:</dt> <dd><strong>{{ number_format((int) $event->mcn_fee_vnd, 0, ',', '.') }}đ</strong></dd></div>
                        @endif
                        @if ($event->net_commission_vnd !== null)
                            <div><dt>HH ròng:</dt> <dd><strong>{{ number_format((int) $event->net_commission_vnd, 0, ',', '.') }}đ</strong></dd></div>
                        @endif
                        <div><dt>Tiền hoàn:</dt> <dd><strong>{{ number_format((int) $event->cashback_amount_vnd, 0, ',', '.') }}đ</strong>
                            @if ($delta !== 0)
                                <em class="admin-order-timeline__delta {{ $delta > 0 ? 'is-pos' : 'is-neg' }}">
                                    ({{ ($delta > 0 ? '+' : '') . number_format($delta, 0, ',', '.') }}đ)
                                </em>
                            @endif
                        </dd></div>
                        @if ((int) $event->boost_amount_vnd > 0)
                            <div><dt>Thưởng Boost:</dt> <dd><strong>{{ number_format((int) $event->boost_amount_vnd, 0, ',', '.') }}đ</strong></dd></div>
                        @endif
                        @if ((int) $event->unlocked_amount_vnd > 0)
                            <div><dt>Đã mở khóa:</dt> <dd><strong>{{ number_format((int) $event->unlocked_amount_vnd, 0, ',', '.') }}đ</strong></dd></div>
                        @endif
                    </dl>

                    @if (filled($event->note) || $event->actor !== null || $event->import_batch_id !== null)
                        <div class="admin-order-timeline__footer">
                            @if (filled($event->note))
                                <p class="admin-order-timeline__note">{{ $event->note }}</p>
                            @endif
                            <div class="admin-order-timeline__meta">
                                @if ($event->actor !== null)
                                    <span>Thực hiện: <strong>{{ $event->actor->name }}</strong></span>
                                @endif
                                @if ($event->import_batch_id !== null)
                                    @if ($batchUrl !== null)
                                        <a href="{{ $batchUrl }}" wire:navigate class="alt-link">
                                            Đợt Import #{{ $event->import_batch_id }}
                                        </a>
                                    @else
                                        <span>Đợt Import #{{ $event->import_batch_id }}</span>
                                    @endif
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
@endif

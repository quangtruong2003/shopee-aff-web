@php
    $money = fn($value) => number_format((int) $value, 0, ',', '.').'đ';
@endphp
<div class="order-detail-content">
    <div class="order-detail-id"><div><p class="field-hint">Mã đơn hàng</p><strong>#{{ $orderId }}</strong></div><button class="btn btn-secondary btn-icon" type="button" data-copy-text="{{ $orderId }}" aria-label="Sao chép mã đơn {{ $orderId }}"><x-ui-icon name="copy" data-copy-icon /><x-ui-icon name="check" data-copied-icon /></button></div>
    <p class="field-hint">{{ $items->count() }} sản phẩm · Tổng hợp toàn bộ đơn</p>
    @foreach($items as $item)
        @php
            $hasClawback = $item->has_clawback || $item->payout_status === 'clawback' || $item->deducted_total !== null;
            $hasLedgerMismatch = ($item->credited_total === null && $item->unlocked_amount_vnd !== 0) || ($item->credited_total !== null && $item->credited_total !== $item->unlocked_amount_vnd);
            $showExpandedLedger = $hasClawback || $hasLedgerMismatch;
            $shopeeStatusLabel = filled($item->shopee_status) ? $item->shopeeStatusLabel() : null;
            $itemStatusLabel = $item->itemStatusLabel();
            $showDistinctItemStatus = $itemStatusLabel !== null
                && ($shopeeStatusLabel === null || mb_strtolower($itemStatusLabel) !== mb_strtolower($shopeeStatusLabel));
            $boostAmount = max(0, (int) ($item->boost_amount_vnd ?? 0));
            $boostSourceLabel = $item->boostSourceLabel();
            $quantity = max(1, (int) ($item->quantity ?? 1));
            $showInvalidReason = filled($item->invalid_reason)
                && (in_array($item->payout_status, ['cancelled', 'clawback'], true) || in_array($item->shopeeStatusCode(), ['cancelled', 'invalid'], true));
            $buyerEvents = is_array($item->buyer_events ?? null) ? $item->buyer_events : [];
            $itemName = trim((string) ($item->item_name ?? '')) ?: ($item->item_id ? 'Sản phẩm #'.$item->item_id : 'Sản phẩm');
            $displayImage = $item->display_image_url ?? null;
            $certaintyReason = $item->commissionCertaintyReasonLabel();
        @endphp
        <section class="order-detail-item">
            <div class="order-detail-item-head">
                <div class="order-detail-thumb">
                    @if($displayImage)
                        <img src="{{ $displayImage }}" alt="{{ $itemName }}" width="64" height="64" loading="lazy" decoding="async" data-image-fallback>
                    @endif
                    <span class="order-thumb-placeholder" data-image-placeholder @if($displayImage) hidden @endif aria-hidden="true"><x-ui-icon name="box" /></span>
                </div>
                <div class="order-detail-item-title">
                    <div class="order-detail-badges">
                        <span class="order-status" data-status="{{ $item->payout_status }}">{{ $item->buyerPayoutLabel() }}</span>
                        @if($shopeeStatusLabel)
                            <span class="order-shopee-tag" data-shopee-status="{{ $item->shopeeStatusCode() }}" data-shopee-tone="{{ $item->shopeeStatusTone() }}">Sàn: {{ $shopeeStatusLabel }}</span>
                        @endif
                        @if($showDistinctItemStatus)
                            <span class="order-item-status-tag">Sản phẩm: {{ $itemStatusLabel }}</span>
                        @endif
                    </div>
                    <h3>{{ $itemName }}</h3>
                </div>
            </div>
            @if($certaintyReason !== null && in_array($item->payout_status, ['pending', 'ready'], true))
                <div class="order-certainty-note" role="note">
                    <x-ui-icon name="clock" />
                    <div><strong>{{ $item->commissionCertaintyLabel() }}</strong><p>{{ $certaintyReason }}</p></div>
                </div>
            @endif
            @if($showInvalidReason)
                <div class="order-invalid-reason" role="note">
                    <x-ui-icon name="alert" />
                    <div><strong>Lý do từ sàn đối tác</strong><p>{{ $item->invalid_reason }}</p></div>
                </div>
            @endif
            <dl class="order-detail-values">
                @if($shopeeStatusLabel)<div><dt>Trạng thái Shopee</dt><dd>{{ $shopeeStatusLabel }}</dd></div>@endif
                @if($showDistinctItemStatus)<div><dt>Trạng thái sản phẩm</dt><dd>{{ $itemStatusLabel }}</dd></div>@endif
                <div><dt>Số lượng</dt><dd>{{ $quantity }}</dd></div>
                <div><dt>Giá trị sản phẩm</dt><dd>{{ $money($item->order_amount_vnd) }}</dd></div>
                <div><dt>Tiền hoàn hiện tại</dt><dd class="{{ $item->payout_status === 'cancelled' ? 'order-cancelled-amount' : '' }}">{{ $money($item->cashback_amount_vnd) }}</dd></div>
                @if($boostAmount > 0)
                    <div>
                        <dt>Thưởng tăng hoàn tiền</dt>
                        <dd class="order-expected num-tabular">+{{ $money($boostAmount) }}@if($boostSourceLabel) <span class="order-boost-source">({{ $boostSourceLabel }})</span>@endif</dd>
                    </div>
                @endif
                @if($item->remaining > 0 || in_array($item->payout_status,['pending','ready'],true))
                    <div>
                        <dt>{{ $item->payout_status === 'pending' ? 'Dự kiến còn chờ' : ($item->payout_status === 'ready' ? 'Chờ xác nhận hoa hồng' : 'Còn chờ cộng') }}</dt>
                        <dd class="order-expected">{{ $money($item->remaining) }}</dd>
                    </div>
                @endif
                <div><dt>Đã cộng vào ví</dt><dd class="order-positive">{{ $money($item->unlocked_amount_vnd) }}</dd></div>
                @if($showExpandedLedger)
                    @if($item->credited_total === null && $item->unlocked_amount_vnd !== 0)<div><dt>Đối chiếu sổ ví</dt><dd>Chưa có dữ liệu bút toán</dd></div>@endif
                    @if($item->credited_total !== null)<div><dt>Tổng đã cộng theo sổ ví</dt><dd>{{ $money($item->credited_total) }}</dd></div>@endif
                    @if($hasClawback)<div><dt>Đã thu hồi theo sổ ví</dt><dd class="order-negative">{{ $item->deducted_total !== null ? '−'.$money($item->deducted_total) : 'Chưa có dữ liệu sổ ví' }}</dd></div>@endif
                @endif
            </dl>
            <dl class="order-detail-values order-detail-times">
                @if($item->clicked_at)<div><dt>Nhấn link lúc</dt><dd><time datetime="{{ $item->clicked_at->toIso8601String() }}">{{ $item->clicked_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time></dd></div>@endif
                <div><dt>Ngày đặt</dt><dd>@if($item->ordered_at)<time datetime="{{ $item->ordered_at->toIso8601String() }}">{{ $item->ordered_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time>@else Chưa rõ @endif</dd></div>
                @if($item->completed_at)<div><dt>Hoàn thành trên sàn đối tác</dt><dd><time datetime="{{ $item->completed_at->toIso8601String() }}">{{ $item->completed_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time></dd></div>@endif
                @if($item->unlocked_at)<div><dt>Cộng vào ví lúc</dt><dd><time datetime="{{ $item->unlocked_at->toIso8601String() }}">{{ $item->unlocked_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time></dd></div>@endif
                @if($item->last_synced_at)<div><dt>Đồng bộ gần nhất</dt><dd><time datetime="{{ $item->last_synced_at->toIso8601String() }}">{{ $item->last_synced_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time></dd></div>@endif
            </dl>
            @if(! $showExpandedLedger && $item->credited_total !== null)
                <details class="order-detail-reconcile">
                    <summary>Đối chiếu sổ giao dịch ví</summary>
                    <dl class="order-detail-values">
                        <div><dt>Tổng đã cộng theo sổ ví</dt><dd>{{ $money($item->credited_total) }}</dd></div>
                    </dl>
                </details>
            @endif
            @if(in_array($item->payout_status,['pending','ready','unlocked'],true))
                @php
                    $step = array_search($item->payout_status, ['pending', 'ready', 'unlocked'], true);
                @endphp
                <h4>Tiến độ hoàn tiền</h4><ol class="order-timeline">@foreach(['Đã ghi nhận đơn hàng','Sàn xác nhận','Đã cộng tiền vào ví'] as $index=>$label)<li data-stage="{{ $index <= $step ? 'done' : ($index === $step+1 ? 'current' : 'waiting') }}" @if($index === $step+1) aria-current="step" @endif><span class="order-timeline-dot"><x-ui-icon :name="$index <= $step ? 'check' : 'clock'" /></span><div><strong>{{ $label }}</strong><p class="field-hint">{{ $index <= $step ? 'Hoàn thành' : ($index === $step+1 ? 'Đang chờ xử lý' : 'Chưa hoàn thành') }}@if($index === 2 && $step === 2 && $item->unlocked_at) · {{ $item->unlocked_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}@endif</p></div></li>@endforeach</ol>
            @elseif($item->payout_status === 'cancelled')<p class="field-hint">Đơn đã hủy hoặc không đủ điều kiện hoàn tiền.</p>@elseif($item->payout_status === 'clawback')<p class="field-hint">Sàn đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.</p>@endif
            @if(! empty($buyerEvents))
                <div class="order-event-history" data-order-events>
                    <h4>Lịch sử cập nhật đơn &amp; tiền hoàn</h4>
                    <ol class="order-event-list">
                        @foreach($buyerEvents as $event)
                            @php
                                $eventAt = ! empty($event['occurred_at'])
                                    ? \Illuminate\Support\Carbon::parse($event['occurred_at'])->timezone('Asia/Ho_Chi_Minh')
                                    : null;
                                $eventTone = match ($event['event_type'] ?? '') {
                                    'unlocked', 'attribution_approved' => 'success',
                                    'cancelled', 'clawback' => 'danger',
                                    'boost_updated' => 'info',
                                    default => 'neutral',
                                };
                                $shopeeTransition = null;
                                if (! empty($event['to_shopee_status_label'])) {
                                    $shopeeTransition = ! empty($event['from_shopee_status_label']) && $event['from_shopee_status_label'] !== $event['to_shopee_status_label']
                                        ? $event['from_shopee_status_label'].' → '.$event['to_shopee_status_label']
                                        : $event['to_shopee_status_label'];
                                }
                                $itemTransition = null;
                                if (! empty($event['to_item_status_label']) && $event['to_item_status_label'] !== ($event['to_shopee_status_label'] ?? null)) {
                                    $itemTransition = ! empty($event['from_item_status_label']) && $event['from_item_status_label'] !== $event['to_item_status_label']
                                        ? $event['from_item_status_label'].' → '.$event['to_item_status_label']
                                        : $event['to_item_status_label'];
                                }
                                $payoutTransition = null;
                                if (! empty($event['to_payout_status_label']) && ! empty($event['from_payout_status_label']) && $event['from_payout_status_label'] !== $event['to_payout_status_label']) {
                                    $payoutTransition = $event['from_payout_status_label'].' → '.$event['to_payout_status_label'];
                                }
                                $delta = (int) ($event['cashback_delta_vnd'] ?? 0);
                            @endphp
                            <li class="order-event-row" data-event-tone="{{ $eventTone }}">
                                <span class="order-event-dot" aria-hidden="true"></span>
                                <div class="order-event-body">
                                    <div class="order-event-head">
                                        <strong>{{ $event['label'] ?? 'Cập nhật đơn hàng' }}</strong>
                                        @if($eventAt)
                                            <time datetime="{{ $eventAt->toIso8601String() }}">{{ $eventAt->format('H:i · d/m/Y') }}</time>
                                        @endif
                                    </div>
                                    @if($shopeeTransition || $itemTransition || $payoutTransition)
                                        <p class="order-event-meta">
                                            @if($shopeeTransition)<span>Sàn: {{ $shopeeTransition }}</span>@endif
                                            @if($itemTransition)<span>Sản phẩm: {{ $itemTransition }}</span>@endif
                                            @if($payoutTransition)<span>Hoàn tiền: {{ $payoutTransition }}</span>@endif
                                        </p>
                                    @endif
                                    @if($delta !== 0 || ($event['event_type'] ?? '') === 'unlocked' || (($event['event_type'] ?? '') === 'boost_updated' && (int) ($event['boost_amount_vnd'] ?? 0) > 0))
                                        <p class="order-event-amount num-tabular">
                                            @if($delta !== 0)
                                                <span class="{{ $delta > 0 ? 'order-positive' : 'order-negative' }}">{{ $delta > 0 ? '+' : '−' }}{{ $money(abs($delta)) }}</span>
                                                <span>· Tiền hoàn: {{ $money((int) ($event['cashback_amount_vnd'] ?? 0)) }}</span>
                                            @elseif(($event['event_type'] ?? '') === 'unlocked')
                                                <span class="order-positive">Đã cộng ví: {{ $money((int) ($event['unlocked_amount_vnd'] ?? 0)) }}</span>
                                            @elseif(($event['event_type'] ?? '') === 'boost_updated')
                                                <span class="order-expected">Thưởng tăng hoàn tiền: +{{ $money((int) ($event['boost_amount_vnd'] ?? 0)) }}</span>
                                            @endif
                                        </p>
                                    @endif
                                    @if(! empty($event['note']))
                                        <p class="field-hint">{{ $event['note'] }}</p>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif
        </section>
    @endforeach
    <div class="inline-actions"><a href="{{ route('wallet.index', ['q' => $orderId]) }}" class="btn btn-secondary">Xem giao dịch trong ví <x-ui-icon name="arrow" /></a>@if($supportUrl)<a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="text-link">Liên hệ hỗ trợ</a>@else<a href="{{ route('seo.contact') }}" class="text-link">Liên hệ hỗ trợ</a>@endif</div>
</div>

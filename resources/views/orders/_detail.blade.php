@php
    $money = fn($value) => number_format($value, 0, ',', '.').'đ';
@endphp
<div class="order-detail-content">
    <div class="order-detail-id"><div><p class="field-hint">Mã đơn hàng</p><strong>#{{ $orderId }}</strong></div><button class="btn btn-secondary btn-icon" type="button" data-copy-text="{{ $orderId }}" aria-label="Sao chép mã đơn {{ $orderId }}"><x-ui-icon name="copy" data-copy-icon /><x-ui-icon name="check" data-copied-icon /></button></div>
    <p class="field-hint">{{ $items->count() }} sản phẩm · Tổng hợp toàn bộ đơn</p>
    @foreach($items as $item)
        @php
            $hasClawback = $item->has_clawback || $item->payout_status === 'clawback' || $item->deducted_total !== null;
            $hasLedgerMismatch = ($item->credited_total === null && $item->unlocked_amount_vnd !== 0) || ($item->credited_total !== null && $item->credited_total !== $item->unlocked_amount_vnd);
            $showExpandedLedger = $hasClawback || $hasLedgerMismatch;
            $boostAmount = (int) ($item->boost_amount_vnd ?? 0);
            $boostSourceLabel = match ($item->boost_source ?? null) {
                'vip' => 'Gói VIP',
                'flash' => 'Ưu đãi Flash',
                'ticket' => 'Vé tăng hoàn tiền',
                default => null,
            };
        @endphp
        <section class="order-detail-item">
            <span class="order-status" data-status="{{ $item->payout_status }}">{{ $tabs[$item->payout_status] ?? 'Chưa xác định' }}</span>
            <h3>{{ $item->item_name ?: 'Sản phẩm Shopee #'.$item->item_id }}</h3>
            <dl class="order-detail-values">
                <div><dt>Ngày đặt</dt><dd>{{ $item->ordered_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') ?? 'Chưa rõ' }}</dd></div>
                <div><dt>Giá trị sản phẩm</dt><dd>{{ $money($item->order_amount_vnd) }}</dd></div>
                <div><dt>Tiền hoàn hiện tại</dt><dd class="{{ $item->payout_status === 'cancelled' ? 'order-cancelled-amount' : '' }}">{{ $money($item->cashback_amount_vnd) }}</dd></div>
                @if($boostAmount > 0)<div><dt>Thưởng cộng thêm</dt><dd class="order-positive num-tabular">+{{ $money($boostAmount) }}@if($boostSourceLabel) · {{ $boostSourceLabel }}@endif</dd></div>@endif
                @if($item->remaining > 0 || in_array($item->payout_status,['pending','ready'],true))<div><dt>{{ $item->payout_status === 'pending' ? 'Dự kiến còn chờ' : 'Còn chờ cộng' }}</dt><dd class="order-expected">{{ $money($item->remaining) }}</dd></div>@endif
                <div><dt>Đã cộng vào ví</dt><dd class="order-positive">{{ $money($item->unlocked_amount_vnd) }}</dd></div>
                @if($showExpandedLedger)
                    @if($item->credited_total === null && $item->unlocked_amount_vnd !== 0)<div><dt>Đối chiếu sổ ví</dt><dd>Chưa có dữ liệu bút toán</dd></div>@endif
                    @if($item->credited_total !== null)<div><dt>Tổng đã cộng theo sổ ví</dt><dd>{{ $money($item->credited_total) }}</dd></div>@endif
                    @if($hasClawback)<div><dt>Đã thu hồi theo sổ ví</dt><dd class="order-negative">{{ $item->deducted_total !== null ? '−'.$money($item->deducted_total) : 'Chưa có dữ liệu sổ ví' }}</dd></div>@endif
                @endif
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
                @php($step = array_search($item->payout_status,['pending','ready','unlocked'],true))
                <h4>Tiến độ hoàn tiền</h4><ol class="order-timeline">@foreach(['Đã ghi nhận đơn hàng','Shopee xác nhận','Đã cộng tiền vào ví'] as $index=>$label)<li data-stage="{{ $index <= $step ? 'done' : ($index === $step+1 ? 'current' : 'waiting') }}" @if($index === $step+1) aria-current="step" @endif><span class="order-timeline-dot"><x-ui-icon :name="$index <= $step ? 'check' : 'clock'" /></span><div><strong>{{ $label }}</strong><p class="field-hint">{{ $index <= $step ? 'Hoàn thành' : ($index === $step+1 ? 'Đang chờ xử lý' : 'Chưa hoàn thành') }}@if($index === 2 && $step === 2 && $item->unlocked_at) · {{ $item->unlocked_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}@endif</p></div></li>@endforeach</ol>
            @elseif($item->payout_status === 'cancelled')<p class="field-hint">Đơn đã hủy hoặc không đủ điều kiện hoàn tiền.</p>@elseif($item->payout_status === 'clawback')<p class="field-hint">Shopee đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.</p>@endif
        </section>
    @endforeach
    <div class="inline-actions"><a href="{{ route('wallet.index', ['q' => $orderId]) }}" class="btn btn-secondary">Xem giao dịch trong ví <x-ui-icon name="arrow" /></a>@if($supportUrl)<a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="text-link">Liên hệ hỗ trợ</a>@else<a href="{{ route('seo.contact') }}" class="text-link">Liên hệ hỗ trợ</a>@endif</div>
</div>

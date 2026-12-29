@php
    $money = fn($v) => number_format($v, 0, ',', '.').'đ';
    $ref = $references[$transaction->id] ?? null;
    $isOrderRef = $ref && $transaction->reference_type === (new \App\Models\CashbackOrder)->getMorphClass();
@endphp
<div class="wallet-detail-content order-detail-content" data-detail-heading="Chi tiết giao dịch">
    <div>
        <h3 class="section-title">{{ $transaction->typeLabel() }}</h3>
        @if($isOrderRef)
            <p class="field-hint">Đơn hàng <a href="{{ route('orders.show', ['order_id' => $ref]) }}" class="text-link">#{{ $ref }}</a></p>
        @else
            <p class="field-hint">{{ $ref ?? 'Giao dịch ví' }}</p>
        @endif
    </div>
    @if($reason !== null)<p class="field-hint">Lý do giao dịch: {{ $reason }}</p>@endif
    @if($entries->count()===2)<p class="field-hint">Chuyển nội bộ từ chờ duyệt sang khả dụng. Hai bút toán thuộc cùng một lần chuyển.</p>@endif
    @foreach($entries as $entry)<section class="order-detail-item"><h3>{{ $entry->balance_bucket==='available'?'Ví khả dụng':'Ví chờ duyệt' }}</h3><dl class="order-detail-values"><div><dt>Số tiền</dt><dd class="num-tabular {{ $entry->amount_vnd>0?'order-positive':'order-negative' }}">{{ $entry->amount_vnd>0?'+':'' }}{{ $money($entry->amount_vnd) }}</dd></div><div><dt>Số dư trước</dt><dd class="num-tabular">{{ $money($entry->balance_before) }}</dd></div><div><dt>Số dư sau</dt><dd class="num-tabular">{{ $money($entry->balance_after) }}</dd></div><div><dt>Thời gian</dt><dd class="num-tabular">{{ $entry->created_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i:s · d/m/Y') }}</dd></div></dl></section>@endforeach
</div>

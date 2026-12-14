@php($money = fn($v)=>number_format($v,0,',','.').'đ')
<div class="wallet-detail-content order-detail-content">
    <div><h3 class="section-title">{{ $transaction->typeLabel() }}</h3><p class="field-hint">{{ $references[$transaction->id] ?? 'Giao dịch ví' }}</p></div>
    @if($reason !== null)<p class="field-hint">Lý do giao dịch: {{ $reason }}</p>@endif
    @if($entries->count()===2)<p class="field-hint">Chuyển nội bộ từ chờ duyệt sang khả dụng. Hai bút toán thuộc cùng một lần chuyển.</p>@endif
    @foreach($entries as $entry)<section class="order-detail-item"><h3>{{ $entry->balance_bucket==='available'?'Ví khả dụng':'Ví chờ duyệt' }} · u{{ $entry->user_id }}</h3><dl class="order-detail-values"><div><dt>Số tiền</dt><dd class="{{ $entry->amount_vnd>0?'order-positive':'order-negative' }}">{{ $entry->amount_vnd>0?'+':'' }}{{ $money($entry->amount_vnd) }}</dd></div><div><dt>Số dư trước</dt><dd>{{ $money($entry->balance_before) }}</dd></div><div><dt>Số dư sau</dt><dd>{{ $money($entry->balance_after) }}</dd></div><div><dt>Thời gian</dt><dd>{{ $entry->created_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i:s · d/m/Y') }}</dd></div></dl></section>@endforeach
</div>

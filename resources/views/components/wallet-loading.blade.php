@props(['variant'=>'ledger'])
<div {{ $attributes->class('finance-table finance-loading') }} aria-hidden="true">
    <div class="finance-table-head"><span>{{ $variant==='ledger'?'Giao dịch':'Mã lệnh / Ngân hàng' }}</span><span>{{ $variant==='ledger'?'Loại số dư':'Trạng thái' }}</span><span>Thời gian</span><span>Số tiền</span><span></span></div>
    @for($i=0;$i<4;$i++)<div class="finance-table-row"><div class="finance-row-main"><div class="shimmer order-skel-line w-32"></div><div class="shimmer-soft order-skel-line w-20"></div></div><div class="finance-row-kind"><div class="shimmer-soft order-skel-line w-20"></div></div><div class="finance-row-date"><div class="shimmer-soft order-skel-line w-20"></div></div><div class="finance-row-amount"><div class="shimmer order-skel-line w-20"></div><div class="shimmer-soft order-skel-line w-16"></div></div><div class="finance-row-action">Chi tiết</div></div>@endfor
</div>

@props(['summary' => null])
<section class="order-summary" aria-label="Tổng quan toàn bộ lịch sử">
    <div class="order-summary-head"><h2>Tổng quan toàn bộ lịch sử</h2><a href="{{ route('wallet.index') }}" class="text-link">Ví tiền <x-ui-icon name="arrow" /></a></div>
    <dl class="order-summary-grid">
        @foreach(['orders'=>'Tổng đơn ghi nhận','pending'=>'Dự kiến','ready'=>'Chờ xác nhận hoa hồng','net'=>'Đã cộng ví ròng'] as $key=>$label)
            <div><dt>{{ $label }}</dt><dd class="order-summary-value num-tabular {{ $key === 'net' ? (($summary['net'] ?? 0) < 0 ? 'order-negative' : 'order-positive') : '' }}">@if($summary === null)<span class="shimmer page-skel-amount"></span>@else{{ number_format($summary[$key],0,',','.') }}{{ $key === 'orders' ? '' : 'đ' }}@endif</dd><dd class="order-summary-note">@if($key === 'orders')@if($summary !== null){{ number_format($summary['items'],0,',','.') }} sản phẩm @else <span class="shimmer-soft page-skel-count"></span> sản phẩm @endif @elseif($key === 'net')Theo sổ ví, không phải số dư @elseif($key === 'pending')Chưa thể rút · đơn chưa hoàn thành @else Chưa thể rút · chờ xác nhận hoa hồng @endif</dd></div>
        @endforeach
    </dl>
    @if($summary !== null && ($summary['ledger_mismatch'] ?? false))<p class="order-filter-note mt-3">Một số bản ghi chưa khớp với sổ giao dịch ví. Tổng đã cộng ròng chỉ tính theo bút toán có dữ liệu.</p>@endif
</section>

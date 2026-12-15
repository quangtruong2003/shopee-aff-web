@php
    $url = fn (array $overrides = []) => route('orders.index', array_filter(array_replace($filters, $overrides), fn ($value, $key) => $value !== null && $value !== '' && ! (in_array($key, ['status','range'], true) && $value === 'all') && ! ($key === 'sort' && $value === 'new'), ARRAY_FILTER_USE_BOTH));
@endphp
<div class="order-history-content">
    <div class="order-reconcile">
        <p class="sp-reconcile-time"><x-ui-icon name="clock" /><span>@if($lastReconciledAt)Cập nhật đối soát lúc <time datetime="{{ $lastReconciledAt->toIso8601String() }}">{{ $lastReconciledAt->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time>@else Đang chờ báo cáo đối soát từ Shopee @endif</span></p>
        <button type="button" class="btn btn-ghost" data-order-refresh><x-ui-icon name="refresh" /> Làm mới</button>
    </div>
    <x-order-summary :summary="$summary" />
    <div class="order-workspace">
        <nav data-ajax-tabs class="stone-tabs order-tabs" aria-label="Lọc trạng thái đơn hàng">
            @foreach($tabs as $key => $label)
                <a href="{{ $url(['status'=>$key]) }}" data-ajax-link data-ajax-target="orders" data-order-tab="{{ $key }}" data-active="{{ $activeStatus === $key ? 'true' : 'false' }}" @if($activeStatus === $key) aria-current="page" @endif>{{ $label }} <span class="order-tab-count">{{ $counts[$key] ?? 0 }}</span></a>
            @endforeach
        </nav>
        <x-order-filters :filters="$filters" />
        <div class="order-list-meta"><p>{{ number_format($orders->total(),0,',','.') }} đơn phù hợp</p><div class="inline-actions">@if($filters['q'] || $filters['status'] !== 'all' || $filters['range'] !== 'all' || $filters['sort'] !== 'new')<a data-ajax-link data-ajax-target="orders" href="{{ route('orders.index') }}" class="text-link">Xóa bộ lọc</a>@endif @if($orders->total() > 0)<a href="{{ route('orders.export', array_filter($filters, fn($v) => $v !== null && $v !== '')) }}" class="btn btn-ghost" data-no-progress>Xuất CSV <x-ui-icon name="external" /></a>@endif</div></div>
        <p class="order-filter-note">Bộ lọc chọn đơn có sản phẩm phù hợp; số tiền và chi tiết tính trên toàn bộ đơn. Một đơn có thể thuộc nhiều trạng thái.</p>
        <div data-ajax-stage class="sp-orders-stage"><div data-order-results>@include('orders._list')</div><x-order-loading data-ajax-skeleton hidden /></div>
    </div>
</div>

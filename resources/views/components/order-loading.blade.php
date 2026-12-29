<div {{ $attributes->class('order-table-wrap order-loading') }} aria-hidden="true">
    <div class="order-table-head"><span>Đơn hàng / Sản phẩm</span><span>Ngày đặt</span><span>Giá trị đơn</span><span>Trạng thái</span><span>Tiền hoàn</span><span></span></div>
    @for($i=0;$i<3;$i++)
        <div class="order-table-row order-skeleton-row">
            <div class="order-row-identity"><div class="order-row-thumb shimmer"></div><div class="order-identity-text"><div class="shimmer order-skel-line w-24"></div><div class="shimmer-soft order-skel-line w-full"></div></div></div>
            <div class="order-row-date"><div class="shimmer-soft order-skel-line w-20"></div></div>
            <div class="order-row-value"><span class="order-mobile-label">Giá trị đơn</span><div class="shimmer order-skel-line w-20"></div></div>
            <div class="order-row-status"><div class="shimmer-soft order-skel-line w-32"></div><div class="shimmer-soft order-skel-line w-20"></div></div>
            <div class="order-row-cashback"><span class="order-mobile-label">Tiền hoàn</span><div class="shimmer order-skel-line w-20"></div><div class="shimmer-soft order-skel-line w-24"></div></div>
            <div class="order-row-action"><span>Xem chi tiết</span></div>
        </div>
    @endfor
</div>

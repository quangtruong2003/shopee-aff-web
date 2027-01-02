@props(['count' => 6])
<div class="voucher-grid" data-voucher-skeleton aria-hidden="true">
    @for($i=0;$i<$count;$i++)
        <article class="voucher-ticket">
            <div class="voucher-brand-icon">
                <div class="voucher-brand-artwork"><div class="shimmer-soft"></div></div>
                <span class="shimmer-soft page-skel-count"></span>
            </div>
            <div class="voucher-ticket-content">
                <div class="shimmer-soft page-skel-line page-skel-short"></div>
                <div class="shimmer voucher-skeleton-title"></div>
                <div class="shimmer-soft page-skel-line page-skel-short"></div>
                <div class="shimmer-soft voucher-code-skeleton"></div>
                <div class="flex items-center gap-2 pt-1">
                    <div class="shimmer-soft skel-pill h-5 w-[78px]"></div>
                    <div class="shimmer-soft h-[14px] w-[92px]"></div>
                </div>
                <div class="shimmer-soft page-skel-line h-[14px] w-24"></div>
            </div>
            <div class="voucher-ticket-action"><button type="button" class="voucher-copy-btn btn btn-secondary" disabled>Sao chép</button></div>
        </article>
    @endfor
</div>

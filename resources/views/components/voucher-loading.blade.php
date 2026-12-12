@props(['count' => 6])
<div class="voucher-grid" data-voucher-skeleton aria-hidden="true">
    @for($i=0;$i<$count;$i++)
        <article class="voucher-ticket">
            <div class="voucher-ticket-head"><div class="voucher-brand-icon shimmer-soft"></div><div class="voucher-ticket-content"><div class="shimmer-soft page-skel-line page-skel-short"></div><div class="shimmer voucher-skeleton-title"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></div></div>
            <div class="voucher-ticket-action"><div class="voucher-code shimmer-soft"></div><button class="voucher-copy-btn btn btn-primary" disabled>Sao chép</button></div>
            <div class="voucher-ticket-foot"><div class="voucher-validity"><x-ui-icon name="clock" /><span class="shimmer-soft page-skel-time"></span></div></div>
            <div class="voucher-terms"><div class="voucher-terms-summary">Điều kiện sử dụng <x-ui-icon name="chevron" /></div></div>
        </article>
    @endfor
</div>

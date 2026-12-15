@props(['count' => 6])
<div class="voucher-grid" data-voucher-skeleton aria-hidden="true">
    @for($i=0;$i<$count;$i++)
        <article class="voucher-ticket">
            <div class="voucher-brand-icon shimmer-soft"></div>
            <div class="voucher-ticket-content">
                <div class="shimmer voucher-skeleton-title"></div>
                <div class="shimmer-soft page-skel-line page-skel-short"></div>
            </div>
            <div class="voucher-ticket-action"><button type="button" class="voucher-copy-btn btn btn-secondary" disabled>Sao chép</button></div>
        </article>
    @endfor
</div>

@props(['count' => 6])
<div class="voucher-grid" data-voucher-skeleton aria-hidden="true">
    @for($i=0;$i<$count;$i++)
        <article class="voucher-ticket">
            <div class="voucher-brand-icon">
                <div class="voucher-brand-artwork"><div class="shimmer-soft" style="width: 100%; height: 100%; border-radius: var(--radius-control);"></div></div>
                <span class="shimmer-soft page-skel-count"></span>
            </div>
            <div class="voucher-ticket-content">
                <div class="shimmer-soft page-skel-line page-skel-short"></div>
                <div class="shimmer voucher-skeleton-title"></div>
                <div class="shimmer-soft page-skel-line page-skel-short"></div>
                <div class="shimmer-soft voucher-code-skeleton" style="width: 92px; height: 22px; border-radius: var(--radius-control);"></div>
                <div class="flex items-center gap-2 pt-1">
                    <div class="shimmer-soft" style="height: 20px; width: 78px; border-radius: 999px;"></div>
                    <div class="shimmer-soft" style="height: 14px; width: 92px;"></div>
                </div>
                <div class="shimmer-soft page-skel-line" style="width: 96px; height: 14px;"></div>
            </div>
            <div class="voucher-ticket-action"><button type="button" class="voucher-copy-btn btn btn-secondary" disabled>Sao chép</button></div>
        </article>
    @endfor
</div>

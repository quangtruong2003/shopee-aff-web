@props(['variant' => 'products', 'compact' => false])
@php($cardCount = $variant === 'products' ? 10 : 6)
@php($renderCount = $compact ? 1 : $cardCount)
@if ($variant === 'products')
<div data-deals-pending data-skeleton-variant="products" aria-hidden="true">
<div class="sp-grid" @if ($compact) data-deal-skeleton-count="{{ $cardCount }}" @endif>
    @for ($i = 0; $i < $renderCount; $i++)
        <div class="sp-card sp-card--skel">
            <div class="sp-card-media">
                <div class="shimmer skel-media"></div>
            </div>
            <div class="sp-card-body">
                <div class="sp-skel-title">
                    <div class="shimmer h-3 w-[94%]"></div>
                    <div class="shimmer-soft h-3 w-[66%]"></div>
                </div>
                <div class="sp-price shimmer h-[1.35rem] w-[76px]"></div>
                <div class="sp-card-tags"><div class="shimmer-soft skel-r6 h-6 w-24 max-w-full"></div></div>
                <div class="sp-card-meta"><div class="shimmer-soft h-3 w-20 max-w-full"></div></div>
            </div>
            <div class="sp-card-price-row"><span class="sp-card-price-link"><span class="shimmer-soft inline-block h-3 w-[88px]"></span></span></div>
            <div class="sp-card-foot sp-skel-card-foot">
                <button type="button" class="sp-open-btn" disabled>Mở Shopee <x-ui-icon name="external" /></button>
                <button type="button" class="sp-copy-btn" disabled><x-ui-icon name="copy" /></button>
            </div>
        </div>
    @endfor
</div>
</div>
@elseif ($variant === 'campaigns')
<div data-deals-pending data-skeleton-variant="campaigns" aria-hidden="true">
<div class="sp-campaign-grid" @if ($compact) data-deal-skeleton-count="{{ $cardCount }}" @endif>
    @for ($i = 0; $i < $renderCount; $i++)
        <div class="sp-ticket sp-ticket--skel">
            <div class="sp-ticket-stub">
                <div class="sp-ticket-icon-box">
                    <div class="shimmer skel-r8 h-11 w-11"></div>
                </div>
            </div>
            <div class="sp-ticket-body">
                <div class="sp-ticket-top">
                    <div class="shimmer-soft skel-pill h-5 w-[86px]"></div>
                    <div class="shimmer-soft h-3 w-[72px]"></div>
                </div>
                <div class="grid min-h-[2.35rem] content-start gap-1.5">
                    <div class="shimmer h-[13px] w-[94%]"></div>
                    <div class="shimmer-soft h-[13px] w-[68%]"></div>
                </div>
                <div class="sp-ticket-foot">
                    <div class="shimmer-soft h-3 w-[66px]"></div>
                    <div class="sp-ticket-actions">
                        <button type="button" class="sp-ticket-open" disabled>Mở Shopee <x-ui-icon name="external" /></button>
                        <button type="button" class="sp-ticket-copy" disabled><x-ui-icon name="copy" /></button>
                    </div>
                </div>
            </div>
        </div>
    @endfor
</div>
</div>
@else
<div data-deals-pending data-skeleton-variant="shops" aria-hidden="true">
<div class="sp-shop-grid" @if ($compact) data-deal-skeleton-count="{{ $cardCount }}" @endif>
    @for ($i = 0; $i < $renderCount; $i++)
        <div class="sp-shop-card">
            <div class="sp-shop-top">
                <div class="sp-shop-avatar shimmer"></div>
                <div class="grid min-w-0 gap-1.5">
                    <div class="shimmer h-[14px] w-[85%]"></div>
                    <div class="shimmer-soft h-[11px] w-[64%]"></div>
                </div>
            </div>
            <div class="sp-shop-foot">
                <button type="button" class="sp-open-btn sp-open-btn--solid" disabled>Xem sản phẩm shop <x-ui-icon name="arrow" /></button>
                <button type="button" class="sp-open-btn sp-open-btn--standalone" disabled>Mở Shopee <x-ui-icon name="external" /></button>
            </div>
        </div>
    @endfor
</div>
</div>
@endif

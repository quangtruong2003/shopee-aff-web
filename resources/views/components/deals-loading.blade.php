@props(['variant' => 'products', 'compact' => false])
@php($cardCount = $variant === 'products' ? 10 : 6)
@php($renderCount = $compact ? 1 : $cardCount)
@if ($variant === 'products')
<div data-deals-pending data-skeleton-variant="products" aria-hidden="true">
<div class="sp-grid" @if ($compact) data-deal-skeleton-count="{{ $cardCount }}" @endif>
                                @for ($i = 0; $i < $renderCount; $i++)
                                    <div class="sp-card sp-card--skel">
                                        <div class="sp-card-media">
                                            <div class="shimmer" style="width: 100%; height: 100%; border-radius: 0;"></div>

                                        </div>
                                        <div class="sp-card-body">
                                            <div class="sp-skel-title">
                                                <div class="shimmer" style="height: 12px; width: 96%;"></div>
                                                <div class="shimmer-soft" style="height: 12px; width: 68%;"></div>
                                            </div>
                                            <div class="sp-price shimmer" style="height: 1.4rem; width: 68px;"></div>
                                            <div class="sp-card-tags"><div class="shimmer-soft" style="height: 16px; width: 82px; max-width:100%;"></div></div>
                                            <div class="sp-card-meta"><div class="shimmer-soft" style="height: 11px; width: 76px; max-width:100%;"></div></div>
                                        </div>
                                        <div class="sp-card-foot sp-skel-card-foot">
                                            <button type="button" class="sp-open-btn" disabled>Mở trang mua hàng <x-ui-icon name="external" /></button>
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
                                        <div class="shimmer" style="width: 44px; height: 44px; border-radius: 6px;"></div>
                                    </div>

                                </div>
                                <div class="sp-ticket-body">
                                    <div class="sp-ticket-top">
                                        <div class="shimmer-soft" style="height: 18px; width: 86px; border-radius: 2px;"></div>
                                        <div class="shimmer-soft" style="height: 12px; width: 72px;"></div>
                                    </div>
                                    <div class="grid gap-1.5" style="min-height: 2.35rem; align-content: start;">
                                        <div class="shimmer" style="height: 13px; width: 94%;"></div>
                                        <div class="shimmer-soft" style="height: 13px; width: 68%;"></div>
                                    </div>
                                    <div class="sp-ticket-foot">
                                        <div class="shimmer-soft" style="height: 12px; width: 66px;"></div>
                                        <div class="sp-ticket-actions">
                                            <button type="button" class="sp-ticket-open" disabled>Mở trang mua hàng <x-ui-icon name="external" /></button>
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
                                    <div class="sp-shop-avatar shimmer" style="border-radius: 4px; border: 0;"></div>
                                    <div class="grid gap-1.5 min-w-0">
                                        <div class="shimmer" style="height: 14px; width: 85%;"></div>
                                        <div class="shimmer-soft" style="height: 11px; width: 64%;"></div>
                                    </div>

                                </div>
                                <div class="sp-shop-foot">
                                    <button type="button" class="sp-open-btn sp-open-btn--solid" disabled>Xem sản phẩm shop <x-ui-icon name="arrow" /></button>
                                    <button type="button" class="sp-open-btn sp-open-btn--standalone" disabled>Mở trang mua hàng <x-ui-icon name="external" /></button>
                                </div>
                            </div>
                        @endfor
                    </div>
</div>
@endif

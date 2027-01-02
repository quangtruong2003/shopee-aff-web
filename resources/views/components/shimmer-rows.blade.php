@props(['rows' => 4, 'variant' => 'order'])

<div {{ $attributes->class('list-skeleton list-skeleton--'.$variant) }} aria-hidden="true">
    @if ($variant === 'order')
        <div class="sp-order-feed">
            @for ($i = 0; $i < (int) $rows; $i++)
                <div class="sp-order-card sp-order-card--skel">
                    <div class="sp-order-head">
                        <div class="sp-order-id-wrap">
                            <span class="sp-order-brand">Sàn</span>
                            <div class="shimmer-soft h-[14px] w-[108px]"></div>
                            <div class="shimmer-soft h-3 w-[86px]"></div>
                        </div>
                        <div class="shimmer-soft skel-pill h-[22px] w-24"></div>
                    </div>
                    <div class="sp-order-body">
                        <div class="sp-order-thumb"><x-ui-icon name="box" /></div>
                        <div class="sp-order-info grid gap-2">
                            <div class="shimmer h-[15px] w-[86%] max-w-[340px]"></div>
                            <div class="sp-order-pills">
                                <div class="shimmer-soft skel-chip h-[18px] w-[108px]"></div>
                                <div class="shimmer-soft skel-chip h-[18px] w-16"></div>
                            </div>
                        </div>
                        <div class="sp-order-price">
                            <span class="sp-order-price-label">Giá trị đơn</span>
                            <div class="shimmer h-4 w-[78px]"></div>
                        </div>
                    </div>
                    <div class="sp-order-foot">
                        <ol class="sp-order-steps">
                            <li><span>1</span>Đặt đơn</li><li><span>2</span>Đối soát</li><li><span>3</span>Cộng ví</li>
                        </ol>
                        <div class="sp-order-cashback">
                            <span>Tiền hoàn</span>
                            <div class="shimmer h-5 w-[84px]"></div>
                        </div>
                    </div>
                </div>
            @endfor
        </div>
    @elseif ($variant === 'withdrawals')
        <div class="sp-wallet-feed">
            @for ($i = 0; $i < (int) $rows; $i++)
                <div class="sp-withdraw-item">
                    <div class="sp-withdraw-head">
                        <div class="sp-withdraw-code-wrap">
                            <span class="sp-withdraw-badge">VietQR</span>
                            <div class="shimmer-soft h-[15px] w-[124px]"></div>
                        </div>
                        <div class="shimmer-soft skel-pill h-[22px] w-[102px]"></div>
                    </div>
                    <div class="shimmer-soft h-[14px] w-[78%]"></div>
                    <div class="sp-withdraw-metrics">
                        <div class="grid gap-1.5">
                            <span class="text-muted-foreground text-xs">Số tiền rút</span>
                            <div class="shimmer h-4 w-[74px]"></div>
                        </div>
                        <div class="grid gap-1.5">
                            <span class="text-muted-foreground text-xs">Thực nhận</span>
                            <div class="shimmer h-4 w-[78px]"></div>
                        </div>
                    </div>
                    <div class="shimmer-soft h-3 w-[92px]"></div>
                </div>
            @endfor
        </div>
    @elseif ($variant === 'ledger')
        <div class="sp-ledger-feed">
            @for ($i = 0; $i < (int) $rows; $i++)
                <div class="sp-ledger-item">
                    <div class="shimmer skel-circle size-8"></div>
                    <div class="sp-ledger-main grid gap-1.5">
                        <div class="sp-ledger-top">
                            <div class="shimmer skel-pill h-5 w-[108px]"></div>
                            <div class="shimmer-soft skel-chip h-[17px] w-[72px]"></div>
                        </div>
                        <div class="shimmer-soft h-[13px] w-[82%] max-w-[240px]"></div>
                        <div class="shimmer-soft h-[11px] w-[92px]"></div>
                    </div>
                    <div class="sp-ledger-amount grid justify-items-end gap-1.5">
                        <div class="shimmer h-4 w-[72px]"></div>
                        <div class="shimmer-soft h-[11px] w-[62px]"></div>
                    </div>
                </div>
            @endfor
        </div>
    @else
        <ul class="recent-links-list">
            @for ($i = 0; $i < (int) $rows; $i++)
                <li>
                    <div class="recent-link-image shimmer"></div>
                    <div class="recent-link-details grid gap-1.5">
                        <div class="shimmer h-[14px] w-[84%] max-w-[240px]"></div>
                        <div class="shimmer-soft h-[11px] w-[56%] max-w-[150px]"></div>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm recent-link-copy" disabled><x-ui-icon name="copy" /></button>
                    <button type="button" class="btn btn-ghost btn-sm recent-link-open" disabled><x-ui-icon name="external" /></button>
                </li>
            @endfor
        </ul>
    @endif
</div>

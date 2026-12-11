@props(['rows' => 4, 'variant' => 'order'])

<div {{ $attributes->class('list-skeleton list-skeleton--'.$variant) }} aria-hidden="true">
    @if ($variant === 'order')
        <div class="sp-order-feed">
            @for ($i = 0; $i < (int) $rows; $i++)
                <div class="sp-order-card sp-order-card--skel">
                    <div class="sp-order-head">
                        <div class="sp-order-id-wrap">
                            <div class="shimmer" style="height: 18px; width: 48px; border-radius: 2px;"></div>
                            <div class="shimmer-soft" style="height: 14px; width: 108px;"></div>
                            <div class="shimmer-soft" style="height: 12px; width: 86px;"></div>
                        </div>
                        <div class="shimmer-soft" style="height: 22px; width: 96px; border-radius: 999px;"></div>
                    </div>
                    <div class="sp-order-body">
                        <div class="sp-order-thumb shimmer" style="border: 0;"></div>
                        <div class="sp-order-info grid gap-2">
                            <div class="shimmer" style="height: 15px; width: 86%; max-width: 340px;"></div>
                            <div class="sp-order-pills">
                                <div class="shimmer-soft" style="height: 18px; width: 108px; border-radius: 2px;"></div>
                                <div class="shimmer-soft" style="height: 18px; width: 64px; border-radius: 2px;"></div>
                            </div>
                        </div>
                        <div class="sp-order-price">
                            <div class="shimmer-soft" style="height: 11px; width: 54px; margin-bottom: 4px;"></div>
                            <div class="shimmer" style="height: 16px; width: 78px;"></div>
                        </div>
                    </div>
                    <div class="sp-order-foot">
                        <div class="sp-order-steps">
                            <div class="shimmer-soft" style="height: 17px; width: 66px; border-radius: 999px;"></div>
                            <div class="shimmer-soft" style="height: 17px; width: 68px; border-radius: 999px;"></div>
                            <div class="shimmer-soft" style="height: 17px; width: 64px; border-radius: 999px;"></div>
                        </div>
                        <div class="sp-order-cashback">
                            <div class="shimmer-soft" style="height: 13px; width: 52px;"></div>
                            <div class="shimmer" style="height: 20px; width: 84px;"></div>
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
                            <div class="shimmer" style="height: 18px; width: 46px; border-radius: 2px;"></div>
                            <div class="shimmer-soft" style="height: 15px; width: 124px;"></div>
                        </div>
                        <div class="shimmer-soft" style="height: 22px; width: 102px; border-radius: 999px;"></div>
                    </div>
                    <div class="shimmer-soft" style="height: 14px; width: 78%;"></div>
                    <div class="sp-withdraw-metrics">
                        <div class="grid gap-1.5">
                            <div class="shimmer-soft" style="height: 11px; width: 62px;"></div>
                            <div class="shimmer" style="height: 16px; width: 74px;"></div>
                        </div>
                        <div class="grid gap-1.5">
                            <div class="shimmer-soft" style="height: 11px; width: 56px;"></div>
                            <div class="shimmer" style="height: 16px; width: 78px;"></div>
                        </div>
                    </div>
                    <div class="shimmer-soft" style="height: 12px; width: 92px;"></div>
                </div>
            @endfor
        </div>
    @elseif ($variant === 'ledger')
        <div class="sp-ledger-feed">
            @for ($i = 0; $i < (int) $rows; $i++)
                <div class="sp-ledger-item">
                    <div class="shimmer" style="width: 32px; height: 32px; border-radius: 999px;"></div>
                    <div class="sp-ledger-main grid gap-1.5">
                        <div class="sp-ledger-top">
                            <div class="shimmer" style="height: 20px; width: 108px; border-radius: 999px;"></div>
                            <div class="shimmer-soft" style="height: 17px; width: 72px; border-radius: 2px;"></div>
                        </div>
                        <div class="shimmer-soft" style="height: 13px; width: 82%; max-width: 240px;"></div>
                        <div class="shimmer-soft" style="height: 11px; width: 92px;"></div>
                    </div>
                    <div class="sp-ledger-amount grid justify-items-end gap-1.5">
                        <div class="shimmer" style="height: 16px; width: 72px;"></div>
                        <div class="shimmer-soft" style="height: 11px; width: 62px;"></div>
                    </div>
                </div>
            @endfor
        </div>
    @else
        <ul class="recent-links-list">
            @for ($i = 0; $i < (int) $rows; $i++)
                <li>
                    <div class="recent-link-image shimmer" style="border: 0;"></div>
                    <div class="recent-link-details grid gap-1.5">
                        <div class="shimmer" style="height: 14px; width: 84%; max-width: 240px;"></div>
                        <div class="shimmer-soft" style="height: 11px; width: 56%; max-width: 150px;"></div>
                    </div>
                    <div class="shimmer-soft" style="width: 34px; height: 34px; border-radius: 4px;"></div>
                </li>
            @endfor
        </ul>
    @endif
</div>

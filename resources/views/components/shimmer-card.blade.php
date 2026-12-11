@props([
    'id' => null,
    'hidden' => false,
    'showHistory' => true,
])

<div
    @if ($id) id="{{ $id }}" @endif
    @if ($hidden) hidden @endif
    {{ $attributes->class('converter-result converter-result--skeleton') }}
    aria-hidden="true"
>
    <div class="result-heading">
        <span class="shimmer" style="height: 15px; width: 168px; max-width: 55%;"></span>
        <span class="shimmer-soft" style="height: 20px; width: 112px; max-width: 36%;"></span>
    </div>

    <div class="result-split">
        <div class="result-col-product">
            <div class="result-product">
                <div class="result-thumb shimmer" style="border: 0;"></div>
                <div class="result-details grid gap-2">
                    <div class="flex items-center gap-2">
                        <div class="shimmer" style="height: 17px; width: 62px; border-radius: 2px;"></div>
                        <div class="shimmer-soft" style="height: 13px; width: 86px;"></div>
                    </div>
                    <div class="shimmer" style="height: 15px; width: 96%;"></div>
                    <div class="shimmer-soft" style="height: 15px; width: 72%;"></div>
                    <div class="result-badges">
                        <div class="shimmer" style="height: 19px; width: 88px; border-radius: 2px;"></div>
                        <div class="shimmer-soft" style="height: 19px; width: 68px; border-radius: 2px;"></div>
                        <div class="shimmer-soft" style="height: 19px; width: 94px; border-radius: 2px;"></div>
                    </div>
                    <div class="shimmer-soft" style="height: 12px; width: 108px;"></div>
                </div>
            </div>

            <div class="result-cashback-spotlight result-cashback-spotlight--skeleton">
                <div class="grid gap-1.5">
                    <div class="shimmer-soft" style="height: 11px; width: 68px;"></div>
                    <div class="shimmer" style="height: 24px; width: 104px;"></div>
                </div>
                <div class="result-cashback-hero" style="border-color: var(--border); box-shadow: none;">
                    <div class="shimmer-soft" style="height: 11px; width: 98px;"></div>
                    <div class="shimmer" style="height: 22px; width: 156px; max-width: 100%;"></div>
                </div>
            </div>

            <div class="result-actions">
                <div class="shimmer" style="height: 44px; border-radius: 6px;"></div>
                <div class="shimmer-soft" style="height: 44px; width: 104px; border-radius: 6px;"></div>
            </div>
        </div>

        @if ($showHistory)
            <div class="result-col-history result-history-wrap">
                <div class="result-history-toggle" style="cursor: default;">
                    <div class="shimmer" style="height: 15px; width: 148px;"></div>
                </div>
                <div class="result-history-panel">
                    <div class="history-toolbar">
                        <div class="history-ranges">
                            <div class="shimmer-soft" style="height: 29px; width: 58px; border-radius: 3px;"></div>
                            <div class="shimmer" style="height: 29px; width: 58px; border-radius: 3px;"></div>
                            <div class="shimmer-soft" style="height: 29px; width: 64px; border-radius: 3px;"></div>
                        </div>
                    </div>
                    <div class="history-kpis">
                        <div class="history-kpi grid gap-1.5">
                            <div class="shimmer-soft" style="height: 10px; width: 54px;"></div>
                            <div class="shimmer" style="height: 16px; width: 76px;"></div>
                            <div class="shimmer-soft" style="height: 10px; width: 56px;"></div>
                        </div>
                        <div class="history-kpi grid gap-1.5">
                            <div class="shimmer-soft" style="height: 10px; width: 60px;"></div>
                            <div class="shimmer" style="height: 16px; width: 76px;"></div>
                            <div class="shimmer-soft" style="height: 10px; width: 48px;"></div>
                        </div>
                        <div class="history-kpi grid gap-1.5">
                            <div class="shimmer-soft" style="height: 10px; width: 52px;"></div>
                            <div class="shimmer" style="height: 16px; width: 76px;"></div>
                            <div class="shimmer-soft" style="height: 10px; width: 56px;"></div>
                        </div>
                    </div>
                    <div class="shimmer-soft" style="height: 28px; width: 100%; margin-bottom: 6px;"></div>
                    <div class="shimmer-soft" style="height: 138px; width: 100%; border-radius: 3px;"></div>
                </div>
            </div>
        @endif
    </div>
</div>

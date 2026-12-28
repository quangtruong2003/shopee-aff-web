@props([
    'id' => null,
    'hidden' => false,
    'showHistory' => true,
    'showCommission' => false,
])

<div
    @if ($id) id="{{ $id }}" @endif
    @if ($hidden) hidden @endif
    {{ $attributes->class('converter-result converter-result--skeleton') }}
    aria-hidden="true"
>
    <div class="result-heading">
        <h2 class="text-muted-foreground">Đang tạo link hoàn tiền…</h2>
    </div>

    <div class="result-split">
        <div class="result-col-product">
            <div class="result-product">
                <div class="result-thumb shimmer" style="border: 0;"></div>
                <div class="result-details grid gap-2">
                    <p class="result-market"><span class="result-market-tag">Sàn</span><span class="shimmer-soft" style="height: 13px; width: 86px;"></span></p>
                    <div class="shimmer" style="height: 15px; width: 96%;"></div>
                    <div class="shimmer-soft" style="height: 15px; width: 72%;"></div>
                    <div class="shimmer-soft" style="height: 12px; width: 108px;"></div>
                </div>
            </div>

            <div class="result-cashback-spotlight result-cashback-spotlight--skeleton">
                <div class="result-cashback-hero">
                    <span class="result-spot-label">Hoàn tiền dự kiến</span>
                    <div class="shimmer" style="height: 32px; width: 156px; max-width: 100%;"></div>
                </div>
                <div class="result-price-block">
                    <span class="result-spot-label">Giá sản phẩm</span>
                    <div class="shimmer" style="height: 24px; width: 104px; max-width: 100%;"></div>
                </div>
            </div>
            <p class="result-estimate-note">Số tiền thực nhận phụ thuộc vào kết quả đối soát của sàn đối tác.</p>
            <div class="converter-voucher-link"><div><h3>Voucher mua sắm</h3><p>Kiểm tra điều kiện ưu đãi trước khi đặt hàng.</p></div><span class="shimmer-soft" style="width: 80px; height: 16px;"></span></div>
            <div class="result-actions">
                <button type="button" class="btn btn-primary" disabled>Mở trang mua hàng <x-ui-icon name="external" /></button>
                <button type="button" class="btn btn-secondary" disabled><x-ui-icon name="copy" /> Sao chép</button>
            </div>
            <div class="result-url"><span>Link hoàn tiền của bạn</span><div class="field-input shimmer-soft" style="height:46px;"></div></div>
        </div>

        @if ($showHistory)
            <div class="result-col-history result-history-wrap">
                <div class="result-history-toggle"><x-ui-icon name="chart" /><span>Lịch sử biến động giá</span><x-ui-icon name="chevron" class="history-chevron" /></div>
                <div class="result-history-panel">
                    <div class="history-toolbar">
                        <div class="history-ranges">@foreach([30,90,180] as $days)<button class="history-chip" disabled aria-pressed="{{ $days === 90 ? 'true' : 'false' }}">{{ $days }} ngày</button>@endforeach</div>
                        @if($showCommission)<div class="history-metrics"><button class="history-chip" aria-pressed="true" disabled>Giá bán</button><button class="history-chip" aria-pressed="false" disabled>Hoa hồng %</button></div>@endif
                    </div>
                    <x-history-loading />
                </div>
            </div>
        @endif
    </div>
</div>

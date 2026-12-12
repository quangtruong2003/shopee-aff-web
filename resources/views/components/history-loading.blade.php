<div class="history-kpis">
    @foreach(['Giá thấp nhất','Giá gần nhất','Giá cao nhất'] as $label)
        <div class="history-kpi">
            <span class="history-kpi-head" data-history-loading-label="{{ $loop->index }}">{{ $label }}</span>
            <div class="shimmer history-skel-number"></div>
            <div class="shimmer-soft history-skel-date"></div>
        </div>
    @endforeach
</div>
<div class="shimmer-soft history-skel-readout"></div>
<div class="shimmer-soft history-skel-chart"></div>
<p class="history-footnote">Đang tải lịch sử biến động…</p>

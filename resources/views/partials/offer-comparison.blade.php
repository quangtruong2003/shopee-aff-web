<section id="offerComparison" class="result-col-history" aria-label="So sánh tiền hoàn"
    data-url="{{ route('converter.compare') }}" data-shop="{{ $shopId }}" data-item="{{ $itemId }}"
    @if (! $shopId || ! $itemId || strtolower($country) !== 'vn') hidden @endif>
    <h3 class="font-semibold">Sản phẩm tương tự</h3>
    <p class="field-hint" data-offer-baseline hidden></p>
    <p class="field-hint" role="status" tabindex="-1">So sánh tiền hoàn dự kiến và giá sau hoàn trước khi chọn mua.</p>
    <div class="offer-list grid grid-cols-1 gap-3 sm:grid-cols-3"></div>
    <button type="button" class="btn btn-secondary btn-sm mt-3" data-offer-load hidden>Tìm sản phẩm hoàn cao hơn</button>
    <button type="button" class="btn btn-secondary btn-sm mt-3" data-offer-retry hidden>Kiểm tra lại ưu đãi</button>
</section>

@php
    $link = $serverResult['affiliate_link'] ?? '';
    $name = $serverResult['product_name'] ?? (! empty($serverResult['item_id']) ? 'Sản phẩm Shopee #'.$serverResult['item_id'] : 'Sản phẩm Shopee');
    $image = $serverResult['product_image'] ?? null;
    $price = (int) ($serverResult['product_price_vnd'] ?? 0);
    $estimate = (int) ($serverResult['estimated_cashback_vnd'] ?? 0);
    $shop = $serverResult['shop_name'] ?? null;
    $country = strtoupper($serverResult['country'] ?? 'vn');
    $rate = (int) ($serverResult['cashback_rate_percent'] ?? $cashback);
    $rating = ! empty($serverResult['product_rating']) ? '★ '.number_format((float) $serverResult['product_rating'], 1) : null;
    $sales = ! empty($serverResult['product_sales']) ? 'Đã bán '.number_format((int) $serverResult['product_sales'], 0, ',', '.') : null;
@endphp
<section id="resultBox" class="converter-result {{ $link ? '' : 'hidden' }}" aria-labelledby="result-heading" tabindex="-1">
    <div class="result-heading">
        <h2 id="result-heading"><x-ui-icon name="check" /> Link hoàn tiền đã sẵn sàng</h2>
        <span id="resultCashbackRate" class="num-tabular">Hoàn {{ $rate }}% hoa hồng</span>
    </div>
    <div class="result-product">
        <a id="resultThumbLink" href="{{ $link ?: '#' }}" target="_blank" rel="noopener noreferrer"
            class="result-thumb" aria-label="Mở sản phẩm trên Shopee" tabindex="-1">
            <img id="resultProductImage" @if($image) src="{{ $image }}" @endif alt="" width="112" height="112"
                class="{{ $image ? '' : 'hidden' }}" decoding="async">
            <div id="resultProductFallback" class="{{ $image ? 'hidden' : 'flex' }}">
                <img src="{{ asset('brand/logo-mark.svg') }}" alt="" width="36" height="36">
            </div>
        </a>
        <div class="result-details">
            <p class="result-market">Shopee <span id="resultCountryBadge">{{ $country }}</span><span id="resultShopName" class="{{ $shop ? '' : 'hidden' }}">{{ $shop }}</span></p>
            <h3 id="resultProductName">{{ $name }}</h3>
            <div id="resultPriceRow" class="{{ $price ? 'flex' : 'hidden' }}">
                <strong id="resultProductPrice" class="num-tabular">{{ $price ? number_format($price, 0, ',', '.').'đ' : '' }}</strong>
            </div>
            <p id="resultEstCashback" class="{{ $estimate ? '' : 'hidden' }} num-tabular">Hoàn dự kiến {{ number_format($estimate, 0, ',', '.') }}đ</p>
            <p id="resultRatingSales" class="{{ ($rating || $sales) ? '' : 'hidden' }}">{{ implode(' · ', array_filter([$rating, $sales])) }}</p>
        </div>
    </div>
    <div id="metaInfo" class="result-meta" @if(! $isAdmin) hidden @endif></div>
    <div class="result-actions">
        <a id="openLink" href="{{ $link ?: '#' }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary">
            Mở Shopee <x-ui-icon name="external" />
        </a>
        <button type="button" id="copyBtn" data-copy-target="#outputUrl" data-copy-toast="Đã sao chép link hoàn tiền."
            class="btn btn-secondary"><x-ui-icon name="copy" /><span data-copy-label>Sao chép</span></button>
    </div>
    <details class="result-url" @if(! $link) hidden @endif>
        <summary>Xem đường dẫn</summary>
        <input id="outputUrl" class="field-input" type="text" aria-label="Link hoàn tiền" readonly value="{{ $link }}">
    </details>
</section>

@php
    $link = $serverResult['share_link'] ?? $serverResult['short_link'] ?? $serverResult['affiliate_link'] ?? '';
    $itemId = $serverResult['item_id'] ?? '';
    $name = $serverResult['product_name'] ?? (! empty($itemId) ? 'Sản phẩm #'.$itemId : 'Sản phẩm');
    $image = $serverResult['product_image'] ?? null;
    $price = (int) ($serverResult['product_price_vnd'] ?? 0);
    $estimate = isset($serverResult['estimated_cashback_vnd']) ? (int) $serverResult['estimated_cashback_vnd'] : null;
    $accountOffer = in_array($serverResult['metadata_source'] ?? null, ['portal_cookie', 'lg_worker'], true);
    $shop = $serverResult['shop_name'] ?? null;
    $category = $serverResult['category_name'] ?? null;
    $isXtra = (bool) ($serverResult['is_xtra'] ?? false);
    $isCapped = $isAdmin && (bool) ($serverResult['is_capped'] ?? false);
    $isShortLink = (bool) ($serverResult['is_short_affiliate_link'] ?? false);
    $commRate = $isAdmin ? ($serverResult['estimated_commission_rate'] ?? null) : null;
    $sellerRate = $isAdmin ? ($serverResult['seller_rate_percent'] ?? null) : null;
    $shopeeRate = $isAdmin ? ($serverResult['shopee_rate_percent'] ?? null) : null;
    $sellerCom = $isAdmin ? ($serverResult['seller_com_vnd'] ?? null) : null;
    $shopeeCom = $isAdmin ? ($serverResult['shopee_com_vnd'] ?? null) : null;
    $dataWarning = $serverResult['data_warning'] ?? null;
    $country = strtoupper($serverResult['country'] ?? 'vn');
    $rate = (int) ($serverResult['cashback_rate_percent'] ?? $cashback);
    $rating = ! empty($serverResult['product_rating']) ? '★ '.number_format((float) $serverResult['product_rating'], 1) : null;
    $sales = ! empty($serverResult['product_sales']) ? 'Đã bán '.number_format((int) $serverResult['product_sales'], 0, ',', '.') : null;
    $missingMetadata = array_filter([$price > 0 ? null : 'giá', $image ? null : 'ảnh']);

    $breakdownParts = [];
    if ($isAdmin) {
        if ($sellerRate !== null && (float) $sellerRate > 0) {
            $label = 'Shop '.rtrim(rtrim(number_format((float) $sellerRate, 2, ',', ''), '0'), ',').'%';
            if ($sellerCom !== null && (int) $sellerCom > 0) {
                $label .= ' ('.number_format((int) $sellerCom, 0, ',', '.').'đ)';
            }
            $breakdownParts[] = $label;
        }
        if ($shopeeRate !== null && (float) $shopeeRate > 0) {
            $label = 'Sàn '.rtrim(rtrim(number_format((float) $shopeeRate, 2, ',', ''), '0'), ',').'%';
            if ($shopeeCom !== null && (int) $shopeeCom > 0) {
                $label .= ' ('.number_format((int) $shopeeCom, 0, ',', '.').'đ)';
            }
            $breakdownParts[] = $label;
        }
    }
    $breakdownText = '';
    if ($isAdmin && $commRate !== null && (float) $commRate > 0 && $breakdownParts !== []) {
        $breakdownText = 'Hoa hồng '.rtrim(rtrim(number_format((float) $commRate, 2, ',', ''), '0'), ',').'% · '.implode(' + ', $breakdownParts);
    }
    $hasBadges = $isXtra || ($isAdmin && ($category || $isCapped || $isShortLink));
    $historyAvailable = ! empty($dataApiConfigured) && ! empty($itemId);
@endphp
<section id="resultBox"
    class="converter-result {{ $link ? '' : 'hidden' }}"
    aria-labelledby="result-heading"
    tabindex="-1"
    data-item-id="{{ $itemId }}"
    data-history-enabled="{{ ! empty($dataApiConfigured) ? '1' : '0' }}"
    data-history-url-template="{{ route('product.history', ['itemId' => '__ITEM__']) }}"
    data-can-view-commission="{{ $isAdmin ? '1' : '0' }}">
    <div class="result-heading">
        <h2 id="result-heading"><x-ui-icon name="check" /> <span data-result-heading-label>Link hoàn tiền đã sẵn sàng</span></h2>
        @if ($isAdmin)
            <span id="resultCashbackRate" class="num-tabular">Admin · Hoàn {{ $rate }}% hoa hồng</span>
        @else
            <span id="resultCashbackRate">{{ auth()->check() ? 'Hoàn tiền cho đơn đủ điều kiện' : 'Đăng nhập để nhận hoàn tiền' }}</span>
        @endif
    </div>
    <p id="resultLinkPending" class="result-estimate-note hidden">Đang tạo link rút gọn...</p>

    <div class="result-split">
        <div class="result-col-product">
            <div class="result-product">
                <a id="resultThumbLink" data-analytics-link-id="{{ $serverResult['converted_link_id'] ?? '' }}" href="{{ $link ?: '#' }}" target="_blank" rel="noopener noreferrer nofollow sponsored"
                    class="result-thumb" aria-hidden="true" tabindex="-1">
                    @if($image)
                        <img id="resultProductImage" src="{{ $image }}" alt="{{ $name }}" width="104" height="104" decoding="async">
                    @endif
                    <div id="resultProductFallback" class="{{ $image ? 'hidden' : 'flex' }}">
                        <img src="{{ \App\Support\PublicAsset::url('brand/logo-mark.svg') }}" alt="" width="34" height="34">
                    </div>
                </a>
                <div class="result-details">
                    <p class="result-market">
                        @if($isAdmin)<span class="result-market-tag">Sàn <span id="resultCountryBadge">{{ $country }}</span></span>@endif
                        <span id="resultShopName" class="{{ $shop ? '' : 'hidden' }}">{{ $shop }}</span>
                    </p>
                    <h3 id="resultProductName">{{ $name }}</h3>
                    <div id="resultBadges" class="result-badges {{ $hasBadges ? '' : 'hidden' }}">
                        <span id="resultXtraBadge" class="result-pill result-pill--xtra {{ $isXtra ? '' : 'hidden' }}">
                            <x-ui-icon name="spark" /> Hoa hồng Xtra
                        </span>
                        @if ($isAdmin)<span id="resultCategoryBadge" class="result-pill result-pill--stone {{ $category ? '' : 'hidden' }}">{{ $category ?? '' }}</span>@endif
                        @if ($isAdmin)
                            <span id="resultCappedBadge" class="result-pill result-pill--warn {{ $isCapped ? '' : 'hidden' }}">Chạm trần HH Sàn</span>
                        @endif
                        @if ($isAdmin)<span id="resultShortLinkBadge" class="result-pill result-pill--success {{ $isShortLink ? '' : 'hidden' }}">Link rút gọn</span>@endif
                    </div>
                    <p id="resultRatingSales" class="{{ ($rating || $sales) ? '' : 'hidden' }}">{{ implode(' · ', array_filter([$rating, $sales])) }}</p>
                </div>
            </div>

            {{-- Highlighted Price & Cashback Spotlight --}}
            <div id="resultPriceWrap" class="result-cashback-spotlight">
                <div id="resultCashbackBlock" class="result-cashback-hero">
                    <span class="result-spot-label">Hoàn tiền dự kiến</span>
                    <p id="resultEstCashback" class="num-tabular">{{ $estimate !== null ? number_format($estimate, 0, ',', '.').'đ' : 'Chưa xác định' }}</p>
                </div>
                <div id="resultPriceRow" class="result-price-block flex">
                    <span class="result-spot-label">Giá sản phẩm</span>
                    <strong id="resultProductPrice" class="num-tabular">{{ $price ? number_format($price, 0, ',', '.').'đ' : 'Chưa có dữ liệu' }}</strong>
                </div>
            </div>

            <p id="resultEstimateNote" class="result-estimate-note {{ $estimate !== null ? '' : 'hidden' }}">{{ $accountOffer ? 'Theo ưu đãi của tài khoản liên kết.' : 'Ước tính tham khảo, chưa xác minh được ưu đãi từ tài khoản liên kết.' }} Tiền hoàn thực tế phụ thuộc kết quả đối soát của sàn.</p>

            @if ($isAdmin)
                <p id="resultCommissionBreakdown" class="result-breakdown num-tabular {{ $breakdownText !== '' ? '' : 'hidden' }}">{{ $breakdownText }}</p>
                <p id="resultRetained" class="result-breakdown num-tabular {{ isset($serverResult['estimated_retained_vnd']) ? '' : 'hidden' }}">
                    @isset($serverResult['estimated_retained_vnd'])
                        Tổng dự kiến {{ number_format($serverResult['estimated_commission_vnd'], 0, ',', '.') }}đ · Còn lại trước chi phí {{ number_format($serverResult['estimated_retained_vnd'], 0, ',', '.') }}đ
                    @endisset
                </p>
            @endif
            <p id="resultMetadataNotice" class="{{ $missingMetadata ? '' : 'hidden' }}">
                @if ($missingMetadata) Chưa có {{ implode(' và ', $missingMetadata) }} của sản phẩm. @endif
            </p>
            <p id="resultDataWarning" class="result-warning {{ $dataWarning ? '' : 'hidden' }}">{{ $dataWarning ?? '' }}</p>
            @if ($isAdmin)
                <div id="metaInfo" class="result-meta"></div>
            @endif

            <div class="result-actions">
                <a id="openLink" data-analytics-link-id="{{ $serverResult['converted_link_id'] ?? '' }}" href="{{ $link ?: '#' }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="btn btn-primary">
                    Mở Shopee <x-ui-icon name="external" />
                </a>
                <button type="button" id="copyBtn" data-copy-target="#outputUrl" data-copy-toast="Đã sao chép link hoàn tiền."
                    class="btn btn-secondary"><x-ui-icon name="copy" /><span data-copy-label>Sao chép</span></button>
            </div>

            <div class="result-url" @if(! $link) hidden @endif>
                <label for="outputUrl">Link hoàn tiền của bạn</label>
                <input id="outputUrl" class="field-input" type="text" aria-label="Link hoàn tiền" readonly value="{{ $link }}">
            </div>
            <div class="converter-voucher-link">
                <span><x-ui-icon name="tag" /> Voucher mua sắm</span>
                <a class="text-link" href="{{ route('vouchers.index') }}">Xem voucher <x-ui-icon name="arrow" /></a>
            </div>
        </div>

        @include('partials.offer-comparison', ['shopId' => $serverResult['shop_id'] ?? '', 'itemId' => $itemId, 'country' => $country])

        <div id="resultHistoryWrap" class="result-col-history result-history-wrap {{ $historyAvailable ? '' : 'hidden' }}">
            <button type="button" id="historyToggleBtn" class="result-history-toggle" aria-expanded="true" aria-controls="resultHistoryPanel">
                <x-ui-icon name="chart" />
                <span>Lịch sử biến động giá</span>
                <x-ui-icon name="chevron" class="history-chevron" />
            </button>
            <div id="resultHistoryPanel" class="result-history-panel">
                <div class="history-toolbar">
                    <div class="history-ranges" role="group" aria-label="Khoảng thời gian">
                        <button type="button" class="history-chip" data-history-days="30" aria-pressed="false">30 ngày</button>
                        <button type="button" class="history-chip" data-history-days="90" aria-pressed="true">90 ngày</button>
                        <button type="button" class="history-chip" data-history-days="180" aria-pressed="false">180 ngày</button>
                        <button type="button" class="history-chip" data-history-days="365" aria-pressed="false">1 năm</button>
                    </div>
                    @if ($isAdmin)
                        <div class="history-metrics" role="group" aria-label="Loại dữ liệu">
                            <button type="button" class="history-chip" data-history-metric="price" aria-pressed="true">Giá bán</button>
                            <button type="button" class="history-chip" data-history-metric="commission" aria-pressed="false">Hoa hồng %</button>
                        </div>
                    @endif
                </div>
                <div id="historyLoading" class="history-loading" hidden aria-hidden="true">
                    <x-history-loading />
                </div>
                <div id="historyFeedback" class="history-empty converter-history-feedback" hidden>
                    <p id="historyFeedbackText" role="status"></p>
                    <button id="historyRetry" class="btn btn-secondary btn-sm" type="button" hidden><x-ui-icon name="refresh" /> Thử lại</button>
                </div>
                <div id="historyContent" hidden>
                    <div id="historyKpis" class="history-kpis"></div>
                    <div id="historyReadout" class="history-readout num-tabular" aria-live="polite"></div>
                    <div id="historyChartHost" class="history-chart-host" tabindex="0" role="img" aria-label="Biểu đồ lịch sử giá sản phẩm"></div>
                    <p id="historyFootnote" class="history-footnote"></p>
                </div>
            </div>
        </div>
    </div>
    @guest
        <dialog id="converterCashbackDialog" class="guide-dialog converter-cashback-dialog" aria-labelledby="converter-cashback-title" aria-describedby="converter-cashback-description">
            <form method="dialog" data-no-progress class="converter-dialog-close"><button type="submit" class="btn btn-ghost btn-sm" aria-label="Đóng"><x-ui-icon name="close" /></button></form>
            <h2 id="converter-cashback-title" class="section-title">Đăng nhập để nhận hoàn tiền</h2>
            <p id="converter-cashback-description">Đăng nhập và tạo lại link trước khi mua để giao dịch đủ điều kiện được ghi nhận vào ví. Link của khách chưa đăng nhập không ghi nhận tiền hoàn vào tài khoản.</p>
            <div class="converter-dialog-estimate"><span>Hoàn tiền dự kiến</span><strong id="converterDialogEstimate" class="num-tabular">{{ $estimate !== null ? number_format($estimate, 0, ',', '.').'đ' : 'Chưa xác định' }}</strong></div>
            <a class="btn btn-primary" href="{{ route('login') }}" data-converter-login autofocus>Đăng nhập ngay <x-ui-icon name="arrow" /></a>
            <form method="dialog" data-no-progress class="converter-dialog-actions"><button type="submit" class="btn btn-secondary">Để sau</button><button id="converterContinueGuest" type="button" class="btn btn-ghost">Tiếp tục không hoàn tiền</button></form>
            <p class="field-hint">Số tiền thực nhận phụ thuộc kết quả đối soát từ sàn đối tác.</p>
        </dialog>
    @endguest
</section>

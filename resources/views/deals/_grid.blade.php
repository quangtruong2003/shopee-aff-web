@php
    $dealsUrl = static function (array $overrides = []) use (
        $tab,
        $activeCategory,
        $keyword,
        $sortKey,
        $shopId,
        $priceMin,
        $priceMax,
        $commMin,
        $cashbackMin,
        $ratingMin
    ): string {
        $params = [
            'tab' => $tab !== 'products' ? $tab : null,
            'category' => $activeCategory['slug'] ?? null,
            'q' => $keyword !== '' ? $keyword : null,
            'sort' => $sortKey !== '1' ? $sortKey : null,
            'shop_id' => $shopId > 0 ? $shopId : null,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'comm_min' => $commMin,
            'cashback_min' => $cashbackMin,
            'rating_min' => $ratingMin,
            'page' => null,
        ];

        foreach ($overrides as $k => $v) {
            $params[$k] = $v;
        }

        $clean = array_filter($params, static fn (mixed $v): bool => $v !== null && $v !== '');

        return route('deals.index', $clean);
    };

    $isProductGrid = in_array($effectiveKind, ['product', 'shop_products'], true);
    $activeFilterCount = (int) ($priceMin !== null || $priceMax !== null)
        + (int) ($commMin !== null || $cashbackMin !== null)
        + (int) ($ratingMin !== null)
        + (int) ($activeCategory !== null);
@endphp

@if (! $isConfigured)
    <div class="deals-empty-state">
        <img src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
            srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
            sizes="112px" width="320" height="320" alt="" loading="lazy" decoding="async">
        <h2>Tính năng Săn deal chưa được kích hoạt</h2>
        <p>{{ $isAdmin ? 'Cần cấu hình AddLiveTag API Key trong trang quản trị để tải ưu đãi.' : 'Danh sách ưu đãi chưa khả dụng. Bạn vẫn có thể tạo link hoàn tiền.' }}</p>
        <a class="btn btn-secondary" href="{{ $isAdmin ? route('filament.admin.pages.manage-settings') : route('converter.index') }}">{{ $isAdmin ? 'Mở Cài đặt hệ thống' : 'Về trang Đổi link' }}</a>
    </div>
@else
    @if ($effectiveKind !== 'shop_products')
        <form method="GET" action="{{ route('deals.index') }}" class="sp-search-bar" role="search">
            @if ($tab !== 'products')
                <input type="hidden" name="tab" value="{{ $tab }}">
            @endif
            @if ($activeCategory)
                <input type="hidden" name="category" value="{{ $activeCategory['slug'] }}">
            @endif
            @if ($sortKey !== '1')
                <input type="hidden" name="sort" value="{{ $sortKey }}">
            @endif
            @if ($priceMin !== null)
                <input type="hidden" name="price_min" value="{{ $priceMin }}">
            @endif
            @if ($priceMax !== null)
                <input type="hidden" name="price_max" value="{{ $priceMax }}">
            @endif
            @if ($commMin !== null)
                <input type="hidden" name="comm_min" value="{{ $commMin }}">
            @endif
            @if ($cashbackMin !== null)<input type="hidden" name="cashback_min" value="{{ $cashbackMin }}">@endif
            @if ($ratingMin !== null)
                <input type="hidden" name="rating_min" value="{{ $ratingMin }}">
            @endif

            <div class="sp-search-field">
                <x-ui-icon name="search" class="sp-search-icon" />
                <input type="search" name="q" value="{{ $keyword }}" maxlength="120"
                    placeholder="{{ $tab === 'shops' ? 'Tìm thương hiệu...' : ($tab === 'campaigns' ? 'Tìm chiến dịch...' : 'Tìm deal...') }}"
                    aria-label="Tìm kiếm ưu đãi mua sắm"
                    class="sp-search-input">
                @if ($keyword !== '')
                    <a href="{{ $dealsUrl(['q' => null]) }}" data-ajax-link rel="nofollow" class="sp-search-clear" aria-label="Xóa từ khóa tìm kiếm">
                        <x-ui-icon name="close" />
                    </a>
                @endif
            </div>
            <button type="submit" class="sp-search-btn">
                <x-ui-icon name="search" /> <span>Tìm</span>
            </button>
        </form>
    @endif

    @if ($effectiveKind === 'shop_products' && ($feed['ok'] || ($feedPending ?? false)))
        <div class="deals-shop-banner">
            <div>
                <p class="deals-shop-eyebrow">Sản phẩm hoàn cao của gian hàng</p>
                <h2 data-deals-shop-name>{{ $feed['shop_name'] ?: 'Shop #'.$shopId }}</h2>
            </div>
            <a href="{{ route('deals.index', ['tab' => 'shops']) }}" data-ajax-link rel="nofollow" class="btn btn-secondary btn-sm">
                ← Quay lại danh sách Shop
            </a>
        </div>
    @endif

    @if ($isProductGrid)
        <div class="sp-storefront">
            <aside class="sp-sidebar" aria-label="Bộ lọc tìm kiếm">
                <details class="sp-filter-disclosure" open>
                    <summary><x-ui-icon name="filter" /> Bộ lọc @if($activeFilterCount)<span class="sp-filter-count">{{ $activeFilterCount }}</span>@endif</summary>
                    <div data-deals-filter-home>
                        <form method="GET" action="{{ route('deals.index') }}" class="sp-price-form sp-deals-filter-form" data-deals-filter-form>
                            @foreach (['tab' => $tab !== 'products' ? $tab : null, 'q' => $keyword, 'sort' => $sortKey !== '1' ? $sortKey : null, 'shop_id' => $shopId ?: null] as $key => $value)
                                @if ($value !== null && $value !== '')<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                            @endforeach
                            @if ($tab === 'products')
                                <div class="sp-filter-group"><label class="sp-filter-title" for="deal-category">Danh mục</label>
                                    <select id="deal-category" class="field-input" name="category">
                                        <option value="">Tất cả danh mục</option>
                                        @foreach ($categories as $category)
                                            <option value="{{ $category['slug'] }}" @selected(($activeCategory['slug'] ?? '') === $category['slug'])>{{ $category['label'] }}</option>
                                        @endforeach
                                    </select>
                                    <p class="sp-filter-hint">Từ khóa tìm kiếm được ưu tiên khi có cả hai.</p>
                                </div>
                            @endif
                            <div class="sp-filter-group">
                                <p class="sp-filter-title">Khoảng giá (đ)</p>
                                <div class="sp-price-inputs"><input type="number" name="price_min" value="{{ $priceMin }}" min="0" step="1" inputmode="numeric" placeholder="Từ" aria-label="Giá tối thiểu"><span aria-hidden="true">-</span><input type="number" name="price_max" value="{{ $priceMax }}" min="0" step="1" inputmode="numeric" placeholder="Đến" aria-label="Giá tối đa"></div>
                            </div>
                            @if ($isAdmin)
                            <fieldset class="sp-filter-group">
                                <legend class="sp-filter-title">Tỷ lệ hoàn dự kiến</legend>
                                @foreach ([null, 2, 5, 10] as $pct)
                                    <label class="sp-filter-radio"><input type="radio" name="cashback_min" value="{{ $pct }}" @checked($cashbackMin === null ? $pct === null : $pct !== null && (float) $cashbackMin === (float) $pct)> {{ $pct === null ? 'Tất cả' : 'Từ '.$pct.'%' }}</label>
                                @endforeach
                            </fieldset>
                                <div class="sp-filter-group"><label class="sp-filter-title" for="deal-comm">Hoa hồng gốc (%)</label><input id="deal-comm" name="comm_min" class="field-input" type="number" min="0" max="80" step="0.1" value="{{ $commMin }}"></div>
                            @endif
                            <fieldset class="sp-filter-group"><legend class="sp-filter-title">Đánh giá</legend>
                                @foreach ([null, 4.5, 4.8] as $rating)
                                    <label class="sp-filter-radio"><input type="radio" name="rating_min" value="{{ $rating }}" @checked($ratingMin === null ? $rating === null : $rating !== null && (float) $ratingMin === (float) $rating)> {{ $rating === null ? 'Tất cả' : 'Từ '.$rating.' ★' }}</label>
                                @endforeach
                            </fieldset>
                            <div class="sp-filter-actions"><a href="{{ $dealsUrl(['category'=>null,'price_min'=>null,'price_max'=>null,'comm_min'=>null,'cashback_min'=>null,'rating_min'=>null]) }}" data-ajax-link rel="nofollow" class="btn btn-secondary">Đặt lại</a><button type="submit" class="btn btn-primary">Áp dụng</button></div>
                        </form>
                    </div>
                </details>
            </aside>
            <div class="sp-main">
                <div class="sp-sort-bar" role="group" aria-label="Sắp xếp sản phẩm">
                    <label class="sp-sort-label" for="deal-sort">Sắp xếp</label>
                    <select id="deal-sort" class="sp-sort-select" data-deals-sort-select aria-label="Sắp xếp sản phẩm">
                        @foreach (['1'=>'Phổ biến','2'=>'Tỷ lệ hoàn cao','5'=>'Bán chạy','price_asc'=>'Giá thấp đến cao (trang hiện tại)','price_desc'=>'Giá cao đến thấp (trang hiện tại)'] as $sVal => $sLabel)
                            <option value="{{ $dealsUrl(['sort'=>(string)$sVal === '1' ? null : $sVal]) }}" @selected($sortKey === (string)$sVal)>{{ $sLabel }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="btn btn-secondary sp-filter-trigger" data-deals-filter-open hidden><x-ui-icon name="filter" /> Bộ lọc @if($activeFilterCount)<span class="sp-filter-count">{{ $activeFilterCount }}</span>@endif</button>
                </div>
                @if ($priceMin !== null || $priceMax !== null || $commMin !== null || $cashbackMin !== null || $ratingMin !== null || in_array($sortKey, ['price_asc','price_desc'], true))
                    <p class="sp-filter-hint">Lọc và sắp xếp giá trên từng trang dữ liệu từ sàn đối tác; xem thêm để tìm các kết quả tiếp theo.</p>
                @endif
                @if ($hasAnyFilter)
                    <div class="sp-active-pills" role="group" aria-label="Bộ lọc đang áp dụng">
                        @if ($activeCategory)
                            <a href="{{ $dealsUrl(['category' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill">
                                {{ $activeCategory['label'] }} <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($keyword !== '')
                            <a href="{{ $dealsUrl(['q' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill">
                                “{{ $keyword }}” <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($priceMin !== null || $priceMax !== null)
                            <a href="{{ $dealsUrl(['price_min' => null, 'price_max' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill num-tabular">
                                Giá: {{ $priceMin ? number_format($priceMin, 0, ',', '.').'đ' : '0đ' }} - {{ $priceMax ? number_format($priceMax, 0, ',', '.').'đ' : '∞' }} <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($commMin !== null)
                            <a href="{{ $dealsUrl(['comm_min' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill num-tabular">
                                Lọc hoa hồng ≥ {{ rtrim(rtrim(number_format($commMin, 1, ',', ''), '0'), ',') }}% <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($cashbackMin !== null)
                            <a href="{{ $dealsUrl(['cashback_min' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill">Hoàn ≥ {{ $cashbackMin }}% <span aria-hidden="true">×</span></a>
                        @endif
                        @if ($ratingMin !== null)
                            <a href="{{ $dealsUrl(['rating_min' => null]) }}" data-ajax-link rel="nofollow" class="sp-active-pill num-tabular">
                                ≥ {{ number_format($ratingMin, 1) }} ★ <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        <a href="{{ $dealsUrl(['category'=>null,'q'=>null,'price_min'=>null,'price_max'=>null,'comm_min'=>null,'cashback_min'=>null,'rating_min'=>null]) }}" data-ajax-link rel="nofollow" class="sp-filter-remove-all text-link">Xóa tất cả</a>
                    </div>
                @endif

                <div class="deals-result-region" data-deals-results>
                @if ($feedPending ?? false)
                    <x-deals-loading variant="products" />
                @elseif (! $feed['ok'])
                    <div class="deals-notice deals-notice--error" role="alert">
                        <x-ui-icon name="alert" />
                        <div>
                            <strong>Chưa tải được danh sách ưu đãi</strong>
                            <p>{{ $isAdmin ? ($feed['error'] ?? 'Hệ thống dữ liệu tạm thời gián đoạn.') : 'Hệ thống dữ liệu tạm thời gián đoạn. Vui lòng thử lại.' }}</p>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm" data-ajax-retry="{{ request()->fullUrl() }}" data-ajax-target="deals">
                            <x-ui-icon name="refresh" /> Thử lại
                        </button>
                    </div>
                @else
                    @if (! empty($feed['warning']) || ($feed['stale'] ?? false))
                        <p class="deals-stale-note">{{ $isAdmin && ! empty($feed['warning']) ? $feed['warning'] : 'Đang hiển thị dữ liệu lưu gần đây; giá và ưu đãi có thể đã thay đổi.' }}</p>
                    @endif

                    @if (empty($feed['items']))
                        <div class="deals-empty-state">
                            <img src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                                srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                                sizes="112px" width="320" height="320" alt="" loading="lazy" decoding="async">
                            <h2>Không tìm thấy sản phẩm phù hợp</h2>
                            <p>{{ $hasAnyFilter ? 'Trang dữ liệu này chưa có sản phẩm phù hợp. Hãy xem thêm hoặc điều chỉnh bộ lọc.' : 'Hiện chưa có dữ liệu trong mục này. Bạn có thể chuyển danh mục hoặc dán trực tiếp link sản phẩm.' }}</p>
                            <a class="btn btn-secondary" href="{{ $hasAnyFilter ? route('deals.index', array_filter(['tab' => $tab !== 'products' ? $tab : null, 'shop_id' => $shopId > 0 ? $shopId : null])) : route('converter.index') }}" @if ($hasAnyFilter) data-ajax-link @endif>{{ $hasAnyFilter ? 'Xóa bộ lọc' : 'Về trang Đổi link' }}</a>
                        </div>
                    @else
<svg hidden aria-hidden="true"><symbol id="sp-i-box" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22v-9"/><path d="M15.17 2.21a1.67 1.67 0 0 1 1.63 0L21 4.57a1.93 1.93 0 0 1 0 3.36L8.82 14.79a1.66 1.66 0 0 1-1.64 0L3 12.43a1.93 1.93 0 0 1 0-3.36z"/><path d="M20 13v3.87a2.06 2.06 0 0 1-1.11 1.83l-6 3.08a1.93 1.93 0 0 1-1.78 0l-6-3.08A2.06 2.06 0 0 1 4 16.87V13"/><path d="M21 12.43a1.93 1.93 0 0 0 0-3.36L8.83 2.2a1.64 1.64 0 0 0-1.63 0L3 4.57a1.93 1.93 0 0 0 0 3.36l12.18 6.86a1.64 1.64 0 0 0 1.63 0z"/></symbol><symbol id="sp-i-ext" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></symbol><symbol id="sp-i-copy" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></symbol><symbol id="sp-i-chart" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="m7 15 4-4 3 3 6-6"/><path d="M16 8h4v4"/></symbol></svg>
<div class="sp-grid">
@foreach ($feed['items'] as $product)
<article class="sp-card" data-deal-card data-deal-key="{{ ($product['shop_id'] && $product['item_id']) ? $product['shop_id'].':'.$product['item_id'] : sha1(($product['name'] ?? '').'|'.($product['image'] ?? '')) }}">
<button type="button" class="sp-card-link" data-deal-preview disabled data-item-id="{{ $product['item_id'] }}" data-name="{{ $product['name'] ?: 'Sản phẩm' }}" data-image="{{ $product['image'] }}" data-shop="{{ $product['shop_name'] ?? '' }}" data-price="{{ $product['price_vnd'] ?? '' }}" data-cashback="{{ $product['estimated_cashback_vnd'] ?? '' }}" @if($isAdmin) data-cashback-rate="{{ isset($product['estimated_cashback_rate']) ? round($product['estimated_cashback_rate'], 2) : '' }}" @endif data-rating="{{ $product['rating'] ?? '' }}" data-sales="{{ $product['sales_compact'] ?? '' }}" data-go="{{ $product['go_url'] ?? '' }}" data-public-price="{{ $product['public_price_url'] ?? '' }}" @if($isAdmin) data-commission="{{ $product['commission_label'] ?? '' }}" @endif>
<span class="sp-card-media">@if ($product['image'])<img src="{{ $product['thumbnail'] ?? $product['image'] }}" alt="{{ $product['name'] ?: 'Sản phẩm #'.$product['item_id'] }}" width="240" height="240" @if($loop->index === 0) fetchpriority="high" @elseif($loop->index === 1) fetchpriority="low" decoding="async" @else loading="lazy" decoding="async" @endif class="sp-card-img"><span class="sp-card-fallback" hidden><svg class="ui-icon" aria-hidden="true"><use href="#sp-i-box"/></svg></span>@else<span class="sp-card-fallback"><svg class="ui-icon" aria-hidden="true"><use href="#sp-i-box"/></svg></span>@endif</span>
<span class="sp-card-body"><span class="sp-card-title" title="{{ $product['name'] }}">{{ $product['name'] ?: 'Sản phẩm #'.$product['item_id'] }}</span><strong class="sp-price num-tabular">{{ $product['price_vnd'] > 0 ? number_format((int)$product['price_vnd'],0,',','.').'đ' : 'Chưa có giá' }}</strong>@if(($product['price_min_vnd'] ?? null) && ($product['price_max_vnd'] ?? null) && $product['price_min_vnd'] < $product['price_max_vnd'])<span class="sp-price-range num-tabular">Khoảng giá: {{ number_format((int)$product['price_min_vnd'],0,',','.') }}đ - {{ number_format((int)$product['price_max_vnd'],0,',','.') }}đ</span>@endif<span class="sp-card-tags"><span class="sp-cashback-tag num-tabular">{{ $product['estimated_cashback_vnd'] !== null ? 'Hoàn ~'.number_format((int)$product['estimated_cashback_vnd'],0,',','.').'đ' : 'Hoàn tiền chưa xác định' }}</span></span><span class="sp-card-meta"><span class="sp-sold num-tabular">@if($product['rating'] > 0)<span class="sp-card-star" aria-hidden="true">★</span> {{ number_format((float)$product['rating'],1,',','.') }} @endif @if($product['sales_compact']) {{ $product['rating'] > 0 ? '· ' : '' }}Đã bán {{ $product['sales_compact'] }} @endif</span></span></span>
</button>
@if (! empty($product['public_price_url']))
<div class="sp-card-price-row"><a href="{{ $product['public_price_url'] }}" data-nav-label="{{ $product['name'] ?: 'Sản phẩm' }}" class="sp-card-price-link"><svg class="ui-icon" aria-hidden="true"><use href="#sp-i-chart"/></svg> Lịch sử giá</a></div>
@endif
<div class="sp-card-foot">@if ($product['go_url'])<a href="{{ $product['go_url'] }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-open-btn" data-deal-go><span data-deal-go-label>Mở Shopee</span><svg class="ui-icon" aria-hidden="true"><use href="#sp-i-ext"/></svg></a><button type="button" class="sp-copy-btn" data-deal-copy-go="{{ $product['go_url'] }}" aria-label="Sao chép link {{ $product['name'] ?: 'sản phẩm #'.$product['item_id'] }}"><svg class="ui-icon" aria-hidden="true"><use href="#sp-i-copy"/></svg></button>@else<span class="sp-open-btn text-muted-foreground">Chưa có link</span>@endif</div>
</article>
@endforeach
</div>
                    @endif
                @endif

                @if ($feed['ok'] && ! empty($feed['items']))
                    <nav class="deals-pagination" data-ajax-pagination aria-label="Phân trang ưu đãi">
                        @if ($page > 1)<a href="{{ $dealsUrl(['page' => $page - 1]) }}" rel="nofollow" class="btn btn-secondary btn-sm sp-page-previous">Trang trước</a>@endif
                        @if ($feed['has_next_page'] && $page < 50)<a href="{{ $dealsUrl(['page' => $page + 1]) }}" rel="nofollow" class="btn btn-secondary" data-deals-more data-deals-auto>Xem thêm sản phẩm</a>
                        @else<span class="deals-page-indicator">Đã đến cuối danh sách</span>@endif
                    </nav>
                @endif
                </div>
            </div>
        </div>
    @else
        {{-- Campaigns & Shops Tabs (unified Shopee sort bar + Voucher-Ticket / Brand layout) --}}
        <div class="sp-sort-bar sp-sort-bar--standalone"><label for="deal-sort-other" class="sp-sort-label">Sắp xếp</label><select id="deal-sort-other" class="sp-sort-select" data-deals-sort-select aria-label="Sắp xếp ưu đãi">
            @foreach (['1'=>'Phổ biến','2'=>$isAdmin ? 'Hoa hồng cao' : 'Tỷ lệ hoàn cao'] as $sVal=>$sLabel)<option value="{{ $dealsUrl(['sort'=>(string)$sVal === '1' ? null : $sVal]) }}" @selected($sortKey === (string)$sVal)>{{ $sLabel }}</option>@endforeach
        </select></div>

        <div class="deals-result-region" data-deals-results>
        @if ($feedPending ?? false)
            <x-deals-loading :variant="$effectiveKind === 'shopee' ? 'campaigns' : 'shops'" />
        @elseif (! $feed['ok'])
            <div class="deals-notice deals-notice--error" role="alert">
                <x-ui-icon name="alert" />
                <div>
                    <strong>Chưa tải được danh sách ưu đãi</strong>
                    <p>{{ $isAdmin ? ($feed['error'] ?? 'Hệ thống dữ liệu tạm thời gián đoạn.') : 'Hệ thống dữ liệu tạm thời gián đoạn. Vui lòng thử lại.' }}</p>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-ajax-retry="{{ request()->fullUrl() }}" data-ajax-target="deals">
                    <x-ui-icon name="refresh" /> Thử lại
                </button>
            </div>
        @else
            @if (! empty($feed['warning']) || ($feed['stale'] ?? false))
                <p class="deals-stale-note">{{ $isAdmin && ! empty($feed['warning']) ? $feed['warning'] : 'Đang hiển thị dữ liệu lưu gần đây; giá và ưu đãi có thể đã thay đổi.' }}</p>
            @endif

            @if (empty($feed['items']))
                <div class="deals-empty-state">
                    <img src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                        srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                        sizes="112px" width="320" height="320" alt="" loading="lazy" decoding="async">
                    <h2>Không tìm thấy ưu đãi phù hợp</h2>
                    <p>{{ $keyword !== '' ? 'Thử từ khóa khác ngắn gọn hơn hoặc xóa bộ lọc để xem toàn bộ ưu đãi nổi bật.' : 'Hiện chưa có dữ liệu trong mục này. Bạn có thể chuyển tab khác hoặc dán trực tiếp link sản phẩm.' }}</p>
                    <a class="btn btn-secondary" href="{{ $keyword !== '' ? route('deals.index', ['tab' => $tab]) : route('converter.index') }}" @if ($keyword !== '') data-ajax-link @endif>{{ $keyword !== '' ? 'Xem tất cả' : 'Về trang Đổi link' }}</a>
                </div>
            @elseif ($effectiveKind === 'shopee')
                <div class="sp-campaign-grid">
                    @foreach ($feed['items'] as $offer)
                        @php
                            $targetUrl = $offer['open_url'] ?? null;
                            $campaignExpired = ! empty($offer['end_time']) && (int) $offer['end_time'] <= time();
                            $campaignTitle = ($offer['campaign_display_name'] ?? '') !== '' ? $offer['campaign_display_name'] : ($offer['name'] ?: 'Chiến dịch ưu đãi');
                        @endphp
                        <article class="sp-ticket" data-deal-key="campaign:{{ sha1(($offer['link'] ?? '').'|'.($offer['name'] ?? '')) }}">
                            <div class="sp-ticket-stub">
                                <div class="sp-ticket-icon-box">
                                    @if ($offer['image'])
                                        <img src="{{ $offer['image'] }}" alt="{{ $campaignTitle }}" width="58" height="58" @if($loop->index < 2) fetchpriority="high" @else loading="lazy" @endif decoding="async" class="sp-ticket-img" data-image-fallback>
                                        <span data-image-placeholder hidden><x-ui-icon name="tag" /></span>
                                    @else
                                        <x-ui-icon name="tag" />
                                    @endif
                                </div>
                                @if ($isAdmin && $offer['commission_label'])
                                    <span class="sp-ticket-rate num-tabular">HH tới {{ $offer['commission_label'] }}</span>
                                @endif
                            </div>

                            <div class="sp-ticket-body">
                                <div class="sp-ticket-top">
                                    <span class="sp-ticket-cat">{{ $offer['campaign_badge'] ?? 'Chiến dịch ưu đãi' }}</span>
                                    @if ($offer['end_time'])
                                        <span class="sp-ticket-date num-tabular">
                                            HSD: {{ \Carbon\Carbon::createFromTimestamp($offer['end_time'], 'Asia/Ho_Chi_Minh')->format('d/m/Y') }}
                                        </span>
                                    @endif
                                </div>

                                <h3 class="sp-ticket-title" title="{{ $offer['name'] }}">
                                    {{ $campaignTitle }}
                                </h3>

                                <div class="sp-ticket-foot">
                                    <span class="sp-ticket-cashback num-tabular">
                                        @if (! empty($offer['end_time']) && (int) $offer['end_time'] <= time())
                                            Đã hết hạn
                                        @elseif (! empty($offer['days_left']))
                                            Còn {{ $offer['days_left'] }} ngày
                                        @elseif ($isAdmin)
                                            Hoàn {{ $cashbackRate }}% HH
                                        @else
                                            Kiểm tra điều kiện trên sàn đối tác
                                        @endif
                                    </span>

                                    @if (! $campaignExpired && is_string($targetUrl) && str_starts_with($targetUrl, 'https://'))
                                        <div class="sp-ticket-actions">
                                            <a href="{{ $targetUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-ticket-open">
                                                Mở Shopee <x-ui-icon name="external" />
                                            </a>
                                            <button type="button"
                                                class="sp-ticket-copy"
                                                data-copy-text="{{ $targetUrl }}"
                                                data-copy-toast="Đã sao chép link chiến dịch hoàn tiền!"
                                                aria-label="Sao chép link {{ $campaignTitle }}"
                                                title="Sao chép link chiến dịch">
                                                <x-ui-icon name="copy" />
                                            </button>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @elseif ($effectiveKind === 'shop')
                <div class="sp-shop-grid">
                    @foreach ($feed['items'] as $shop)
                        @php($shopOpenUrl = $shop['open_url'] ?? null)
                        <article class="sp-shop-card" data-deal-key="shop:{{ $shop['shop_id'] ?: sha1($shop['name'] ?? '') }}">
                            @if($shop['shop_id'])<a class="sp-shop-top" href="{{ route('deals.index', ['tab'=>'shops','shop_id'=>$shop['shop_id']]) }}" data-ajax-link rel="nofollow">@else<div class="sp-shop-top">@endif
                                <div class="sp-shop-avatar">
                                    @if ($shop['image'])
                                        <img src="{{ $shop['image'] }}" alt="{{ $shop['name'] ?: 'Shop #'.$shop['shop_id'] }}" width="56" height="56" @if($loop->index < 2) fetchpriority="high" @else loading="lazy" @endif decoding="async" data-image-fallback>
                                        <span data-image-placeholder hidden><x-ui-icon name="store" /></span>
                                    @else
                                        <x-ui-icon name="store" />
                                    @endif
                                </div>
                                <div class="sp-shop-info">
                                    <h3 class="sp-shop-name" title="{{ $shop['name'] }}">{{ $shop['name'] ?: 'Shop #'.$shop['shop_id'] }}</h3>
                                    <p class="sp-shop-meta num-tabular">
                                        @if ($shop['rating'] > 0)
                                            <span class="sp-shop-star">★ {{ number_format((float) $shop['rating'], 1) }}</span>
                                        @endif
                                        @if ($isAdmin && $shop['remaining_budget'] !== null)
                                            <span>Ngân sách: {{ number_format((int) $shop['remaining_budget'], 0, ',', '.') }}</span>
                                        @endif
                                    </p>
                                </div>
                                @if ($isAdmin && $shop['commission_label'])
                                    <span class="sp-shop-comm num-tabular">HH {{ $shop['commission_label'] }}</span>
                                @endif
                            @if($shop['shop_id'])</a>@else</div>@endif

                            <div class="sp-shop-foot">
                                @if ($shop['shop_id'])
                                    <a href="{{ route('deals.index', ['tab' => 'shops', 'shop_id' => $shop['shop_id']]) }}"
                                        data-ajax-link
                                        rel="nofollow"
                                        class="sp-open-btn sp-open-btn--solid">
                                        Xem sản phẩm shop <x-ui-icon name="arrow" />
                                    </a>
                                @endif
                                @if (is_string($shopOpenUrl) && str_starts_with($shopOpenUrl, 'https://'))
                                    <a href="{{ $shopOpenUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-open-btn sp-open-btn--standalone">
                                        Mở Shopee <x-ui-icon name="external" />
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            @if ($feed['ok'] && ! empty($feed['items']))
                <nav class="deals-pagination" data-ajax-pagination aria-label="Phân trang ưu đãi">
                        @if ($page > 1)<a href="{{ $dealsUrl(['page' => $page - 1]) }}" rel="nofollow" class="btn btn-secondary btn-sm sp-page-previous">Trang trước</a>@endif
                        @if ($feed['has_next_page'] && $page < 50)<a href="{{ $dealsUrl(['page' => $page + 1]) }}" rel="nofollow" class="btn btn-secondary" data-deals-more>Xem thêm {{ $isProductGrid ? 'sản phẩm' : 'ưu đãi' }}</a>
                        @else<span class="deals-page-indicator">Đã đến cuối danh sách</span>@endif
                    </nav>
            @endif
        @endif
        </div>
    @endif
@endif

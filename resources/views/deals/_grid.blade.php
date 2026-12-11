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
        + (int) ($commMin !== null)
        + (int) ($ratingMin !== null);
@endphp

@if (! $isConfigured)
    <x-empty-state
        icon="spark"
        title="Tính năng Săn deal chưa được kích hoạt"
        description="Cần cấu hình AddLiveTag API Key trong trang quản trị để tải danh sách sản phẩm và chiến dịch Shopee hoàn tiền cao."
        :action-label="$isAdmin ? 'Mở Cài đặt hệ thống' : 'Về trang Đổi link'"
        :action-href="$isAdmin ? route('filament.admin.pages.manage-settings') : route('converter.index')"
    />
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
            @if ($ratingMin !== null)
                <input type="hidden" name="rating_min" value="{{ $ratingMin }}">
            @endif

            <div class="sp-search-field">
                <x-ui-icon name="search" class="sp-search-icon" />
                <input type="search" name="q" value="{{ $keyword }}" maxlength="120"
                    placeholder="{{ $tab === 'shops' ? 'Tìm tên thương hiệu / shop Shopee...' : ($tab === 'campaigns' ? 'Tìm chiến dịch ưu đãi Shopee...' : 'Tìm sản phẩm Shopee hoàn tiền cao...') }}"
                    aria-label="Tìm kiếm ưu đãi Shopee"
                    class="sp-search-input">
                @if ($keyword !== '')
                    <a href="{{ $dealsUrl(['q' => null]) }}" data-ajax-link class="sp-search-clear" aria-label="Xóa từ khóa tìm kiếm">
                        <x-ui-icon name="close" />
                    </a>
                @endif
            </div>
            <button type="submit" class="sp-search-btn">
                <x-ui-icon name="search" /> <span>Tìm</span>
            </button>
        </form>
    @endif

    @if ($effectiveKind === 'shop_products' && $feed['ok'])
        <div class="deals-shop-banner">
            <div>
                <p class="deals-shop-eyebrow">Sản phẩm hoàn cao của gian hàng</p>
                <h2>{{ $feed['shop_name'] ?: 'Shop #'.$shopId }}</h2>
            </div>
            <a href="{{ route('deals.index', ['tab' => 'shops']) }}" data-ajax-link class="btn btn-secondary btn-sm">
                ← Quay lại danh sách Shop
            </a>
        </div>
    @endif

    @if ($isProductGrid)
        <div class="sp-storefront">
            {{-- Desktop Left Sidebar (Shopee Search Filters) --}}
            <aside class="sp-sidebar" aria-label="Bộ lọc tìm kiếm">
                <div class="sp-side-block">
                    <h2 class="sp-side-heading">
                        <x-ui-icon name="filter" /> BỘ LỌC TÌM KIẾM
                    </h2>

                    <div class="sp-filter-group">
                        <p class="sp-filter-title">Khoảng Giá</p>
                        <form method="GET" action="{{ route('deals.index') }}" class="sp-price-form">
                            @if ($tab !== 'products')
                                <input type="hidden" name="tab" value="{{ $tab }}">
                            @endif
                            @if ($activeCategory)
                                <input type="hidden" name="category" value="{{ $activeCategory['slug'] }}">
                            @endif
                            @if ($keyword !== '')
                                <input type="hidden" name="q" value="{{ $keyword }}">
                            @endif
                            @if ($sortKey !== '1')
                                <input type="hidden" name="sort" value="{{ $sortKey }}">
                            @endif
                            @if ($shopId > 0)
                                <input type="hidden" name="shop_id" value="{{ $shopId }}">
                            @endif
                            @if ($commMin !== null)
                                <input type="hidden" name="comm_min" value="{{ $commMin }}">
                            @endif
                            @if ($ratingMin !== null)
                                <input type="hidden" name="rating_min" value="{{ $ratingMin }}">
                            @endif

                            <div class="sp-price-inputs">
                                <input type="number" name="price_min" value="{{ $priceMin }}" min="0" step="1000" inputmode="numeric" placeholder="₫ TỪ" aria-label="Giá tối thiểu">
                                <span aria-hidden="true">–</span>
                                <input type="number" name="price_max" value="{{ $priceMax }}" min="0" step="1000" inputmode="numeric" placeholder="₫ ĐẾN" aria-label="Giá tối đa">
                            </div>
                            <button type="submit" class="sp-filter-apply">ÁP DỤNG</button>
                        </form>

                        <div class="sp-price-presets">
                            @foreach ($pricePresets as $preset)
                                @php($isPresetActive = $priceMin === $preset['min'] && $priceMax === $preset['max'])
                                <a href="{{ $dealsUrl(['price_min' => $isPresetActive ? null : $preset['min'], 'price_max' => $isPresetActive ? null : $preset['max']]) }}"
                                    data-ajax-link
                                    class="sp-preset-chip {{ $isPresetActive ? 'is-active' : '' }}">
                                    {{ $preset['label'] }}
                                </a>
                            @endforeach
                        </div>
                    </div>

                    <div class="sp-filter-group">
                        <p class="sp-filter-title">Mức Hoa Hồng</p>
                        <ul class="sp-check-list">
                            @foreach ([5, 10, 15] as $minPct)
                                @php($isCommActive = $commMin !== null && (float) $commMin === (float) $minPct)
                                <li>
                                    <a href="{{ $dealsUrl(['comm_min' => $isCommActive ? null : $minPct]) }}"
                                        data-ajax-link
                                        class="sp-check-link {{ $isCommActive ? 'is-active' : '' }}">
                                        <span class="sp-check-box" aria-hidden="true">@if ($isCommActive) ✓ @endif</span>
                                        <span>Từ {{ $minPct }}% trở lên</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="sp-filter-group">
                        <p class="sp-filter-title">Đánh Giá</p>
                        <ul class="sp-check-list">
                            @foreach ([4.8, 4.5] as $minRating)
                                @php($isRatingActive = $ratingMin !== null && (float) $ratingMin === (float) $minRating)
                                <li>
                                    <a href="{{ $dealsUrl(['rating_min' => $isRatingActive ? null : $minRating]) }}"
                                        data-ajax-link
                                        class="sp-check-link {{ $isRatingActive ? 'is-active' : '' }}">
                                        <span class="sp-check-box" aria-hidden="true">@if ($isRatingActive) ✓ @endif</span>
                                        <span>Từ {{ number_format($minRating, 1) }} ★ trở lên</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    @if ($hasAnyFilter)
                        <a href="{{ route('deals.index', array_filter(['tab' => $tab !== 'products' ? $tab : null, 'shop_id' => $shopId > 0 ? $shopId : null])) }}"
                            data-ajax-link
                            class="sp-filter-clear">
                            XÓA TẤT CẢ
                        </a>
                    @endif
                </div>
            </aside>

            {{-- Right Main Content Column --}}
            <div class="sp-main">
                {{-- Mobile/Tablet Filter Drawer Disclosure --}}
                <details class="sp-mobile-filter">
                    <summary>
                        <span class="sp-mobile-filter-title">
                            <x-ui-icon name="filter" />
                            <span>Bộ lọc tìm kiếm</span>
                            @if ($activeFilterCount > 0)
                                <span class="sp-filter-count num-tabular">{{ $activeFilterCount }}</span>
                            @endif
                        </span>
                        <x-ui-icon name="chevron" class="sp-mobile-filter-chevron" />
                    </summary>
                    <div class="sp-mobile-filter-body">
                        <div class="sp-mobile-filter-row">
                            <span class="sp-mobile-filter-label">Khoảng giá</span>
                            <div class="sp-price-presets">
                                @foreach ($pricePresets as $preset)
                                    @php($isPresetActive = $priceMin === $preset['min'] && $priceMax === $preset['max'])
                                    <a href="{{ $dealsUrl(['price_min' => $isPresetActive ? null : $preset['min'], 'price_max' => $isPresetActive ? null : $preset['max']]) }}"
                                        data-ajax-link
                                        class="sp-preset-chip {{ $isPresetActive ? 'is-active' : '' }}">
                                        {{ $preset['label'] }}
                                    </a>
                                @endforeach
                            </div>
                        </div>
                        <div class="sp-mobile-filter-row">
                            <span class="sp-mobile-filter-label">Hoa hồng &amp; Đánh giá</span>
                            <div class="sp-price-presets">
                                @foreach ([5, 10, 15] as $minPct)
                                    @php($isCommActive = $commMin !== null && (float) $commMin === (float) $minPct)
                                    <a href="{{ $dealsUrl(['comm_min' => $isCommActive ? null : $minPct]) }}"
                                        data-ajax-link
                                        class="sp-preset-chip {{ $isCommActive ? 'is-active' : '' }}">
                                        HH ≥ {{ $minPct }}%
                                    </a>
                                @endforeach
                                @php($isRating45 = $ratingMin !== null && (float) $ratingMin === 4.5)
                                <a href="{{ $dealsUrl(['rating_min' => $isRating45 ? null : 4.5]) }}"
                                    data-ajax-link
                                    class="sp-preset-chip {{ $isRating45 ? 'is-active' : '' }}">
                                    Từ 4.5 ★
                                </a>
                            </div>
                        </div>
                        @if ($hasAnyFilter)
                            <a href="{{ route('deals.index', array_filter(['tab' => $tab !== 'products' ? $tab : null, 'shop_id' => $shopId > 0 ? $shopId : null])) }}"
                                data-ajax-link
                                class="sp-filter-clear">
                                Xóa tất cả bộ lọc
                            </a>
                        @endif
                    </div>
                </details>

                {{-- Shopee Gray Sort Bar --}}
                <div class="sp-sort-bar" aria-label="Sắp xếp sản phẩm">
                    <span class="sp-sort-label">Sắp xếp theo</span>
                    <div class="sp-sort-buttons">
                        @foreach ([
                            ['1', 'Phổ Biến'],
                            ['2', 'Hoa Hồng Cao'],
                            ['5', 'Bán Chạy'],
                        ] as [$sVal, $sLabel])
                            <a href="{{ $dealsUrl(['sort' => $sVal === '1' ? null : $sVal]) }}"
                                data-ajax-link
                                class="sp-sort-btn"
                                data-active="{{ $sortKey === $sVal ? 'true' : 'false' }}"
                                @if ($sortKey === $sVal) aria-current="true" @endif>
                                {{ $sLabel }}
                            </a>
                        @endforeach

                        <select class="sp-sort-select" data-deals-sort-select aria-label="Sắp xếp theo giá">
                            <option value="{{ $dealsUrl(['sort' => null]) }}" @selected(! in_array($sortKey, ['price_asc', 'price_desc'], true))>Giá</option>
                            <option value="{{ $dealsUrl(['sort' => 'price_asc']) }}" @selected($sortKey === 'price_asc')>Giá: Thấp đến Cao</option>
                            <option value="{{ $dealsUrl(['sort' => 'price_desc']) }}" @selected($sortKey === 'price_desc')>Giá: Cao đến Thấp</option>
                        </select>
                    </div>

                    <div class="sp-mini-pager" data-ajax-pagination>
                        <span class="sp-mini-page num-tabular">Trang <strong>{{ $page }}</strong></span>
                        <div class="sp-mini-arrows">
                            @if ($page > 1)
                                <a href="{{ $dealsUrl(['page' => $page - 1]) }}" class="sp-mini-btn" aria-label="Trang trước">
                                    <x-ui-icon name="chevron-left" />
                                </a>
                            @else
                                <span class="sp-mini-btn is-disabled" aria-disabled="true">
                                    <x-ui-icon name="chevron-left" />
                                </span>
                            @endif

                            @if ($feed['has_next_page'])
                                <a href="{{ $dealsUrl(['page' => $page + 1]) }}" class="sp-mini-btn" aria-label="Trang sau">
                                    <x-ui-icon name="chevron-right" />
                                </a>
                            @else
                                <span class="sp-mini-btn is-disabled" aria-disabled="true">
                                    <x-ui-icon name="chevron-right" />
                                </span>
                            @endif
                        </div>
                    </div>
                </div>

                @if ($hasAnyFilter)
                    <div class="sp-active-pills" aria-label="Bộ lọc đang áp dụng">
                        @if ($activeCategory)
                            <a href="{{ $dealsUrl(['category' => null]) }}" data-ajax-link class="sp-active-pill">
                                {{ $activeCategory['label'] }} <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($keyword !== '')
                            <a href="{{ $dealsUrl(['q' => null]) }}" data-ajax-link class="sp-active-pill">
                                “{{ $keyword }}” <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($priceMin !== null || $priceMax !== null)
                            <a href="{{ $dealsUrl(['price_min' => null, 'price_max' => null]) }}" data-ajax-link class="sp-active-pill num-tabular">
                                Giá: {{ $priceMin ? number_format($priceMin, 0, ',', '.').'đ' : '0đ' }} – {{ $priceMax ? number_format($priceMax, 0, ',', '.').'đ' : '∞' }} <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($commMin !== null)
                            <a href="{{ $dealsUrl(['comm_min' => null]) }}" data-ajax-link class="sp-active-pill num-tabular">
                                HH ≥ {{ rtrim(rtrim(number_format($commMin, 1, ',', ''), '0'), ',') }}% <span aria-hidden="true">×</span>
                            </a>
                        @endif
                        @if ($ratingMin !== null)
                            <a href="{{ $dealsUrl(['rating_min' => null]) }}" data-ajax-link class="sp-active-pill num-tabular">
                                ≥ {{ number_format($ratingMin, 1) }} ★ <span aria-hidden="true">×</span>
                            </a>
                        @endif
                    </div>
                @endif

                @if (! $feed['ok'])
                    <div class="deals-notice deals-notice--error" role="alert">
                        <x-ui-icon name="alert" />
                        <div>
                            <strong>Chưa tải được danh sách ưu đãi</strong>
                            <p>{{ $feed['error'] ?? 'Hệ thống dữ liệu tạm thời gián đoạn. Vui lòng thử lại sau giây lát.' }}</p>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm" data-ajax-retry="{{ request()->fullUrl() }}" data-ajax-target="deals">
                            <x-ui-icon name="refresh" /> Thử lại
                        </button>
                    </div>
                @else
                    @if (! empty($feed['warning']))
                        <p class="deals-stale-note">{{ $feed['warning'] }}</p>
                    @endif

                    @if (empty($feed['items']))
                        <x-empty-state
                            icon="search"
                            title="Không tìm thấy sản phẩm phù hợp"
                            description="{{ $hasAnyFilter ? 'Thử nới lỏng khoảng giá, mức hoa hồng hoặc xóa bộ lọc để xem thêm nhiều deal hoàn cao.' : 'Hiện chưa có dữ liệu trong mục này. Bạn có thể chuyển danh mục hoặc dán trực tiếp link sản phẩm Shopee.' }}"
                            :action-label="$hasAnyFilter ? 'Xóa bộ lọc' : 'Về trang Đổi link'"
                            :action-href="$hasAnyFilter ? route('deals.index', array_filter(['tab' => $tab !== 'products' ? $tab : null, 'shop_id' => $shopId > 0 ? $shopId : null])) : route('converter.index')"
                        />
                    @else
                        <div class="sp-grid">
                            @foreach ($feed['items'] as $product)
                                <article class="sp-card" data-deal-card>
                                    @if ($product['go_url'])
                                        <a href="{{ $product['go_url'] }}"
                                            target="_blank"
                                            rel="noopener noreferrer nofollow sponsored"
                                            class="sp-card-link"
                                            data-deal-go>
                                    @else
                                        <div class="sp-card-link">
                                    @endif
                                        <div class="sp-card-media">
                                            @if ($product['image'])
                                                <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" loading="lazy" decoding="async" class="sp-card-img">
                                            @else
                                                <div class="sp-card-fallback"><x-ui-icon name="box" /></div>
                                            @endif

                                            @if ($product['is_high_comm'])
                                                <span class="sp-card-flag">Hoàn cao</span>
                                            @endif

                                            @if ($product['commission_label'])
                                                <span class="sp-card-rate num-tabular">HH {{ $product['commission_label'] }}</span>
                                            @endif
                                        </div>

                                        <div class="sp-card-body">
                                            <h3 class="sp-card-title" title="{{ $product['name'] }}">
                                                @if (! empty($product['is_favorite']))
                                                    <span class="sp-inline-badge">Yêu thích</span>
                                                @endif
                                                {{ $product['name'] ?: 'Sản phẩm Shopee #'.$product['item_id'] }}
                                            </h3>

                                            <div class="sp-card-tags">
                                                @if ($product['estimated_cashback_vnd'] > 0)
                                                    <span class="sp-cashback-tag num-tabular">Hoàn ~{{ number_format((int) $product['estimated_cashback_vnd'], 0, ',', '.') }}đ</span>
                                                @elseif ($product['shop_name'])
                                                    <span class="sp-shop-tag">{{ $product['shop_name'] }}</span>
                                                @endif
                                            </div>

                                            <div class="sp-card-meta">
                                                @if ($product['price_vnd'] > 0)
                                                    <strong class="sp-price num-tabular">
                                                        <span class="sp-currency">₫</span>{{ number_format((int) $product['price_vnd'], 0, ',', '.') }}
                                                    </strong>
                                                @else
                                                    <strong class="sp-price sp-price--muted">Xem giá</strong>
                                                @endif

                                                @if ($product['sales_compact'])
                                                    <span class="sp-sold num-tabular">Đã bán {{ $product['sales_compact'] }}</span>
                                                @elseif ($product['rating'] > 0)
                                                    <span class="sp-sold num-tabular">★ {{ number_format((float) $product['rating'], 1) }}</span>
                                                @endif
                                            </div>
                                        </div>
                                    @if ($product['go_url'])
                                        </a>
                                    @else
                                        </div>
                                    @endif

                                    @if ($product['go_url'])
                                        <div class="sp-card-foot">
                                            <a href="{{ $product['go_url'] }}"
                                                target="_blank"
                                                rel="noopener noreferrer nofollow sponsored"
                                                class="sp-open-btn"
                                                data-deal-go>
                                                <span data-deal-go-label>Mở Shopee</span>
                                                <x-ui-icon name="external" />
                                            </a>
                                            <button type="button"
                                                class="sp-copy-btn"
                                                data-deal-copy-go="{{ $product['go_url'] }}"
                                                aria-label="Sao chép link hoàn tiền"
                                                title="Sao chép link hoàn tiền">
                                                <x-ui-icon name="copy" />
                                            </button>
                                        </div>
                                    @endif
                                </article>
                            @endforeach
                        </div>
                    @endif
                @endif

                @if ($feed['ok'] && ($page > 1 || $feed['has_next_page']))
                    <nav class="deals-pagination" data-ajax-pagination aria-label="Phân trang ưu đãi">
                        @if ($page > 1)
                            <a href="{{ $dealsUrl(['page' => $page - 1]) }}" class="btn btn-secondary btn-sm">← Trang trước</a>
                        @else
                            <span class="btn btn-ghost btn-sm deals-page-disabled" aria-disabled="true">← Trang trước</span>
                        @endif
                        <span class="deals-page-indicator num-tabular">Trang {{ $page }}</span>
                        @if ($feed['has_next_page'])
                            <a href="{{ $dealsUrl(['page' => $page + 1]) }}" class="btn btn-secondary btn-sm">Trang sau →</a>
                        @else
                            <span class="btn btn-ghost btn-sm deals-page-disabled" aria-disabled="true">Trang sau →</span>
                        @endif
                    </nav>
                @endif
            </div>
        </div>
    @else
        {{-- Campaigns & Shops Tabs (unified Shopee sort bar + Voucher-Ticket / Brand layout) --}}
        <div class="sp-sort-bar sp-sort-bar--standalone" aria-label="Sắp xếp ưu đãi">
            <span class="sp-sort-label">Sắp xếp theo</span>
            <div class="sp-sort-buttons">
                @foreach ([
                    ['1', 'Phổ Biến'],
                    ['2', 'Hoa Hồng Cao'],
                ] as [$sVal, $sLabel])
                    <a href="{{ $dealsUrl(['sort' => $sVal === '1' ? null : $sVal]) }}"
                        data-ajax-link
                        class="sp-sort-btn"
                        data-active="{{ $sortKey === $sVal ? 'true' : 'false' }}"
                        @if ($sortKey === $sVal) aria-current="true" @endif>
                        {{ $sLabel }}
                    </a>
                @endforeach
            </div>
            <div class="sp-mini-pager" data-ajax-pagination>
                <span class="sp-mini-page num-tabular">Trang <strong>{{ $page }}</strong></span>
                <div class="sp-mini-arrows">
                    @if ($page > 1)
                        <a href="{{ $dealsUrl(['page' => $page - 1]) }}" class="sp-mini-btn" aria-label="Trang trước">
                            <x-ui-icon name="chevron-left" />
                        </a>
                    @else
                        <span class="sp-mini-btn is-disabled" aria-disabled="true">
                            <x-ui-icon name="chevron-left" />
                        </span>
                    @endif
                    @if ($feed['has_next_page'])
                        <a href="{{ $dealsUrl(['page' => $page + 1]) }}" class="sp-mini-btn" aria-label="Trang sau">
                            <x-ui-icon name="chevron-right" />
                        </a>
                    @else
                        <span class="sp-mini-btn is-disabled" aria-disabled="true">
                            <x-ui-icon name="chevron-right" />
                        </span>
                    @endif
                </div>
            </div>
        </div>

        @if (! $feed['ok'])
            <div class="deals-notice deals-notice--error" role="alert">
                <x-ui-icon name="alert" />
                <div>
                    <strong>Chưa tải được danh sách ưu đãi</strong>
                    <p>{{ $feed['error'] ?? 'Hệ thống dữ liệu tạm thời gián đoạn. Vui lòng thử lại sau giây lát.' }}</p>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-ajax-retry="{{ request()->fullUrl() }}" data-ajax-target="deals">
                    <x-ui-icon name="refresh" /> Thử lại
                </button>
            </div>
        @else
            @if (! empty($feed['warning']))
                <p class="deals-stale-note">{{ $feed['warning'] }}</p>
            @endif

            @if (empty($feed['items']))
                <x-empty-state
                    icon="search"
                    title="Không tìm thấy ưu đãi phù hợp"
                    description="{{ $keyword !== '' ? 'Thử từ khóa khác ngắn gọn hơn hoặc xóa bộ lọc để xem toàn bộ ưu đãi nổi bật.' : 'Hiện chưa có dữ liệu trong mục này. Bạn có thể chuyển tab khác hoặc dán trực tiếp link sản phẩm Shopee.' }}"
                    :action-label="$keyword !== '' ? 'Xem tất cả' : 'Về trang Đổi link'"
                    :action-href="$keyword !== '' ? route('deals.index', ['tab' => $tab]) : route('converter.index')"
                />
            @elseif ($effectiveKind === 'shopee')
                <div class="sp-campaign-grid">
                    @foreach ($feed['items'] as $offer)
                        @php($targetUrl = $offer['open_url'] ?? $offer['link'])
                        <article class="sp-ticket">
                            <div class="sp-ticket-stub">
                                <div class="sp-ticket-icon-box">
                                    @if ($offer['image'])
                                        <img src="{{ $offer['image'] }}" alt="" loading="lazy" decoding="async" class="sp-ticket-img">
                                    @else
                                        <x-ui-icon name="tag" />
                                    @endif
                                </div>
                                @if ($offer['commission_label'])
                                    <span class="sp-ticket-rate num-tabular">HH tới {{ $offer['commission_label'] }}</span>
                                @else
                                    <span class="sp-ticket-rate">Ưu đãi</span>
                                @endif
                            </div>

                            <div class="sp-ticket-body">
                                <div class="sp-ticket-top">
                                    <span class="sp-ticket-cat">{{ $offer['campaign_badge'] ?? 'Chiến dịch Shopee' }}</span>
                                    @if ($offer['end_time'])
                                        <span class="sp-ticket-date num-tabular">
                                            HSD: {{ \Carbon\Carbon::createFromTimestamp($offer['end_time'], 'Asia/Ho_Chi_Minh')->format('d/m/Y') }}
                                        </span>
                                    @endif
                                </div>

                                <h3 class="sp-ticket-title" title="{{ $offer['name'] }}">
                                    {{ ($offer['campaign_display_name'] ?? '') !== '' ? $offer['campaign_display_name'] : ($offer['name'] ?: 'Chiến dịch ưu đãi Shopee') }}
                                </h3>

                                <div class="sp-ticket-foot">
                                    <span class="sp-ticket-cashback num-tabular">
                                        @if (! empty($offer['days_left']))
                                            Còn {{ $offer['days_left'] }} ngày
                                        @elseif ($isAdmin)
                                            Hoàn {{ $cashbackRate }}% HH
                                        @else
                                            Hoàn tiền tự động
                                        @endif
                                    </span>

                                    @if ($targetUrl)
                                        <div class="sp-ticket-actions">
                                            <a href="{{ $targetUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-ticket-open">
                                                Mở Shopee <x-ui-icon name="external" />
                                            </a>
                                            <button type="button"
                                                class="sp-ticket-copy"
                                                data-copy-text="{{ $targetUrl }}"
                                                data-copy-toast="Đã sao chép link chiến dịch hoàn tiền!"
                                                aria-label="Sao chép link chiến dịch"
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
                        @php($shopOpenUrl = $shop['open_url'] ?? $shop['link'])
                        <article class="sp-shop-card">
                            <div class="sp-shop-top">
                                <div class="sp-shop-avatar">
                                    @if ($shop['image'])
                                        <img src="{{ $shop['image'] }}" alt="" width="56" height="56" loading="lazy" decoding="async">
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
                                        @if ($shop['remaining_budget'] !== null)
                                            <span>Ngân sách: {{ number_format((int) $shop['remaining_budget'], 0, ',', '.') }}</span>
                                        @endif
                                    </p>
                                </div>
                                @if ($shop['commission_label'])
                                    <span class="sp-shop-comm num-tabular">HH {{ $shop['commission_label'] }}</span>
                                @endif
                            </div>

                            <div class="sp-shop-foot">
                                @if ($shop['shop_id'])
                                    <a href="{{ route('deals.index', ['tab' => 'shops', 'shop_id' => $shop['shop_id']]) }}"
                                        data-ajax-link
                                        class="sp-open-btn sp-open-btn--solid">
                                        Xem sản phẩm shop <x-ui-icon name="arrow" />
                                    </a>
                                @endif
                                @if ($shopOpenUrl)
                                    <a href="{{ $shopOpenUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-open-btn sp-open-btn--standalone">
                                        Mở Shopee <x-ui-icon name="external" />
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            @if ($page > 1 || $feed['has_next_page'])
                <nav class="deals-pagination" data-ajax-pagination aria-label="Phân trang ưu đãi">
                    @if ($page > 1)
                        <a href="{{ $dealsUrl(['page' => $page - 1]) }}" class="btn btn-secondary btn-sm">← Trang trước</a>
                    @else
                        <span class="btn btn-ghost btn-sm deals-page-disabled" aria-disabled="true">← Trang trước</span>
                    @endif
                    <span class="deals-page-indicator num-tabular">Trang {{ $page }}</span>
                    @if ($feed['has_next_page'])
                        <a href="{{ $dealsUrl(['page' => $page + 1]) }}" class="btn btn-secondary btn-sm">Trang sau →</a>
                    @else
                        <span class="btn btn-ghost btn-sm deals-page-disabled" aria-disabled="true">Trang sau →</span>
                    @endif
                </nav>
            @endif
        @endif
    @endif
@endif

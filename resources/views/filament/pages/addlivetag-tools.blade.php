@php
    $altTabs = [
        'market' => 'Phân tích thị trường',
        'live' => 'Gợi ý giỏ Shopee Live',
        'batch' => 'Tra cứu hàng loạt (tối đa 100 SP)',
    ];
@endphp

<x-filament-panels::page>
    <div class="alt-tools-page" x-data="{
        async copyText(text) {
            if (!text) return false;
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                    return true;
                }
            } catch {}
            try {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                const ok = document.execCommand('copy');
                ta.remove();
                return ok;
            } catch {
                return false;
            }
        }
    }">
        @if (! $isConfigured)
            <x-filament::section heading="Chưa cấu hình nguồn dữ liệu Shopee" description="Vào Cài đặt hệ thống → API Shopee để dán khóa API hoặc kết nối phiên Shopee trước khi sử dụng bộ công cụ này.">
                <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl(['section' => 'shopee'])" :spa-mode="true" color="primary">
                    Mở cài đặt API Shopee
                </x-filament::button>
            </x-filament::section>
        @else
            <div
                class="alt-tabs"
                role="tablist"
                aria-label="Công cụ Shopee"
                x-data="{
                    onTabKeydown(e) {
                        const tabs = Array.from($el.querySelectorAll('[role=tab]:not(:disabled)'));
                        const idx = tabs.indexOf(e.target);
                        if (idx === -1) return;
                        let next = null;
                        if (e.key === 'ArrowRight') next = (idx + 1) % tabs.length;
                        else if (e.key === 'ArrowLeft') next = (idx - 1 + tabs.length) % tabs.length;
                        else if (e.key === 'Home') next = 0;
                        else if (e.key === 'End') next = tabs.length - 1;
                        if (next !== null) {
                            e.preventDefault();
                            tabs[next].focus();
                            tabs[next].click();
                        }
                    }
                }"
                x-on:keydown="onTabKeydown($event)"
            >
                @foreach ($altTabs as $tabKey => $tabLabel)
                    <button
                        type="button"
                        role="tab"
                        id="alt-tab-{{ $tabKey }}"
                        aria-controls="alt-tabpanel"
                        aria-selected="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === $tabKey ? '0' : '-1' }}"
                        wire:click="setTab('{{ $tabKey }}')"
                        wire:loading.attr="disabled"
                        wire:target="runMarketSearch,runLiveCartSuggest,runBatchLookup,retryBatchPending,resetMarketFilters,resetLiveFilters,resetBatchFilters"
                        class="alt-tab admin-retain-tab-text {{ $activeTab === $tabKey ? 'is-active' : '' }}"
                    >
                        <span class="admin-btn-inline">
                            <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="setTab('{{ $tabKey }}')" aria-hidden="true"></span>
                            <span class="admin-btn-inline__label">{{ $tabLabel }}</span>
                        </span>
                    </button>
                @endforeach
            </div>

            <div
                role="tabpanel"
                id="alt-tabpanel"
                aria-labelledby="alt-tab-{{ $activeTab }}"
                class="admin-loading-shell"
                wire:loading.attr="aria-busy"
                wire:target="setTab,runMarketSearch,runLiveCartSuggest,runBatchLookup,retryBatchPending"
            >
                <span class="fi-sr-only" role="status" wire:loading.delay.short wire:target="setTab">Đang mở công cụ.</span>
                <div class="alt-tools-page" wire:loading.attr="inert" wire:target="setTab">
                    {{-- TAB 1: MARKET SEARCH --}}
                    @if ($activeTab === 'market')
                        <x-filament::section heading="Phân tích thị trường Shopee theo từ khóa" description="Doanh thu, mức cạnh tranh, điểm đại dương xanh và sản phẩm nổi bật theo từ khóa.">
                            <form wire:submit="runMarketSearch" class="alt-form admin-task-form">
                                <div class="alt-filter-grid">
                                    <label class="alt-field alt-field--wide">
                                        <span>Từ khóa sản phẩm</span>
                                        <input type="text" wire:model="marketQuery" required maxlength="200" placeholder="VD: áo mưa" class="alt-input">
                                    </label>
                                </div>
                                @php
                                    $marketAdvanced = collect([$marketSort !== 'revenue_all', $marketPriceMin !== null, $marketPriceMax !== null, $marketCommMin !== null, $marketSalesMin !== null, $marketLimit !== 50, $marketIncludeGifts])->filter()->count();
                                @endphp
                                <details class="admin-tool-advanced" @if($marketAdvanced) open @endif x-data x-on:invalid.capture="$el.open = true">
                                    <summary><span class="admin-tool-advanced-copy"><span>Bộ lọc bổ sung</span><span class="admin-tool-advanced-meta">{{ $marketAdvanced ? $marketAdvanced.' thay đổi đang dùng' : 'Mặc định · Doanh thu tổng · 50 SP' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                    <div class="admin-tool-advanced-body alt-filter-grid">
                                    <label class="alt-field">
                                        <span>Sắp xếp theo</span>
                                        <span class="admin-tool-select-control">
                                            <select wire:model="marketSort" class="alt-input">
                                                <option value="revenue_all">Doanh thu tổng</option>
                                                <option value="revenue_30d">Doanh thu 30 ngày</option>
                                                <option value="sales">Lượt bán lũy kế</option>
                                                <option value="sold_30d">Lượt bán 30 ngày</option>
                                                <option value="comm_rate">Hoa hồng % cao nhất</option>
                                                <option value="growth">Tăng trưởng 7 ngày / 30 ngày</option>
                                                <option value="rating_star">Đánh giá sao</option>
                                                <option value="price">Giá bán</option>
                                            </select>
                                            <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                        </span>
                                    </label>
                                    <label class="alt-field">
                                        <span>Giá từ (VNĐ)</span>
                                        <input type="number" wire:model="marketPriceMin" min="0" placeholder="0" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Giá đến (VNĐ)</span>
                                        <input type="number" wire:model="marketPriceMax" min="0" placeholder="Không giới hạn" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Hoa hồng tối thiểu (%)</span>
                                        <input type="number" wire:model="marketCommMin" min="0" max="80" step="0.5" placeholder="VD: 10" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Lượt bán tối thiểu</span>
                                        <input type="number" wire:model="marketSalesMin" min="0" placeholder="VD: 50" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Số sản phẩm trả về</span>
                                        <span class="admin-tool-select-control">
                                            <select wire:model="marketLimit" class="alt-input">
                                                <option value="20">20 sản phẩm</option>
                                                <option value="50">50 sản phẩm</option>
                                                <option value="100">100 sản phẩm</option>
                                            </select>
                                            <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                        </span>
                                    </label>
                                        <label class="alt-checkbox alt-field--wide">
                                            <input type="checkbox" wire:model="marketIncludeGifts">
                                            <span>Tính cả sản phẩm quà tặng không bán riêng</span>
                                        </label>
                                    </div>
                                </details>

                                <div class="alt-form-footer">
                                    <x-filament::button
                                        type="submit"
                                        color="primary"
                                        icon="heroicon-o-magnifying-glass"
                                        :loading-indicator="false"
                                        wire:loading.attr="disabled"
                                        wire:target="runMarketSearch,resetMarketFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runMarketSearch">
                                            <span class="admin-btn-inline__label">Phân tích thị trường</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </x-filament::button>
                                </div>
                            </form>
                        </x-filament::section>

                        @if ($marketError)
                            <div class="admin-error-banner" role="alert">
                                <div class="admin-error-banner__body">
                                    <strong>Không tải được dữ liệu thị trường</strong>
                                    <span>{{ $marketError }}</span>
                                </div>
                                <button
                                    type="button"
                                    class="admin-error-banner__retry"
                                    wire:click="runMarketSearch"
                                    wire:loading.attr="disabled"
                                    wire:target="runMarketSearch,resetMarketFilters"
                                >
                                    <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runMarketSearch">
                                        <span class="admin-btn-inline__label">Thử lại</span>
                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                    </span>
                                </button>
                            </div>
                        @endif

                        <div class="admin-loading-shell" wire:loading.attr="aria-busy" wire:target="runMarketSearch">
                            @if ($marketResult === null)
                                <div wire:loading.delay.default wire:target="runMarketSearch" aria-hidden="true">
                                    <x-filament::section heading="Đang phân tích thị trường…">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 6; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm" style="margin-top: 0.25rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem; margin-top: 1rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </x-filament::section>
                                </div>
                            @else
                                <div class="admin-loading-overlay" wire:loading.flex.delay.default wire:target="runMarketSearch" aria-hidden="true">
                                    <div class="admin-skeleton-block" style="display: grid; gap: 1rem; width: 100%; padding: 1.25rem;">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 6; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </div>
                                </div>

                                @php
                                    $m = $marketResult['market'] ?? [];
                                    $l30 = $marketResult['last30Days'] ?? [];
                                    $gifts = $marketResult['giftsExcluded'] ?? [];
                                    $qInfo = $marketResult['query'] ?? [];
                                    $hhi = (float) ($m['hhi'] ?? 0);
                                    $hhiLabel = $hhi < 0.15 ? 'Phân tán (dễ vào)' : ($hhi < 0.25 ? 'Trung bình' : 'Tập trung cao');
                                    $blueScore = round((float) ($m['blueOceanScore'] ?? 0), 1);
                                @endphp
                                <div wire:loading.class="admin-loading-dim" wire:target="runMarketSearch">
                                    <x-filament::section heading="Tổng quan thị trường: {{ $qInfo['raw'] ?? $marketQuery }}">
                                        <div class="alt-kpi-strip">
                                            <div class="alt-kpi">
                                                <span>Tổng sản phẩm / Shop</span>
                                                <strong>{{ number_format((int) ($m['totalProducts'] ?? 0)) }} SP · {{ number_format((int) ($m['totalShops'] ?? 0)) }} shop</strong>
                                                <small>Tỷ lệ có đơn: {{ number_format(((float) ($m['sellThroughRate'] ?? 0)) * 100, 1) }}%</small>
                                            </div>
                                            <div class="alt-kpi">
                                                <span>Doanh thu lũy kế</span>
                                                <strong>{{ number_format((float) ($m['totalRevenue'] ?? 0), 0, ',', '.') }}đ</strong>
                                                <small>{{ number_format((int) ($m['totalSold'] ?? 0)) }} lượt bán</small>
                                            </div>
                                            <div class="alt-kpi">
                                                <span>Giá TB / Khoảng giá</span>
                                                <strong>{{ number_format((float) ($m['avgPrice'] ?? 0), 0, ',', '.') }}đ</strong>
                                                <small>{{ number_format((float) ($m['minPrice'] ?? 0), 0, ',', '.') }}đ – {{ number_format((float) ($m['maxPrice'] ?? 0), 0, ',', '.') }}đ</small>
                                            </div>
                                            <div class="alt-kpi">
                                                <span>Hoa hồng TB / Cao nhất</span>
                                                <strong>{{ number_format(((float) ($m['avgCommissionRate'] ?? 0)) * 100, 1) }}% · Tối đa {{ number_format(((float) ($m['maxCommissionRate'] ?? 0)) * 100, 1) }}%</strong>
                                                <small>Mức tập trung HHI {{ number_format($hhi, 4) }} ({{ $hhiLabel }}) · HHI thấp dễ tham gia hơn.</small>
                                            </div>
                                            <div class="alt-kpi alt-kpi--accent">
                                                <span>Điểm cơ hội (Blue Ocean)</span>
                                                <strong>{{ $blueScore }} / 100</strong>
                                                <div class="alt-meter"><div style="width: {{ min(100, max(0, $blueScore)) }}%"></div></div>
                                            </div>
                                            @if (! empty($l30))
                                                <div class="alt-kpi">
                                                    <span>30 ngày gần nhất</span>
                                                    <strong>{{ number_format((float) ($l30['totalRevenue'] ?? 0), 0, ',', '.') }}đ</strong>
                                                    <small>{{ number_format((int) ($l30['totalSold'] ?? 0)) }} bán · phủ {{ number_format(((float) ($l30['coverage'] ?? 0)) * 100, 1) }}%</small>
                                                </div>
                                            @endif
                                        </div>

                                        @if (! empty($gifts['applied']) && ! empty($gifts['products']))
                                            <p class="alt-muted-note" style="margin-top: 0.75rem;">
                                                Đã loại tự động <strong>{{ number_format((int) $gifts['products']) }}</strong> sản phẩm quà tặng không bán riêng khỏi tổng doanh thu ({{ number_format((float) ($gifts['revenue'] ?? 0), 0, ',', '.') }}đ).
                                            </p>
                                        @endif

                                        @if (! empty($marketResult['products']))
                                            <div class="alt-table-wrap" style="margin-top: 1rem;">
                                                <table class="alt-table">
                                                    <thead>
                                                        <tr>
                                                            <th scope="col">Sản phẩm</th>
                                                            <th scope="col" class="num">Giá</th>
                                                            <th scope="col" class="num">Hoa hồng %</th>
                                                            <th scope="col" class="num">Bán 7N / 30N</th>
                                                            <th scope="col" class="num">Tăng trưởng</th>
                                                            <th scope="col" class="num">Doanh thu 30N</th>
                                                            <th scope="col">Liên kết</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach ($marketResult['products'] as $p)
                                                            <tr>
                                                                <td>
                                                                    <div class="alt-prod-cell">
                                                                        @if (! empty($p['imageUrl']))
                                                                            <img src="{{ $p['imageUrl'] }}" alt="" width="40" height="40" loading="lazy">
                                                                        @else
                                                                            <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                            </span>
                                                                        @endif
                                                                        <div>
                                                                            <div class="alt-prod-name">{{ $p['productName'] ?? '-' }}</div>
                                                                            <div class="alt-prod-sub">{{ $p['shopName'] ?? '' }} @if(!empty($p['rating'])) · ★ {{ number_format((float) $p['rating'], 1) }} @endif</div>
                                                                        </div>
                                                                    </div>
                                                                </td>
                                                                <td class="num">{{ number_format((float) ($p['price'] ?? 0), 0, ',', '.') }}đ</td>
                                                                <td class="num"><strong>{{ number_format(((float) ($p['commissionRate'] ?? 0)) * 100, 1) }}%</strong></td>
                                                                <td class="num">{{ number_format((int) ($p['sold7d'] ?? 0)) }} / {{ number_format((int) ($p['sold30d'] ?? 0)) }}</td>
                                                                <td class="num">
                                                                    @php $g = (float) ($p['growth'] ?? 0); @endphp
                                                                    <span class="alt-badge {{ $g >= 1.2 ? 'alt-badge--ok' : 'alt-badge--neutral' }}">×{{ number_format($g, 2) }}</span>
                                                                </td>
                                                                <td class="num">{{ number_format((float) ($p['revenue30d'] ?? $p['revenueAll'] ?? 0), 0, ',', '.') }}đ</td>
                                                                <td>
                                                                    @if (! empty($p['productLink']))
                                                                        <a href="{{ $p['productLink'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở SP ↗</a>
                                                                    @endif
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        @else
                                            <div class="admin-empty-state" style="margin-top: 1rem;">
                                                <div class="admin-empty-state__icon" aria-hidden="true">
                                                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-6 w-6" />
                                                </div>
                                                <div class="admin-empty-state__title">Không tìm thấy sản phẩm phù hợp</div>
                                                <p class="admin-empty-state__desc">Thử mở rộng khoảng giá, giảm hoa hồng hoặc lượt bán tối thiểu rồi phân tích lại.</p>
                                                <div class="admin-empty-state__actions">
                                                    <x-filament::button
                                                        type="button"
                                                        color="gray"
                                                        size="sm"
                                                        icon="heroicon-o-arrow-uturn-left"
                                                        wire:click="resetMarketFilters"
                                                        wire:loading.attr="disabled"
                                                        wire:target="runMarketSearch,resetMarketFilters"
                                                    >
                                                        Đặt lại bộ lọc
                                                    </x-filament::button>
                                                </div>
                                            </div>
                                        @endif
                                    </x-filament::section>
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- TAB 2: LIVE CART SUGGEST --}}
                    @if ($activeTab === 'live')
                        <x-filament::section heading="Gợi ý sản phẩm gắn giỏ Shopee Live" description="Gợi ý sản phẩm bán chạy, tăng tốc hoặc hoa hồng cao; chia cụm ≤100 link cho giỏ Live.">
                            <form wire:submit="runLiveCartSuggest" class="alt-form admin-task-form">
                                <div class="alt-filter-grid">
                                    <label class="alt-field">
                                        <span>Chế độ gợi ý</span>
                                        <span class="admin-tool-select-control">
                                            <select wire:model="liveMode" class="alt-input">
                                                <option value="hot">Bán chạy nhất</option>
                                                <option value="rising">Đang tăng tốc nhanh</option>
                                                <option value="commission">Hoa hồng cao nhất</option>
                                            </select>
                                            <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                        </span>
                                    </label>
                                    <label class="alt-field alt-field--wide">
                                        <span>Từ khóa lọc (tùy chọn)</span>
                                        <input type="text" wire:model="liveQuery" maxlength="200" placeholder="Bỏ trống: toàn sàn" class="alt-input">
                                    </label>
                                </div>
                                @php
                                    $liveAdvanced = collect([$livePriceMin !== 20000, $livePriceMax !== null, $liveCommMin !== null, $liveLimit !== 50, $liveMaxPerShop !== 3])->filter()->count();
                                @endphp
                                <details class="admin-tool-advanced" @if($liveAdvanced) open @endif x-data x-on:invalid.capture="$el.open = true">
                                    <summary><span class="admin-tool-advanced-copy"><span>Bộ lọc bổ sung</span><span class="admin-tool-advanced-meta">{{ $liveAdvanced ? $liveAdvanced.' thay đổi đang dùng' : 'Mặc định · Từ 20.000đ · 50 SP · 3/shop' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                    <div class="admin-tool-advanced-body alt-filter-grid">
                                    <label class="alt-field">
                                        <span>Giá tối thiểu (VNĐ)</span>
                                        <input type="number" wire:model="livePriceMin" min="0" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Giá tối đa (VNĐ)</span>
                                        <input type="number" wire:model="livePriceMax" min="0" placeholder="Không giới hạn" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Hoa hồng tối thiểu (%)</span>
                                        <input type="number" wire:model="liveCommMin" min="0" max="80" step="0.5" placeholder="VD: 10" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Số sản phẩm</span>
                                        <span class="admin-tool-select-control">
                                            <select wire:model="liveLimit" class="alt-input">
                                                <option value="30">30 sản phẩm</option>
                                                <option value="50">50 sản phẩm</option>
                                                <option value="100">100 sản phẩm</option>
                                                <option value="200">200 sản phẩm</option>
                                            </select>
                                            <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                        </span>
                                    </label>
                                    <label class="alt-field">
                                        <span>Tối đa SP / 1 shop</span>
                                        <input type="number" wire:model="liveMaxPerShop" min="1" max="20" class="alt-input">
                                    </label>
                                    </div>
                                </details>

                                <div class="alt-form-footer">
                                    <span class="alt-muted-note">Dữ liệu giỏ Live được làm mới mỗi đêm (~04:30 giờ VN).</span>
                                    <x-filament::button
                                        type="submit"
                                        color="primary"
                                        icon="heroicon-o-bolt"
                                        :loading-indicator="false"
                                        wire:loading.attr="disabled"
                                        wire:target="runLiveCartSuggest,resetLiveFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runLiveCartSuggest">
                                            <span class="admin-btn-inline__label">Lấy danh sách giỏ Live</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </x-filament::button>
                                </div>
                            </form>
                        </x-filament::section>

                        @if ($liveError)
                            <div class="admin-error-banner" role="alert">
                                <div class="admin-error-banner__body">
                                    <strong>Không tải được gợi ý giỏ Shopee Live</strong>
                                    <span>{{ $liveError }}</span>
                                </div>
                                <button
                                    type="button"
                                    class="admin-error-banner__retry"
                                    wire:click="runLiveCartSuggest"
                                    wire:loading.attr="disabled"
                                    wire:target="runLiveCartSuggest,resetLiveFilters"
                                >
                                    <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runLiveCartSuggest">
                                        <span class="admin-btn-inline__label">Thử lại</span>
                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                    </span>
                                </button>
                            </div>
                        @endif

                        <div class="admin-loading-shell" wire:loading.attr="aria-busy" wire:target="runLiveCartSuggest">
                            @if ($liveResult === null)
                                <div wire:loading.delay.default wire:target="runLiveCartSuggest" aria-hidden="true">
                                    <x-filament::section heading="Đang tổng hợp danh sách giỏ Live…">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 4; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem; margin-top: 1rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </x-filament::section>
                                </div>
                            @else
                                <div class="admin-loading-overlay" wire:loading.flex.delay.default wire:target="runLiveCartSuggest" aria-hidden="true">
                                    <div class="admin-skeleton-block" style="display: grid; gap: 1rem; width: 100%; padding: 1.25rem;">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 4; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </div>
                                </div>

                                <div wire:loading.class="admin-loading-dim" wire:target="runLiveCartSuggest">
                                    <x-filament::section heading="Kết quả giỏ Shopee Live ({{ number_format((int) ($liveResult['count'] ?? 0)) }} sản phẩm · {{ number_format((int) ($liveResult['shops'] ?? 0)) }} shop)">
                                        <div class="alt-kpi-strip">
                                            <div class="alt-kpi">
                                                <span>Sản phẩm gợi ý</span>
                                                <strong>{{ number_format((int) ($liveResult['count'] ?? 0)) }}</strong>
                                            </div>
                                            <div class="alt-kpi">
                                                <span>Số shop khác nhau</span>
                                                <strong>{{ number_format((int) ($liveResult['shops'] ?? 0)) }}</strong>
                                            </div>
                                            <div class="alt-kpi">
                                                <span>Tổng kho sản phẩm lọc</span>
                                                <strong>{{ number_format((int) ($liveResult['poolSize'] ?? 0)) }}</strong>
                                            </div>
                                            @if (! empty($liveResult['dataAsOf']))
                                                <div class="alt-kpi">
                                                    <span>Mốc dữ liệu</span>
                                                    <strong>{{ $liveResult['dataAsOf'] }}</strong>
                                                </div>
                                            @endif
                                        </div>

                                        @if (! empty($liveResult['chunks']))
                                            <div class="alt-chunks" style="margin-top: 1rem;" x-data="{ copied: -1, copyError: false }">
                                                <span class="alt-muted-note">Sao chép nhanh từng cụm link để dán vào giỏ Live (mỗi cụm ≤100 link):</span>
                                                <div class="alt-chunk-buttons">
                                                    @foreach ($liveResult['chunks'] as $idx => $chunk)
                                                        @php $chunkText = implode("\n", array_filter(is_array($chunk) ? $chunk : [])); @endphp
                                                        <button type="button" class="alt-chunk-btn"
                                                            x-on:click="copyText(@js($chunkText)).then((ok) => { copyError = !ok; if (ok) { copied = {{ $idx }}; setTimeout(() => copied = -1, 1800); } })">
                                                            <span x-text="copied === {{ $idx }} ? 'Đã sao chép cụm {{ $idx + 1 }}!' : 'Sao chép cụm {{ $idx + 1 }} ({{ is_array($chunk) ? count($chunk) : 0 }} link)'"></span>
                                                        </button>
                                                    @endforeach
                                                </div>
                                                <span class="fi-sr-only" role="status" aria-live="polite" x-text="copied >= 0 ? ('Đã sao chép cụm ' + (copied + 1) + ' vào bộ nhớ tạm.') : ''"></span>
                                                <p x-show="copyError" x-cloak role="alert" class="alt-warn-note">Trình duyệt chặn tự động sao chép — vui lòng thử lại hoặc cấp quyền clipboard.</p>
                                            </div>
                                        @endif

                                        @if (! empty($liveResult['items']))
                                            <div class="alt-table-wrap" style="margin-top: 1rem;">
                                                <table class="alt-table">
                                                    <thead>
                                                        <tr>
                                                            <th scope="col">Sản phẩm</th>
                                                            <th scope="col" class="num">Giá</th>
                                                            <th scope="col" class="num">Hoa hồng %</th>
                                                            <th scope="col" class="num">Ước tính HH</th>
                                                            <th scope="col" class="num">Bán 7N / 30N</th>
                                                            <th scope="col" class="num">Điểm</th>
                                                            <th scope="col">Link</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach ($liveResult['items'] as $item)
                                                            <tr>
                                                                <td>
                                                                    <div class="alt-prod-cell">
                                                                        @if (! empty($item['image']))
                                                                            <img src="{{ $item['image'] }}" alt="" width="40" height="40" loading="lazy">
                                                                        @else
                                                                            <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                            </span>
                                                                        @endif
                                                                        <div>
                                                                            <div class="alt-prod-name">{{ $item['name'] ?? '-' }}</div>
                                                                            <div class="alt-prod-sub">SP #{{ $item['itemId'] ?? '' }} @if(!empty($item['rating'])) · ★ {{ number_format((float) $item['rating'], 1) }} @endif</div>
                                                                        </div>
                                                                    </div>
                                                                </td>
                                                                <td class="num">{{ number_format((float) ($item['price'] ?? 0), 0, ',', '.') }}đ</td>
                                                                <td class="num"><strong>{{ number_format(((float) ($item['commissionRate'] ?? 0)) * 100, 1) }}%</strong></td>
                                                                <td class="num">{{ number_format((float) ($item['estCommission'] ?? 0), 0, ',', '.') }}đ</td>
                                                                <td class="num">{{ number_format((int) ($item['sold7d'] ?? 0)) }} / {{ number_format((int) ($item['sold30d'] ?? 0)) }}</td>
                                                                <td class="num">{{ number_format((float) ($item['score'] ?? 0), 1) }}</td>
                                                                <td>
                                                                    @if (! empty($item['link']))
                                                                        <a href="{{ $item['link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở SP ↗</a>
                                                                    @endif
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        @else
                                            <div class="admin-empty-state" style="margin-top: 1rem;">
                                                <div class="admin-empty-state__icon" aria-hidden="true">
                                                    <x-filament::icon icon="heroicon-o-bolt" class="h-6 w-6" />
                                                </div>
                                                <div class="admin-empty-state__title">Không có sản phẩm giỏ Live phù hợp</div>
                                                <p class="admin-empty-state__desc">Thử đổi chế độ gợi ý, xóa từ khóa lọc hoặc nới lỏng khoảng giá / hoa hồng tối thiểu.</p>
                                                <div class="admin-empty-state__actions">
                                                    <x-filament::button
                                                        type="button"
                                                        color="gray"
                                                        size="sm"
                                                        icon="heroicon-o-arrow-uturn-left"
                                                        wire:click="resetLiveFilters"
                                                        wire:loading.attr="disabled"
                                                        wire:target="runLiveCartSuggest,resetLiveFilters"
                                                    >
                                                        Đặt lại bộ lọc
                                                    </x-filament::button>
                                                </div>
                                            </div>
                                        @endif
                                    </x-filament::section>
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- TAB 3: BATCH PRODUCT DATA --}}
                    @if ($activeTab === 'batch')
                        <x-filament::section heading="Tra cứu & tạo link affiliate hàng loạt" description="Tra giá, hoa hồng và tạo link Affiliate; ưu tiên bộ nhớ đệm.">
                            @if ($sourceCooldownSeconds > 0)
                                <p class="alt-warn-note" style="margin-bottom: 0.75rem;">
                                    Nguồn dữ liệu Shopee đang tạm giãn nhịp ({{ $sourceCooldownSeconds }} giây). Hệ thống tự động ưu tiên đọc từ bộ nhớ đệm.
                                </p>
                            @endif

                            <form wire:submit="runBatchLookup" class="alt-form admin-task-form">
                                <label class="alt-field">
                                    <span>Mã sản phẩm hoặc URL Shopee</span>
                                    <small class="alt-muted-note">Mỗi dòng 1 SP · Tối đa 100 · Không dùng link rút gọn.</small>
                                    <textarea wire:model="batchInput" rows="3" placeholder="1589295236&#10;https://shopee.vn/product/123/456" class="alt-input"></textarea>
                                </label>
                                <div class="alt-filter-grid">
                                    <label class="alt-field">
                                        <span>Lượt gọi API mới tối đa (0–50)</span>
                                        <input type="number" wire:model="batchMaxApi" min="0" max="50" class="alt-input">
                                    </label>
                                </div>
                                @php
                                    $batchAdvanced = collect([filled($batchSub1), filled($batchSub2)])->filter()->count();
                                @endphp
                                <details class="admin-tool-advanced" @if($batchAdvanced) open @endif x-data x-on:invalid.capture="$el.open = true">
                                    <summary><span class="admin-tool-advanced-copy"><span>Nhãn theo dõi (tùy chọn)</span><span class="admin-tool-advanced-meta">{{ $batchAdvanced ? $batchAdvanced.' nhãn đang dùng' : 'Không có Sub ID' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                    <div class="admin-tool-advanced-body alt-filter-grid">
                                    <label class="alt-field">
                                        <span>Nhãn theo dõi Sub 1 (tùy chọn)</span>
                                        <input type="text" wire:model="batchSub1" maxlength="50" placeholder="VD: kol_admin" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Nhãn theo dõi Sub 2 (tùy chọn)</span>
                                        <input type="text" wire:model="batchSub2" maxlength="50" placeholder="VD: batch_deal" class="alt-input">
                                    </label>
                                    </div>
                                </details>

                                <div class="alt-form-footer">
                                    <label class="alt-checkbox">
                                        <input type="checkbox" wire:model="batchCacheOnly">
                                        <span>Chỉ đọc bộ nhớ đệm (không dùng lượt gọi API mới)</span>
                                    </label>
                                    <x-filament::button
                                        type="submit"
                                        color="primary"
                                        icon="heroicon-o-squares-2x2"
                                        :loading-indicator="false"
                                        wire:loading.attr="disabled"
                                        wire:target="runBatchLookup,retryBatchPending,resetBatchFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runBatchLookup">
                                            <span class="admin-btn-inline__label">Tra cứu hàng loạt</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </x-filament::button>
                                </div>
                            </form>
                        </x-filament::section>

                        @if ($batchError)
                            <div class="admin-error-banner" role="alert">
                                <div class="admin-error-banner__body">
                                    <strong>Tra cứu hàng loạt không thành công</strong>
                                    <span>{{ $batchError }}</span>
                                </div>
                                <button
                                    type="button"
                                    class="admin-error-banner__retry"
                                    wire:click="runBatchLookup"
                                    wire:loading.attr="disabled"
                                    wire:target="runBatchLookup,retryBatchPending,resetBatchFilters"
                                >
                                    <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runBatchLookup">
                                        <span class="admin-btn-inline__label">Thử lại</span>
                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                    </span>
                                </button>
                            </div>
                        @endif

                        <div class="admin-loading-shell" wire:loading.attr="aria-busy" wire:target="runBatchLookup,retryBatchPending">
                            @if ($batchResult === null)
                                <div wire:loading.delay.default wire:target="runBatchLookup,retryBatchPending" aria-hidden="true">
                                    <x-filament::section heading="Đang tra cứu dữ liệu hàng loạt…">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 6; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem; margin-top: 1rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </x-filament::section>
                                </div>
                            @else
                                <div class="admin-loading-overlay" wire:loading.flex.delay.default wire:target="runBatchLookup,retryBatchPending" aria-hidden="true">
                                    <div class="admin-skeleton-block" style="display: grid; gap: 1rem; width: 100%; padding: 1.25rem;">
                                        <div class="alt-kpi-strip">
                                            @for ($i = 0; $i < 6; $i++)
                                                <div class="alt-kpi">
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.35rem;"></span>
                                                </div>
                                            @endfor
                                        </div>
                                        <div style="display: grid; gap: 0.5rem;">
                                            @for ($i = 0; $i < 5; $i++)
                                                <span class="admin-shimmer admin-skeleton-row"></span>
                                            @endfor
                                        </div>
                                    </div>
                                </div>

                                @php
                                    $sum = $batchResult['summary'] ?? [];
                                    $lim = $batchResult['limits'] ?? [];
                                    $pendingCount = (int) ($sum['stale'] ?? 0) + (int) ($sum['skipped'] ?? 0);
                                    $allAffLinks = collect($batchResult['products'] ?? [])
                                        ->pluck('aff_link')
                                        ->filter()
                                        ->implode("\n");
                                @endphp
                                <div wire:loading.class="admin-loading-dim" wire:target="runBatchLookup,retryBatchPending">
                                    <x-filament::section heading="Kết quả tra cứu ({{ (int) ($batchResult['returned'] ?? 0) }} / {{ (int) ($batchResult['requested'] ?? 0) }} sản phẩm)">
                                        <div class="alt-kpi-strip">
                                            <div class="alt-kpi"><span>Từ bộ nhớ đệm</span><strong>{{ number_format((int) ($sum['fromCache'] ?? 0)) }}</strong></div>
                                            <div class="alt-kpi"><span>Gọi API mới</span><strong>{{ number_format((int) ($sum['fromApi'] ?? 0)) }}</strong></div>
                                            <div class="alt-kpi"><span>Dữ liệu cũ cần làm mới</span><strong>{{ number_format((int) ($sum['stale'] ?? 0)) }}</strong></div>
                                            <div class="alt-kpi"><span>Chưa gọi (vượt giới hạn lô)</span><strong>{{ number_format((int) ($sum['skipped'] ?? 0)) }}</strong></div>
                                            <div class="alt-kpi"><span>Không tìm thấy</span><strong>{{ number_format((int) ($sum['notFound'] ?? 0)) }}</strong></div>
                                            <div class="alt-kpi"><span>Đầu vào lỗi</span><strong>{{ number_format((int) ($sum['invalid'] ?? 0)) }}</strong></div>
                                        </div>

                                        <div style="margin-top: 0.9rem;" x-data="{ copiedAll: false, copyError: false }">
                                            <div class="alt-form-footer">
                                                <span class="alt-muted-note">
                                                    Hạn mức còn lại: API mới {{ number_format((int) ($lim['apiRemaining'] ?? 0)) }} · Bộ nhớ đệm {{ number_format((int) ($lim['dbRemaining'] ?? 0)) }}
                                                </span>
                                                <div class="alt-chunk-buttons">
                                                    @if ($allAffLinks !== '')
                                                        <button type="button" class="alt-chunk-btn"
                                                            x-on:click="copyText(@js($allAffLinks)).then((ok) => { copyError = !ok; if (ok) { copiedAll = true; setTimeout(() => copiedAll = false, 1800); } })">
                                                            <span x-text="copiedAll ? 'Đã sao chép toàn bộ link!' : 'Sao chép toàn bộ link affiliate'"></span>
                                                        </button>
                                                    @endif
                                                    @if ($pendingCount > 0)
                                                        <x-filament::button
                                                            type="button"
                                                            color="warning"
                                                            size="sm"
                                                            :loading-indicator="false"
                                                            wire:click="retryBatchPending"
                                                            wire:loading.attr="disabled"
                                                            wire:target="runBatchLookup,retryBatchPending,resetBatchFilters"
                                                        >
                                                            <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="retryBatchPending">
                                                                <span class="admin-btn-inline__label">Quét lại {{ $pendingCount }} mục cần làm mới</span>
                                                                <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                                            </span>
                                                        </x-filament::button>
                                                    @endif
                                                </div>
                                            </div>
                                            <span class="fi-sr-only" role="status" aria-live="polite" x-text="copiedAll ? 'Đã sao chép toàn bộ link affiliate vào bộ nhớ tạm.' : ''"></span>
                                            <p x-show="copyError" x-cloak role="alert" class="alt-warn-note" style="margin-top: 0.65rem;">
                                                Trình duyệt chặn tự động sao chép — vui lòng thử lại hoặc cấp quyền clipboard.
                                            </p>
                                        </div>

                                        @if (! empty($batchResult['products']))
                                            <div class="alt-table-wrap" style="margin-top: 1rem;">
                                                <table class="alt-table">
                                                    <thead>
                                                        <tr>
                                                            <th scope="col">Trạng thái</th>
                                                            <th scope="col">Sản phẩm</th>
                                                            <th scope="col" class="num">Giá</th>
                                                            <th scope="col" class="num">Hoa hồng tổng (Shop + Sàn)</th>
                                                            <th scope="col">Link Affiliate</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach ($batchResult['products'] as $row)
                                                            @php
                                                                $prod = $row['product'] ?? null;
                                                                $rowStatus = (string) ($row['status'] ?? 'error');
                                                                $rowStatusLabel = match ($rowStatus) {
                                                                    'success' => 'Thành công',
                                                                    'stale' => 'Dữ liệu cũ',
                                                                    'skipped' => 'Chưa quét',
                                                                    'not_found' => 'Không thấy',
                                                                    'invalid' => 'Sai định dạng',
                                                                    default => $rowStatus,
                                                                };
                                                            @endphp
                                                            <tr>
                                                                <td>
                                                                    <span class="alt-badge {{ $rowStatus === 'success' ? 'alt-badge--ok' : ($rowStatus === 'stale' ? 'alt-badge--warn' : 'alt-badge--neutral') }}">
                                                                        {{ $rowStatusLabel }}
                                                                    </span>
                                                                    @if (! empty($row['reason']))
                                                                        <div class="alt-prod-sub">{{ $row['reason'] }}</div>
                                                                    @endif
                                                                </td>
                                                                <td>
                                                                    @if (is_array($prod))
                                                                        <div class="alt-prod-cell">
                                                                            @if (! empty($prod['product_image']))
                                                                                <img src="{{ $prod['product_image'] }}" alt="" width="40" height="40" loading="lazy">
                                                                            @else
                                                                                <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                    <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                                </span>
                                                                            @endif
                                                                            <div>
                                                                                <div class="alt-prod-name">{{ $prod['product_name'] ?? ('#'.$row['item_id']) }}</div>
                                                                                <div class="alt-prod-sub">
                                                                                    #{{ $row['item_id'] }}
                                                                                    @if (! empty($prod['is_xtra'])) · <strong>Hoa hồng Xtra</strong> @endif
                                                                                    @if (! empty($prod['cat_name'])) · {{ $prod['cat_name'] }} @endif
                                                                                </div>
                                                                            </div>
                                                                        </div>
                                                                    @else
                                                                        <code>{{ $row['input'] }}</code>
                                                                    @endif
                                                                </td>
                                                                <td class="num">
                                                                    {{ ! empty($prod['product_price_vnd']) ? number_format((int) $prod['product_price_vnd'], 0, ',', '.').'đ' : '-' }}
                                                                </td>
                                                                <td class="num">
                                                                    @if (! empty($prod['estimated_commission_rate']))
                                                                        <strong>{{ $prod['estimated_commission_rate'] }}%</strong>
                                                                        @if (! empty($prod['estimated_commission_vnd']))
                                                                            <div class="alt-prod-sub">{{ number_format((int) $prod['estimated_commission_vnd'], 0, ',', '.') }}đ</div>
                                                                        @endif
                                                                    @else
                                                                        -
                                                                    @endif
                                                                </td>
                                                                <td>
                                                                    @if (! empty($row['aff_link']))
                                                                        <a href="{{ $row['aff_link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở link ↗</a>
                                                                    @else
                                                                        -
                                                                    @endif
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        @else
                                            <div class="admin-empty-state" style="margin-top: 1rem;">
                                                <div class="admin-empty-state__icon" aria-hidden="true">
                                                    <x-filament::icon icon="heroicon-o-squares-2x2" class="h-6 w-6" />
                                                </div>
                                                <div class="admin-empty-state__title">Không có sản phẩm nào được trả về</div>
                                                <p class="admin-empty-state__desc">Kiểm tra lại danh sách mã sản phẩm hoặc tắt tùy chọn chỉ đọc từ bộ nhớ đệm để gọi API mới.</p>
                                                <div class="admin-empty-state__actions">
                                                    <x-filament::button
                                                        type="button"
                                                        color="gray"
                                                        size="sm"
                                                        icon="heroicon-o-arrow-uturn-left"
                                                        wire:click="resetBatchFilters"
                                                        wire:loading.attr="disabled"
                                                        wire:target="runBatchLookup,retryBatchPending,resetBatchFilters"
                                                    >
                                                        Đặt lại bộ lọc
                                                    </x-filament::button>
                                                </div>
                                            </div>
                                        @endif
                                    </x-filament::section>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>

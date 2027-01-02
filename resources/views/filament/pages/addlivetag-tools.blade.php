@php
    $altTabs = [
        'market' => 'Phân tích thị trường',
        'live' => 'Gợi ý giỏ Shopee Live',
        'batch' => 'Tra cứu hàng loạt (tối đa 100 SP)',
    ];
@endphp

<x-filament-panels::page>
    <div class="alt-tools-page" x-data="{
        adminQueryTasks: {},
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
                wire:target="setTab"
            >
                <span class="fi-sr-only" role="status" wire:loading.delay.short wire:target="setTab">Đang mở công cụ.</span>
                <div class="alt-tools-page" wire:loading.attr="inert" wire:target="setTab">
                    {{-- TAB 1: MARKET SEARCH --}}
                    @if ($activeTab === 'market')
                        <x-admin.pending-query target="runMarketSearch" announcement="Đang phân tích thị trường." :retain-failure="true" :validation-fields="['marketQuery', 'marketSort', 'marketPriceMin', 'marketPriceMax', 'marketCommMin', 'marketSalesMin', 'marketLimit', 'marketIncludeGifts']" wire:key="alt-query-market">
                            <x-filament::section heading="Phân tích thị trường Shopee theo từ khóa" description="Doanh thu, mức cạnh tranh, điểm đại dương xanh và sản phẩm nổi bật theo từ khóa.">
                                <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                                    <div class="alt-filter-grid">
                                        <label class="alt-field alt-field--wide">
                                            <span>Từ khóa sản phẩm</span>
                                            <input type="text" x-bind:readonly="checking" wire:model="marketQuery" required maxlength="200" placeholder="VD: áo mưa" class="alt-input">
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
                                                <select x-bind:disabled="checking" wire:model="marketSort" class="alt-input">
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
                                            <input type="number" x-bind:readonly="checking" wire:model="marketPriceMin" min="0" placeholder="0" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Giá đến (VNĐ)</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="marketPriceMax" min="0" placeholder="Không giới hạn" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Hoa hồng tối thiểu (%)</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="marketCommMin" min="0" max="80" step="0.5" placeholder="VD: 10" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Lượt bán tối thiểu</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="marketSalesMin" min="0" placeholder="VD: 50" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Số sản phẩm trả về</span>
                                            <span class="admin-tool-select-control">
                                                <select x-bind:disabled="checking" wire:model="marketLimit" class="alt-input">
                                                    <option value="20">20 sản phẩm</option>
                                                    <option value="50">50 sản phẩm</option>
                                                    <option value="100">100 sản phẩm</option>
                                                </select>
                                                <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                            </span>
                                        </label>
                                            <label class="alt-checkbox alt-field--wide">
                                                <input type="checkbox" x-bind:disabled="checking" wire:model="marketIncludeGifts">
                                                <span>Tính cả sản phẩm quà tặng không bán riêng</span>
                                            </label>
                                        </div>
                                    </details>

                                    <div class="alt-form-footer">
                                        <x-filament::button
                                            type="submit"
                                            class="admin-retain-tab-text"
                                            style="position:relative;"
                                            x-bind:disabled="checking"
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
                                <div class="admin-error-banner">
                                    <div class="admin-error-banner__body" role="alert" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                        <strong x-text="transportFailed ? 'Không tải được kết quả mới.' : @js('Không tải được dữ liệu thị trường')">Không tải được dữ liệu thị trường</strong>
                                        <span x-text="transportFailed ? 'Vui lòng thử lại.' : @js($marketError)">{{ $marketError }}</span>
                                    </div>
                                    <button
                                        type="button"
                                        class="admin-error-banner__retry admin-retain-tab-text"
                                        style="position:relative;"
                                        x-on:click="if (!checking) submitQuery()"
                                        x-bind:aria-disabled="checking ? 'true' : null"
                                        wire:loading.attr="disabled"
                                        wire:target="resetMarketFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runMarketSearch">
                                            <span class="admin-btn-inline__label">Thử lại</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </button>
                                </div>
                            @endif

                            @if (! $marketError)
                                <p x-cloak x-show="transportFailed" role="alert" class="alt-warn-note">Không tải được kết quả mới. Vui lòng thử lại.</p>
                            @endif
                            @php
                                $m = $marketResult['market'] ?? [];
                                $l30 = $marketResult['last30Days'] ?? [];
                                $gifts = $marketResult['giftsExcluded'] ?? [];
                                $qInfo = $marketResult['query'] ?? [];
                                $hhi = (float) ($m['hhi'] ?? 0);
                                $hhiLabel = $hhi < 0.15 ? 'Phân tán (dễ vào)' : ($hhi < 0.25 ? 'Trung bình' : 'Tập trung cao');
                                $blueScore = round((float) ($m['blueOceanScore'] ?? 0), 1);
                            @endphp
                            <x-filament::section
                                data-alt-result="market"
                                x-cloak
                                x-show="showPending || (! $wire.marketError && $wire.marketResult !== null && (!requestRejected || (checking && retainSettledShape)))"
                                x-bind:aria-busy="checking ? 'true' : null"
                            >
                                <x-slot:heading>
                                    Tổng quan thị trường: <span x-text="checking ? String($wire.marketQuery ?? '').trim().slice(0, 200) : @js($qInfo['raw'] ?? $marketQuery)">{{ $qInfo['raw'] ?? $marketQuery }}</span>
                                </x-slot:heading>
                                <div class="alt-kpi-strip" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,170px),1fr));">
                                    <div class="alt-kpi">
                                        <span>Tổng sản phẩm / Shop</span>
                                        <div style="display:grid;min-inline-size:0;grid-template-columns:minmax(0,1fr);">
                                            <span style="grid-area:1/1;min-inline-size:0;"><x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending && !longPending"><strong>@if ($marketResult !== null){{ number_format((int) ($m['totalProducts'] ?? 0)) }} SP · {{ number_format((int) ($m['totalShops'] ?? 0)) }} shop @else &nbsp; @endif</strong></x-admin.pending-value></span>
                                            <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center;">Vẫn đang chờ</span>
                                        </div>
                                        <x-admin.pending-value target="runMarketSearch" size="long" pending="checking" visible="showPending"><small>@if ($marketResult !== null)Tỷ lệ có đơn: {{ number_format(((float) ($m['sellThroughRate'] ?? 0)) * 100, 1) }}% @else &nbsp; @endif</small></x-admin.pending-value>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Doanh thu lũy kế</span>
                                        <x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>@if ($marketResult !== null){{ number_format((float) ($m['totalRevenue'] ?? 0), 0, ',', '.') }}đ @else &nbsp; @endif</strong></x-admin.pending-value>
                                        <x-admin.pending-value target="runMarketSearch" size="long" pending="checking" visible="showPending"><small>@if ($marketResult !== null){{ number_format((int) ($m['totalSold'] ?? 0)) }} lượt bán @else &nbsp; @endif</small></x-admin.pending-value>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Giá TB / Khoảng giá</span>
                                        <x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>@if ($marketResult !== null){{ number_format((float) ($m['avgPrice'] ?? 0), 0, ',', '.') }}đ @else &nbsp; @endif</strong></x-admin.pending-value>
                                        <x-admin.pending-value target="runMarketSearch" size="long" pending="checking" visible="showPending"><small>@if ($marketResult !== null){{ number_format((float) ($m['minPrice'] ?? 0), 0, ',', '.') }}đ – {{ number_format((float) ($m['maxPrice'] ?? 0), 0, ',', '.') }}đ @else &nbsp; @endif</small></x-admin.pending-value>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Hoa hồng TB / Cao nhất</span>
                                        <x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>@if ($marketResult !== null){{ number_format(((float) ($m['avgCommissionRate'] ?? 0)) * 100, 1) }}% · Tối đa {{ number_format(((float) ($m['maxCommissionRate'] ?? 0)) * 100, 1) }}% @else &nbsp; @endif</strong></x-admin.pending-value>
                                        <small style="display:grid;min-inline-size:0;">
                                            <span>Mức tập trung HHI</span>
                                            <x-admin.pending-value target="runMarketSearch" size="long" pending="checking" visible="showPending">
                                                @if ($marketResult !== null)
                                                    {{ number_format($hhi, 4) }} ({{ $hhiLabel }})
                                                @else
                                                    &nbsp;
                                                @endif
                                            </x-admin.pending-value>
                                            <span>HHI thấp dễ tham gia hơn.</span>
                                        </small>
                                    </div>
                                    <div class="alt-kpi alt-kpi--accent">
                                        <span>Điểm cơ hội (Blue Ocean)</span>
                                        <x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>@if ($marketResult !== null){{ $blueScore }} / 100 @else &nbsp; @endif</strong></x-admin.pending-value>
                                        <div class="alt-meter" x-bind:class="showPending && 'admin-shimmer'"><div x-bind:style="checking ? { visibility: 'hidden' } : {}" style="width: {{ min(100, max(0, $blueScore)) }}%"></div></div>
                                    </div>
                                    @if (! empty($l30))
                                        <div class="alt-kpi">
                                            <span>30 ngày gần nhất</span>
                                            <x-admin.pending-value target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>{{ number_format((float) ($l30['totalRevenue'] ?? 0), 0, ',', '.') }}đ</strong></x-admin.pending-value>
                                            <x-admin.pending-value target="runMarketSearch" size="long" pending="checking" visible="showPending"><small>{{ number_format((int) ($l30['totalSold'] ?? 0)) }} bán · phủ {{ number_format(((float) ($l30['coverage'] ?? 0)) * 100, 1) }}%</small></x-admin.pending-value>
                                        </div>
                                    @endif
                                </div>

                                @if (! empty($gifts['applied']) && ! empty($gifts['products']))
                                    <p class="alt-muted-note" style="margin-top: 0.75rem;" x-bind:inert="checking" x-bind:style="checking ? { visibility: 'hidden' } : {}">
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
                                            <tbody x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null">
                                                @foreach ($marketResult['products'] as $p)
                                                    <tr>
                                                        <td>
                                                            <div class="alt-prod-cell">
                                                                <span style="display:grid;flex:none;inline-size:2.5rem;block-size:2.5rem;" aria-hidden="true">
                                                                    <span style="grid-area:1/1;" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                                                        @if (! empty($p['imageUrl']))
                                                                            <img src="{{ $p['imageUrl'] }}" alt="" width="40" height="40" loading="lazy">
                                                                        @else
                                                                            <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                            </span>
                                                                        @endif
                                                                    </span>
                                                                    <span x-show="showPending" x-cloak class="admin-shimmer" style="grid-area:1/1;border-radius:.45rem;"></span>
                                                                </span>
                                                                <div>
                                                                    <div class="alt-prod-name"><x-admin.pending-value :intrinsic-neutral="true" target="runMarketSearch" size="long" pending="checking" visible="showPending">{{ $p['productName'] ?? '-' }}</x-admin.pending-value></div>
                                                                    <div class="alt-prod-sub"><x-admin.pending-value :intrinsic-neutral="true" target="runMarketSearch" size="medium" pending="checking" visible="showPending">{{ $p['shopName'] ?? '' }} @if(!empty($p['rating'])) · ★ {{ number_format((float) $p['rating'], 1) }} @endif</x-admin.pending-value></div>
                                                                </div>
                                                            </div>
                                                        </td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runMarketSearch" size="short" pending="checking" visible="showPending">{{ number_format((float) ($p['price'] ?? 0), 0, ',', '.') }}đ</x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runMarketSearch" size="short" pending="checking" visible="showPending"><strong>{{ number_format(((float) ($p['commissionRate'] ?? 0)) * 100, 1) }}%</strong></x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runMarketSearch" size="short" pending="checking" visible="showPending">{{ number_format((int) ($p['sold7d'] ?? 0)) }} / {{ number_format((int) ($p['sold30d'] ?? 0)) }}</x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;">@php $g = (float) ($p['growth'] ?? 0); @endphp<x-admin.pending-value :intrinsic-neutral="true" align="end" target="runMarketSearch" size="short" pending="checking" visible="showPending"><span class="alt-badge {{ $g >= 1.2 ? 'alt-badge--ok' : 'alt-badge--neutral' }}">×{{ number_format($g, 2) }}</span></x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runMarketSearch" size="short" pending="checking" visible="showPending">{{ number_format((float) ($p['revenue30d'] ?? $p['revenueAll'] ?? 0), 0, ',', '.') }}đ</x-admin.pending-value></span></td>
                                                        <td>
                                                            @if (! empty($p['productLink']))
                                                                <x-admin.pending-value :intrinsic-neutral="true" target="runMarketSearch" size="short" pending="checking" visible="showPending"><a href="{{ $p['productLink'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở SP ↗</a></x-admin.pending-value>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @else
                                    @if ($marketResult !== null)
                                        <div class="admin-empty-state" style="margin-top: 1rem;" x-bind:inert="checking" x-bind:style="checking ? { visibility: 'hidden' } : {}">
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
                                @endif
                            </x-filament::section>
                        </x-admin.pending-query>
                    @endif

                    {{-- TAB 2: LIVE CART SUGGEST --}}
                    @if ($activeTab === 'live')
                        <x-admin.pending-query target="runLiveCartSuggest" announcement="Đang tổng hợp danh sách giỏ Live." :retain-failure="true" :validation-fields="['liveMode', 'liveQuery', 'livePriceMin', 'livePriceMax', 'liveCommMin', 'liveSalesMin', 'liveLimit', 'liveMaxPerShop']" wire:key="alt-query-live">
                            <x-filament::section heading="Gợi ý sản phẩm gắn giỏ Shopee Live" description="Gợi ý sản phẩm bán chạy, tăng tốc hoặc hoa hồng cao; chia cụm ≤100 link cho giỏ Live.">
                                <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                                    <div class="alt-filter-grid">
                                        <label class="alt-field">
                                            <span>Chế độ gợi ý</span>
                                            <span class="admin-tool-select-control">
                                                <select x-bind:disabled="checking" wire:model="liveMode" class="alt-input">
                                                    <option value="hot">Bán chạy nhất</option>
                                                    <option value="rising">Đang tăng tốc nhanh</option>
                                                    <option value="commission">Hoa hồng cao nhất</option>
                                                </select>
                                                <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                            </span>
                                        </label>
                                        <label class="alt-field alt-field--wide">
                                            <span>Từ khóa lọc (tùy chọn)</span>
                                            <input type="text" x-bind:readonly="checking" wire:model="liveQuery" maxlength="200" placeholder="Bỏ trống: toàn sàn" class="alt-input">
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
                                            <input type="number" x-bind:readonly="checking" wire:model="livePriceMin" min="0" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Giá tối đa (VNĐ)</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="livePriceMax" min="0" placeholder="Không giới hạn" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Hoa hồng tối thiểu (%)</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="liveCommMin" min="0" max="80" step="0.5" placeholder="VD: 10" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Số sản phẩm</span>
                                            <span class="admin-tool-select-control">
                                                <select x-bind:disabled="checking" wire:model="liveLimit" class="alt-input">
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
                                            <input type="number" x-bind:readonly="checking" wire:model="liveMaxPerShop" min="1" max="20" class="alt-input">
                                        </label>
                                        </div>
                                    </details>

                                    <div class="alt-form-footer">
                                        <span class="alt-muted-note">Dữ liệu giỏ Live được làm mới mỗi đêm (~04:30 giờ VN).</span>
                                        <x-filament::button
                                            type="submit"
                                            class="admin-retain-tab-text"
                                            style="position:relative;"
                                            x-bind:disabled="checking"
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
                                <div class="admin-error-banner">
                                    <div class="admin-error-banner__body" role="alert" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                        <strong x-text="transportFailed ? 'Không tải được kết quả mới.' : @js('Không tải được gợi ý giỏ Shopee Live')">Không tải được gợi ý giỏ Shopee Live</strong>
                                        <span x-text="transportFailed ? 'Vui lòng thử lại.' : @js($liveError)">{{ $liveError }}</span>
                                    </div>
                                    <button
                                        type="button"
                                        class="admin-error-banner__retry admin-retain-tab-text"
                                        style="position:relative;"
                                        x-on:click="if (!checking) submitQuery()"
                                        x-bind:aria-disabled="checking ? 'true' : null"
                                        wire:loading.attr="disabled"
                                        wire:target="resetLiveFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runLiveCartSuggest">
                                            <span class="admin-btn-inline__label">Thử lại</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </button>
                                </div>
                            @endif

                            @if (! $liveError)
                                <p x-cloak x-show="transportFailed" role="alert" class="alt-warn-note">Không tải được kết quả mới. Vui lòng thử lại.</p>
                            @endif
                            <x-filament::section
                                data-alt-result="live"
                                x-cloak
                                x-show="showPending || (! $wire.liveError && $wire.liveResult !== null && (!requestRejected || (checking && retainSettledShape)))"
                                x-bind:aria-busy="checking ? 'true' : null"
                            >
                                <x-slot:heading>Kết quả giỏ Shopee Live <span style="display:inline-flex;max-inline-size:100%;"><x-admin.pending-value target="runLiveCartSuggest" size="long" pending="checking" visible="showPending">@if ($liveResult !== null)({{ number_format((int) ($liveResult['count'] ?? 0)) }} sản phẩm · {{ number_format((int) ($liveResult['shops'] ?? 0)) }} shop) @else &nbsp; @endif</x-admin.pending-value></span></x-slot:heading>
                                <div class="alt-kpi-strip" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,170px),1fr));">
                                    <div class="alt-kpi">
                                        <span>Sản phẩm gợi ý</span>
                                        <div style="display:grid;min-inline-size:0;grid-template-columns:minmax(0,1fr);">
                                            <span style="grid-area:1/1;min-inline-size:0;"><x-admin.pending-value target="runLiveCartSuggest" size="short" pending="checking" visible="showPending && !longPending"><strong>@if ($liveResult !== null){{ number_format((int) ($liveResult['count'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></span>
                                            <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center;">Vẫn đang chờ</span>
                                        </div>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Số shop khác nhau</span>
                                        <x-admin.pending-value target="runLiveCartSuggest" size="short" pending="checking" visible="showPending"><strong>@if ($liveResult !== null){{ number_format((int) ($liveResult['shops'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Tổng kho sản phẩm lọc</span>
                                        <x-admin.pending-value target="runLiveCartSuggest" size="short" pending="checking" visible="showPending"><strong>@if ($liveResult !== null){{ number_format((int) ($liveResult['poolSize'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value>
                                    </div>
                                    @if (! empty($liveResult['dataAsOf']))
                                        <div class="alt-kpi">
                                            <span>Mốc dữ liệu</span>
                                            <x-admin.pending-value target="runLiveCartSuggest" size="short" pending="checking" visible="showPending"><strong>{{ $liveResult['dataAsOf'] }}</strong></x-admin.pending-value>
                                        </div>
                                    @endif
                                </div>

                                @if (! empty($liveResult['chunks']))
                                    <div class="alt-chunks" style="margin-top: 1rem;" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}" x-data="{ copied: -1, copyError: false, copiedFor: null, copyToken: 0 }">
                                        <span class="alt-muted-note">Sao chép nhanh từng cụm link để dán vào giỏ Live (mỗi cụm ≤100 link):</span>
                                        <div class="alt-chunk-buttons">
                                            @foreach ($liveResult['chunks'] as $idx => $chunk)
                                                @php $chunkText = implode("\n", array_filter(is_array($chunk) ? $chunk : [])); @endphp
                                                <button type="button" class="alt-chunk-btn"
                                                    x-on:click="if (!checking) {
                                                        const sequence = taskState.sequence;
                                                        const token = ++copyToken;
                                                        copyText(@js($chunkText)).then(ok => {
                                                            if (checking || taskState.sequence !== sequence || token !== copyToken) return;
                                                            copiedFor = sequence;
                                                            copyError = !ok;
                                                            copied = ok ? {{ $idx }} : -1;
                                                            if (ok) setTimeout(() => {
                                                                if (!checking && taskState.sequence === sequence && token === copyToken) copied = -1;
                                                            }, 1800);
                                                        });
                                                    }">
                                                    <span x-text="copied === {{ $idx }} && (checking || copiedFor === taskState.sequence) ? 'Đã sao chép cụm {{ $idx + 1 }}!' : 'Sao chép cụm {{ $idx + 1 }} ({{ is_array($chunk) ? count($chunk) : 0 }} link)'"></span>
                                                </button>
                                            @endforeach
                                        </div>
                                        <span class="fi-sr-only" role="status" aria-live="polite" x-text="!checking && copied >= 0 && copiedFor === taskState.sequence ? ('Đã sao chép cụm ' + (copied + 1) + ' vào bộ nhớ tạm.') : ''"></span>
                                        <p x-show="copyError && (checking || copiedFor === taskState.sequence)" x-cloak role="alert" class="alt-warn-note">Trình duyệt chặn tự động sao chép — vui lòng thử lại hoặc cấp quyền clipboard.</p>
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
                                            <tbody x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null">
                                                @foreach ($liveResult['items'] as $item)
                                                    <tr>
                                                        <td>
                                                            <div class="alt-prod-cell">
                                                                <span style="display:grid;flex:none;inline-size:2.5rem;block-size:2.5rem;" aria-hidden="true">
                                                                    <span style="grid-area:1/1;" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                                                        @if (! empty($item['image']))
                                                                            <img src="{{ $item['image'] }}" alt="" width="40" height="40" loading="lazy">
                                                                        @else
                                                                            <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                            </span>
                                                                        @endif
                                                                    </span>
                                                                    <span x-show="showPending" x-cloak class="admin-shimmer" style="grid-area:1/1;border-radius:.45rem;"></span>
                                                                </span>
                                                                <div>
                                                                    <div class="alt-prod-name"><x-admin.pending-value :intrinsic-neutral="true" target="runLiveCartSuggest" size="long" pending="checking" visible="showPending">{{ $item['name'] ?? '-' }}</x-admin.pending-value></div>
                                                                    <div class="alt-prod-sub"><x-admin.pending-value :intrinsic-neutral="true" target="runLiveCartSuggest" size="medium" pending="checking" visible="showPending">SP #{{ $item['itemId'] ?? '' }} @if(!empty($item['rating'])) · ★ {{ number_format((float) $item['rating'], 1) }} @endif</x-admin.pending-value></div>
                                                                </div>
                                                            </div>
                                                        </td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending">{{ number_format((float) ($item['price'] ?? 0), 0, ',', '.') }}đ</x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending"><strong>{{ number_format(((float) ($item['commissionRate'] ?? 0)) * 100, 1) }}%</strong></x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending">{{ number_format((float) ($item['estCommission'] ?? 0), 0, ',', '.') }}đ</x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending">{{ number_format((int) ($item['sold7d'] ?? 0)) }} / {{ number_format((int) ($item['sold30d'] ?? 0)) }}</x-admin.pending-value></span></td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending">{{ number_format((float) ($item['score'] ?? 0), 1) }}</x-admin.pending-value></span></td>
                                                        <td>
                                                            @if (! empty($item['link']))
                                                                <x-admin.pending-value :intrinsic-neutral="true" target="runLiveCartSuggest" size="short" pending="checking" visible="showPending"><a href="{{ $item['link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở SP ↗</a></x-admin.pending-value>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @else
                                    @if ($liveResult !== null)
                                        <div class="admin-empty-state" style="margin-top: 1rem;" x-bind:inert="checking" x-bind:style="checking ? { visibility: 'hidden' } : {}">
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
                                @endif
                            </x-filament::section>
                        </x-admin.pending-query>
                    @endif

                    {{-- TAB 3: BATCH PRODUCT DATA --}}
                    @if ($activeTab === 'batch')
                        <x-admin.pending-query target="runBatchLookup" alternate="retryBatchPending" announcement="Đang tra cứu dữ liệu hàng loạt." :retain-failure="true" :validation-fields="['batchInput', 'batchCacheOnly', 'batchMaxApi', 'batchSub1', 'batchSub2']" wire:key="alt-query-batch">
                            <x-filament::section heading="Tra cứu & tạo link affiliate hàng loạt" description="Tra giá, hoa hồng và tạo link Affiliate; ưu tiên bộ nhớ đệm.">
                                @if ($sourceCooldownSeconds > 0)
                                    <p class="alt-warn-note" style="margin-bottom: 0.75rem;">
                                        Nguồn dữ liệu Shopee đang tạm giãn nhịp ({{ $sourceCooldownSeconds }} giây). Hệ thống tự động ưu tiên đọc từ bộ nhớ đệm.
                                    </p>
                                @endif

                                <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                                    <label class="alt-field">
                                        <span>Mã sản phẩm hoặc URL Shopee</span>
                                        <small class="alt-muted-note">Mỗi dòng 1 SP · Tối đa 100 · Không dùng link rút gọn.</small>
                                        <textarea x-bind:readonly="checking" wire:model="batchInput" rows="3" placeholder="1589295236&#10;https://shopee.vn/product/123/456" class="alt-input"></textarea>
                                    </label>
                                    <div class="alt-filter-grid">
                                        <label class="alt-field">
                                            <span>Lượt gọi API mới tối đa (0–50)</span>
                                            <input type="number" x-bind:readonly="checking" wire:model="batchMaxApi" min="0" max="50" class="alt-input">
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
                                            <input type="text" x-bind:readonly="checking" wire:model="batchSub1" maxlength="50" placeholder="VD: kol_admin" class="alt-input">
                                        </label>
                                        <label class="alt-field">
                                            <span>Nhãn theo dõi Sub 2 (tùy chọn)</span>
                                            <input type="text" x-bind:readonly="checking" wire:model="batchSub2" maxlength="50" placeholder="VD: batch_deal" class="alt-input">
                                        </label>
                                        </div>
                                    </details>

                                    <div class="alt-form-footer">
                                        <label class="alt-checkbox">
                                            <input type="checkbox" x-bind:disabled="checking" wire:model="batchCacheOnly">
                                            <span>Chỉ đọc bộ nhớ đệm (không dùng lượt gọi API mới)</span>
                                        </label>
                                        <x-filament::button
                                            type="submit"
                                            class="admin-retain-tab-text"
                                            style="position:relative;"
                                            x-bind:disabled="checking"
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
                                <div class="admin-error-banner">
                                    <div class="admin-error-banner__body" role="alert" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                        <strong x-text="transportFailed ? 'Không tải được kết quả mới.' : @js('Tra cứu hàng loạt không thành công')">Tra cứu hàng loạt không thành công</strong>
                                        <span x-text="transportFailed ? 'Vui lòng thử lại.' : @js($batchError)">{{ $batchError }}</span>
                                    </div>
                                    <button
                                        type="button"
                                        class="admin-error-banner__retry admin-retain-tab-text"
                                        style="position:relative;"
                                        x-on:click="if (!checking) submitQuery()"
                                        x-bind:aria-disabled="checking ? 'true' : null"
                                        wire:loading.attr="disabled"
                                        wire:target="resetBatchFilters"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runBatchLookup">
                                            <span class="admin-btn-inline__label">Thử lại</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </button>
                                </div>
                            @endif

                            @if (! $batchError)
                                <p x-cloak x-show="transportFailed" role="alert" class="alt-warn-note">Không tải được kết quả mới. Vui lòng thử lại.</p>
                            @endif
                            @php
                                $sum = $batchResult['summary'] ?? [];
                                $lim = $batchResult['limits'] ?? [];
                                $pendingCount = (int) ($sum['stale'] ?? 0) + (int) ($sum['skipped'] ?? 0);
                                $allAffLinks = collect($batchResult['products'] ?? [])
                                    ->pluck('aff_link')
                                    ->filter()
                                    ->implode("\n");
                            @endphp
                            <x-filament::section
                                data-alt-result="batch"
                                x-cloak
                                x-show="showPending || (! $wire.batchError && $wire.batchResult !== null && (!requestRejected || (checking && retainSettledShape)))"
                                x-bind:aria-busy="checking ? 'true' : null"
                            >
                                <x-slot:heading>Kết quả tra cứu <span style="display:inline-flex;max-inline-size:100%;"><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="long" pending="checking" visible="showPending">@if ($batchResult !== null)({{ (int) ($batchResult['returned'] ?? 0) }} / {{ (int) ($batchResult['requested'] ?? 0) }} sản phẩm) @else &nbsp; @endif</x-admin.pending-value></span></x-slot:heading>
                                <div class="alt-kpi-strip" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,170px),1fr));">
                                    <div class="alt-kpi"><span>Từ bộ nhớ đệm</span>
                                        <div style="display:grid;min-inline-size:0;grid-template-columns:minmax(0,1fr);">
                                            <span style="grid-area:1/1;min-inline-size:0;"><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending && !longPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['fromCache'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></span>
                                            <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center;">Vẫn đang chờ</span>
                                        </div>
                                    </div>
                                    <div class="alt-kpi"><span>Gọi API mới</span><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['fromApi'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></div>
                                    <div class="alt-kpi"><span>Dữ liệu cũ cần làm mới</span><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['stale'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></div>
                                    <div class="alt-kpi"><span>Chưa gọi (vượt giới hạn lô)</span><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['skipped'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></div>
                                    <div class="alt-kpi"><span>Không tìm thấy</span><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['notFound'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></div>
                                    <div class="alt-kpi"><span>Đầu vào lỗi</span><x-admin.pending-value target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><strong>@if ($batchResult !== null){{ number_format((int) ($sum['invalid'] ?? 0)) }} @else &nbsp; @endif</strong></x-admin.pending-value></div>
                                </div>

                                <div style="margin-top: 0.9rem;" x-data="{ copiedAll: false, copyError: false, copiedFor: null, copyToken: 0, retryingPending: false }">
                                    <div class="alt-form-footer">
                                        <span class="alt-muted-note">
                                            <x-admin.pending-value target="runBatchLookup,retryBatchPending" size="long" pending="checking" visible="showPending">@if ($batchResult !== null)Hạn mức còn lại: API mới {{ number_format((int) ($lim['apiRemaining'] ?? 0)) }} · Bộ nhớ đệm {{ number_format((int) ($lim['dbRemaining'] ?? 0)) }} @else &nbsp; @endif</x-admin.pending-value>
                                        </span>
                                        <div class="alt-chunk-buttons">
                                            @if ($allAffLinks !== '')
                                                <button type="button" class="alt-chunk-btn" x-bind:inert="checking" x-bind:style="checking ? { visibility: 'hidden' } : {}"
                                                    x-on:click="if (!checking) {
                                                        const sequence = taskState.sequence;
                                                        const token = ++copyToken;
                                                        copyText(@js($allAffLinks)).then(ok => {
                                                            if (checking || taskState.sequence !== sequence || token !== copyToken) return;
                                                            copiedFor = sequence;
                                                            copyError = !ok;
                                                            copiedAll = ok;
                                                            if (ok) setTimeout(() => {
                                                                if (!checking && taskState.sequence === sequence && token === copyToken) copiedAll = false;
                                                            }, 1800);
                                                        });
                                                    }">
                                                    <span x-text="copiedAll && (checking || copiedFor === taskState.sequence) ? 'Đã sao chép toàn bộ link!' : 'Sao chép toàn bộ link affiliate'"></span>
                                                </button>
                                            @endif
                                            @if ($pendingCount > 0)
                                                <x-filament::button
                                                    type="button"
                                                    color="warning"
                                                    size="sm"
                                                    :loading-indicator="false"
                                                    class="admin-retain-tab-text"
                                                    style="position:relative;"
                                                    x-on:click="if (!checking) {
                                                        retryingPending = true;
                                                        submitQuery('retryBatchPending').finally(() => { retryingPending = false; });
                                                    }"
                                                    x-bind:aria-disabled="checking ? 'true' : null"
                                                    x-bind:aria-label="checking && retryingPending ? 'Đang quét lại' : null"
                                                    x-bind:inert="checking && !retryingPending"
                                                    x-bind:style="checking && !retryingPending ? { visibility: 'hidden' } : {}"
                                                    wire:loading.attr="disabled"
                                                    wire:target="resetBatchFilters"
                                                >
                                                    <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="retryBatchPending">
                                                        <span class="admin-btn-inline__label" style="display:inline-grid;grid-template-columns:minmax(0,1fr);min-inline-size:0;">
                                                            <span style="grid-area:1/1;" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}">Quét lại {{ $pendingCount }} mục cần làm mới</span>
                                                            <span x-cloak x-show="checking && retryingPending" style="grid-area:1/1;">Đang quét lại</span>
                                                        </span>
                                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                                    </span>
                                                </x-filament::button>
                                            @endif
                                        </div>
                                    </div>
                                    <span class="fi-sr-only" role="status" aria-live="polite" x-text="!checking && copiedAll && copiedFor === taskState.sequence ? 'Đã sao chép toàn bộ link affiliate vào bộ nhớ tạm.' : ''"></span>
                                    <p x-show="copyError && (checking || copiedFor === taskState.sequence)" x-cloak role="alert" class="alt-warn-note" style="margin-top: 0.65rem;" x-bind:aria-hidden="checking ? 'true' : null" x-bind:style="checking ? { visibility: 'hidden' } : {}">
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
                                            <tbody x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null">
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
                                                            <x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending">
                                                                <span class="alt-badge {{ $rowStatus === 'success' ? 'alt-badge--ok' : ($rowStatus === 'stale' ? 'alt-badge--warn' : 'alt-badge--neutral') }}">{{ $rowStatusLabel }}</span>
                                                            </x-admin.pending-value>
                                                            @if (! empty($row['reason']))
                                                                <div class="alt-prod-sub"><x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="medium" pending="checking" visible="showPending">{{ $row['reason'] }}</x-admin.pending-value></div>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            @if (is_array($prod))
                                                                <div class="alt-prod-cell">
                                                                    <span style="display:grid;flex:none;inline-size:2.5rem;block-size:2.5rem;" aria-hidden="true">
                                                                        <span style="grid-area:1/1;" x-bind:style="checking ? { visibility: 'hidden' } : {}">
                                                                            @if (! empty($prod['product_image']))
                                                                                <img src="{{ $prod['product_image'] }}" alt="" width="40" height="40" loading="lazy">
                                                                            @else
                                                                                <span class="alt-prod-thumb-fallback" aria-hidden="true">
                                                                                    <x-filament::icon icon="heroicon-o-shopping-bag" />
                                                                                </span>
                                                                            @endif
                                                                        </span>
                                                                        <span x-show="showPending" x-cloak class="admin-shimmer" style="grid-area:1/1;border-radius:.45rem;"></span>
                                                                    </span>
                                                                    <div>
                                                                        <div class="alt-prod-name"><x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="long" pending="checking" visible="showPending">{{ $prod['product_name'] ?? ('#'.$row['item_id']) }}</x-admin.pending-value></div>
                                                                        <div class="alt-prod-sub"><x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="medium" pending="checking" visible="showPending">#{{ $row['item_id'] }}
                                                                            @if (! empty($prod['is_xtra'])) · <strong>Hoa hồng Xtra</strong> @endif
                                                                            @if (! empty($prod['cat_name'])) · {{ $prod['cat_name'] }} @endif</x-admin.pending-value></div>
                                                                    </div>
                                                                </div>
                                                            @else
                                                                <x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="long" pending="checking" visible="showPending"><code>{{ $row['input'] }}</code></x-admin.pending-value>
                                                            @endif
                                                        </td>
                                                        <td class="num"><span style="display:flex;justify-content:flex-end;"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending">{{ ! empty($prod['product_price_vnd']) ? number_format((int) $prod['product_price_vnd'], 0, ',', '.').'đ' : '-' }}</x-admin.pending-value></span></td>
                                                        <td class="num">
                                                            @if (! empty($prod['estimated_commission_rate']))
                                                                <span style="display:flex;justify-content:flex-end;">
                                                                    <x-admin.pending-value :intrinsic-neutral="true" align="end" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending">
                                                                        <strong>{{ $prod['estimated_commission_rate'] }}%</strong>
                                                                    </x-admin.pending-value>
                                                                </span>
                                                                @if (! empty($prod['estimated_commission_vnd']))
                                                                    <div class="alt-prod-sub" style="display:flex;justify-content:flex-end;">
                                                                        <x-admin.pending-value :intrinsic-neutral="true" align="end" target="runBatchLookup,retryBatchPending" size="medium" pending="checking" visible="showPending">
                                                                            {{ number_format((int) $prod['estimated_commission_vnd'], 0, ',', '.') }}đ
                                                                        </x-admin.pending-value>
                                                                    </div>
                                                                @endif
                                                            @else
                                                                <span style="display:flex;justify-content:flex-end;">
                                                                    <x-admin.pending-value :intrinsic-neutral="true" align="end" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending">-</x-admin.pending-value>
                                                                </span>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            @if (! empty($row['aff_link']))
                                                                <x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending"><a href="{{ $row['aff_link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở link ↗</a></x-admin.pending-value>
                                                            @else
                                                                <x-admin.pending-value :intrinsic-neutral="true" target="runBatchLookup,retryBatchPending" size="short" pending="checking" visible="showPending">-</x-admin.pending-value>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @else
                                    @if ($batchResult !== null)
                                        <div class="admin-empty-state" style="margin-top: 1rem;" x-bind:inert="checking" x-bind:style="checking ? { visibility: 'hidden' } : {}">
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
                                @endif
                            </x-filament::section>
                        </x-admin.pending-query>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>

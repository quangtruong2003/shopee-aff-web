<x-filament-panels::page>
    <div class="alt-tools-page">
        @if (! $isConfigured)
            <x-filament::section heading="Chưa cấu hình AddLiveTag API Key" description="Vào Cài đặt hệ thống → mục AddLiveTag API để nhập X-API-Key trước khi dùng bộ công cụ này.">
                <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl()" color="primary">
                    Mở Cài đặt hệ thống
                </x-filament::button>
            </x-filament::section>
        @else
            <div class="alt-tabs" role="tablist" aria-label="Công cụ AddLiveTag">
                <button type="button" role="tab" wire:click="setTab('market')"
                    class="alt-tab {{ $activeTab === 'market' ? 'is-active' : '' }}"
                    aria-selected="{{ $activeTab === 'market' ? 'true' : 'false' }}">
                    Phân tích thị trường
                </button>
                <button type="button" role="tab" wire:click="setTab('live')"
                    class="alt-tab {{ $activeTab === 'live' ? 'is-active' : '' }}"
                    aria-selected="{{ $activeTab === 'live' ? 'true' : 'false' }}">
                    Gợi ý giỏ Shopee Live
                </button>
                <button type="button" role="tab" wire:click="setTab('batch')"
                    class="alt-tab {{ $activeTab === 'batch' ? 'is-active' : '' }}"
                    aria-selected="{{ $activeTab === 'batch' ? 'true' : 'false' }}">
                    Tra cứu hàng loạt (Batch 100)
                </button>
            </div>

            {{-- TAB 1: MARKET SEARCH --}}
            @if ($activeTab === 'market')
                <x-filament::section heading="Phân tích thị trường Shopee theo từ khóa" description="Không tiêu quota nguồn Shopee — tổng hợp doanh thu, mức cạnh tranh (HHI), điểm Blue Ocean và danh sách top sản phẩm.">
                    <form wire:submit="runMarketSearch" class="alt-form">
                        <div class="alt-filter-grid">
                            <label class="alt-field alt-field--wide">
                                <span>Từ khóa sản phẩm</span>
                                <input type="text" wire:model="marketQuery" required maxlength="200" placeholder="VD: áo mưa, kem chống nắng, bình giữ nhiệt..." class="alt-input">
                            </label>
                            <label class="alt-field">
                                <span>Sắp xếp theo</span>
                                <select wire:model="marketSort" class="alt-input">
                                    <option value="revenue_all">Doanh thu tổng</option>
                                    <option value="revenue_30d">Doanh thu 30 ngày</option>
                                    <option value="sales">Lượt bán lũy kế</option>
                                    <option value="sold_30d">Lượt bán 30 ngày</option>
                                    <option value="comm_rate">Hoa hồng % cao nhất</option>
                                    <option value="growth">Tăng trưởng 7N/30N</option>
                                    <option value="rating_star">Đánh giá sao</option>
                                    <option value="price">Giá bán</option>
                                </select>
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
                                <span>Số dòng trả về</span>
                                <select wire:model="marketLimit" class="alt-input">
                                    <option value="20">20 sản phẩm</option>
                                    <option value="50">50 sản phẩm</option>
                                    <option value="100">100 sản phẩm</option>
                                </select>
                            </label>
                        </div>

                        <div class="alt-form-footer">
                            <label class="alt-checkbox">
                                <input type="checkbox" wire:model="marketIncludeGifts">
                                <span>Tính cả sản phẩm quà tặng không bán riêng</span>
                            </label>
                            <x-filament::button type="submit" color="primary" icon="heroicon-o-magnifying-glass" wire:loading.attr="disabled">
                                Phân tích thị trường
                            </x-filament::button>
                        </div>
                    </form>
                </x-filament::section>

                @if ($marketResult)
                    @php
                        $m = $marketResult['market'] ?? [];
                        $l30 = $marketResult['last30Days'] ?? [];
                        $gifts = $marketResult['giftsExcluded'] ?? [];
                        $qInfo = $marketResult['query'] ?? [];
                        $hhi = (float) ($m['hhi'] ?? 0);
                        $hhiLabel = $hhi < 0.15 ? 'Phân tán (dễ vào)' : ($hhi < 0.25 ? 'Trung bình' : 'Tập trung cao');
                        $blueScore = round((float) ($m['blueOceanScore'] ?? 0), 1);
                    @endphp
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
                                <strong>{{ number_format(((float) ($m['avgCommissionRate'] ?? 0)) * 100, 1) }}% · Max {{ number_format(((float) ($m['maxCommissionRate'] ?? 0)) * 100, 1) }}%</strong>
                                <small>HHI {{ number_format($hhi, 4) }} ({{ $hhiLabel }})</small>
                            </div>
                            <div class="alt-kpi alt-kpi--accent">
                                <span>Blue Ocean Score</span>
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
                                            <th>Sản phẩm</th>
                                            <th class="num">Giá</th>
                                            <th class="num">HH %</th>
                                            <th class="num">Bán 7N / 30N</th>
                                            <th class="num">Tăng trưởng</th>
                                            <th class="num">Doanh thu 30N</th>
                                            <th>Liên kết</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($marketResult['products'] as $p)
                                            <tr>
                                                <td>
                                                    <div class="alt-prod-cell">
                                                        @if (! empty($p['imageUrl']))
                                                            <img src="{{ $p['imageUrl'] }}" alt="" width="40" height="40" loading="lazy">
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
                        @endif
                    </x-filament::section>
                @endif
            @endif

            {{-- TAB 2: LIVE CART SUGGEST --}}
            @if ($activeTab === 'live')
                <x-filament::section heading="Gợi ý giỏ Shopee Live" description="Tự động lọc sản phẩm bán chạy, đang tăng tốc hoặc hoa hồng cao và chia sẵn từng cụm ≤100 link để dán trực tiếp vào giỏ Live.">
                    <form wire:submit="runLiveCartSuggest" class="alt-form">
                        <div class="alt-filter-grid">
                            <label class="alt-field">
                                <span>Chế độ gợi ý</span>
                                <select wire:model="liveMode" class="alt-input">
                                    <option value="hot">Bán chạy nhất (hot)</option>
                                    <option value="rising">Đang tăng tốc (rising)</option>
                                    <option value="commission">Hoa hồng cao (commission)</option>
                                </select>
                            </label>
                            <label class="alt-field alt-field--wide">
                                <span>Từ khóa lọc (tùy chọn)</span>
                                <input type="text" wire:model="liveQuery" maxlength="200" placeholder="Bỏ trống để lấy toàn sàn..." class="alt-input">
                            </label>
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
                                <select wire:model="liveLimit" class="alt-input">
                                    <option value="30">30 sản phẩm</option>
                                    <option value="50">50 sản phẩm</option>
                                    <option value="100">100 sản phẩm</option>
                                    <option value="200">200 sản phẩm</option>
                                </select>
                            </label>
                            <label class="alt-field">
                                <span>Tối đa SP / 1 shop</span>
                                <input type="number" wire:model="liveMaxPerShop" min="1" max="20" class="alt-input">
                            </label>
                        </div>

                        <div class="alt-form-footer">
                            <span class="alt-muted-note">Dữ liệu giỏ Live được làm mới mỗi đêm (~04:30 giờ VN).</span>
                            <x-filament::button type="submit" color="primary" icon="heroicon-o-bolt" wire:loading.attr="disabled">
                                Lấy danh sách giỏ Live
                            </x-filament::button>
                        </div>
                    </form>
                </x-filament::section>

                @if ($liveResult)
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
                                <span>Kho ứng viên (pool)</span>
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
                            <div class="alt-chunks" style="margin-top: 1rem;" x-data="{ copied: -1 }">
                                <span class="alt-muted-note">Sao chép nhanh cụm link dán giỏ Live (mỗi cụm ≤100 link):</span>
                                <div class="alt-chunk-buttons">
                                    @foreach ($liveResult['chunks'] as $idx => $chunk)
                                        @php $chunkText = implode("\n", array_filter(is_array($chunk) ? $chunk : [])); @endphp
                                        <button type="button" class="alt-chunk-btn"
                                            x-on:click="navigator.clipboard.writeText(@js($chunkText)); copied = {{ $idx }}; setTimeout(() => copied = -1, 1800)">
                                            <span x-text="copied === {{ $idx }} ? 'Đã sao chép cụm {{ $idx + 1 }}!' : 'Copy cụm {{ $idx + 1 }} ({{ is_array($chunk) ? count($chunk) : 0 }} link)'"></span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if (! empty($liveResult['items']))
                            <div class="alt-table-wrap" style="margin-top: 1rem;">
                                <table class="alt-table">
                                    <thead>
                                        <tr>
                                            <th>Sản phẩm</th>
                                            <th class="num">Giá</th>
                                            <th class="num">HH %</th>
                                            <th class="num">Ước tính HH</th>
                                            <th class="num">Bán 7N / 30N</th>
                                            <th class="num">Điểm</th>
                                            <th>Link</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($liveResult['items'] as $item)
                                            <tr>
                                                <td>
                                                    <div class="alt-prod-cell">
                                                        @if (! empty($item['image']))
                                                            <img src="{{ $item['image'] }}" alt="" width="40" height="40" loading="lazy">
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
                        @endif
                    </x-filament::section>
                @endif
            @endif

            {{-- TAB 3: BATCH PRODUCT DATA --}}
            @if ($activeTab === 'batch')
                <x-filament::section heading="Tra cứu & tạo link hàng loạt (Product Data Batch API)" description="Tra cứu tối đa 100 sản phẩm trong 1 request. Ưu tiên trả từ cache (~2.000 SP/phút), tự động giãn nhịp nếu nguồn Shopee chạm trần.">
                    @if ($sourceCooldownSeconds > 0)
                        <p class="alt-warn-note" style="margin-bottom: 0.75rem;">
                            Nguồn Shopee đang trong thời gian giãn nhịp ({{ $sourceCooldownSeconds }}s). Hệ thống tự động ưu tiên đọc từ cache (`cache_only=1`).
                        </p>
                    @endif

                    <form wire:submit="runBatchLookup" class="alt-form">
                        <label class="alt-field">
                            <span>Danh sách Item ID hoặc URL gốc Shopee (tối đa 100 dòng — không dán link rút gọn)</span>
                            <textarea wire:model="batchInput" rows="5" placeholder="1589295236&#10;45364504028&#10;https://shopee.vn/product/1806348695/45364504028" class="alt-input"></textarea>
                        </label>
                        <div class="alt-filter-grid">
                            <label class="alt-field">
                                <span>Giới hạn gọi nguồn mỗi lô (max_api: 0–50)</span>
                                <input type="number" wire:model="batchMaxApi" min="0" max="50" class="alt-input">
                            </label>
                            <label class="alt-field">
                                <span>Sub 1 (tùy chọn)</span>
                                <input type="text" wire:model="batchSub1" maxlength="50" placeholder="VD: kol_admin" class="alt-input">
                            </label>
                            <label class="alt-field">
                                <span>Sub 2 (tùy chọn)</span>
                                <input type="text" wire:model="batchSub2" maxlength="50" placeholder="VD: batch_deal" class="alt-input">
                            </label>
                        </div>

                        <div class="alt-form-footer">
                            <label class="alt-checkbox">
                                <input type="checkbox" wire:model="batchCacheOnly">
                                <span>Chỉ đọc từ cache (không tốn quota API nguồn)</span>
                            </label>
                            <x-filament::button type="submit" color="primary" icon="heroicon-o-squares-2x2" wire:loading.attr="disabled">
                                Tra cứu hàng loạt
                            </x-filament::button>
                        </div>
                    </form>
                </x-filament::section>

                @if ($batchResult)
                    @php
                        $sum = $batchResult['summary'] ?? [];
                        $lim = $batchResult['limits'] ?? [];
                        $pendingCount = (int) ($sum['stale'] ?? 0) + (int) ($sum['skipped'] ?? 0);
                        $allAffLinks = collect($batchResult['products'] ?? [])
                            ->pluck('aff_link')
                            ->filter()
                            ->implode("\n");
                    @endphp
                    <x-filament::section heading="Kết quả Batch ({{ (int) ($batchResult['returned'] ?? 0) }} / {{ (int) ($batchResult['requested'] ?? 0) }} sản phẩm)">
                        <div class="alt-kpi-strip">
                            <div class="alt-kpi"><span>Từ Cache</span><strong>{{ number_format((int) ($sum['fromCache'] ?? 0)) }}</strong></div>
                            <div class="alt-kpi"><span>Gọi API mới</span><strong>{{ number_format((int) ($sum['fromApi'] ?? 0)) }}</strong></div>
                            <div class="alt-kpi"><span>Bản cũ (stale)</span><strong>{{ number_format((int) ($sum['stale'] ?? 0)) }}</strong></div>
                            <div class="alt-kpi"><span>Chưa gọi (skipped)</span><strong>{{ number_format((int) ($sum['skipped'] ?? 0)) }}</strong></div>
                            <div class="alt-kpi"><span>Không tìm thấy</span><strong>{{ number_format((int) ($sum['notFound'] ?? 0)) }}</strong></div>
                            <div class="alt-kpi"><span>Đầu vào lỗi</span><strong>{{ number_format((int) ($sum['invalid'] ?? 0)) }}</strong></div>
                        </div>

                        <div class="alt-form-footer" style="margin-top: 0.9rem;" x-data="{ copiedAll: false }">
                            <span class="alt-muted-note">
                                Quota còn: API {{ number_format((int) ($lim['apiRemaining'] ?? 0)) }} · Cache {{ number_format((int) ($lim['dbRemaining'] ?? 0)) }}
                            </span>
                            <div class="alt-chunk-buttons">
                                @if ($allAffLinks !== '')
                                    <button type="button" class="alt-chunk-btn"
                                        x-on:click="navigator.clipboard.writeText(@js($allAffLinks)); copiedAll = true; setTimeout(() => copiedAll = false, 1800)">
                                        <span x-text="copiedAll ? 'Đã copy toàn bộ link affiliate!' : 'Copy toàn bộ link affiliate'"></span>
                                    </button>
                                @endif
                                @if ($pendingCount > 0)
                                    <x-filament::button type="button" color="warning" size="sm" wire:click="retryBatchPending">
                                        Quét lại {{ $pendingCount }} mục stale/skipped
                                    </x-filament::button>
                                @endif
                            </div>
                        </div>

                        <div class="alt-table-wrap" style="margin-top: 1rem;">
                            <table class="alt-table">
                                <thead>
                                    <tr>
                                        <th>Trạng thái</th>
                                        <th>Sản phẩm</th>
                                        <th class="num">Giá</th>
                                        <th class="num">HH tổng (Shop + Sàn)</th>
                                        <th>Link Affiliate</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($batchResult['products'] ?? [] as $row)
                                        @php $prod = $row['product'] ?? null; @endphp
                                        <tr>
                                            <td>
                                                <span class="alt-badge {{ ($row['status'] ?? '') === 'success' ? 'alt-badge--ok' : (($row['status'] ?? '') === 'stale' ? 'alt-badge--warn' : 'alt-badge--neutral') }}">
                                                    {{ $row['status'] ?? 'error' }}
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
                                                        @endif
                                                        <div>
                                                            <div class="alt-prod-name">{{ $prod['product_name'] ?? ('#'.$row['item_id']) }}</div>
                                                            <div class="alt-prod-sub">
                                                                #{{ $row['item_id'] }}
                                                                @if (! empty($prod['is_xtra'])) · <strong>Xtra</strong> @endif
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
                    </x-filament::section>
                @endif
            @endif
        @endif
    </div>
</x-filament-panels::page>

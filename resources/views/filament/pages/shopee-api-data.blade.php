<x-filament-panels::page>
    @php
        $session = $this->sessionContext;
        $tabs = [
            'offers' => 'Tra ưu đãi',
            'reports' => 'Báo cáo',
            'feeds' => 'Bộ dữ liệu',
            'shortlinks' => 'Rút gọn link',
        ];
        $apiNames = ['offers' => 'Offer', 'feeds' => 'Product Feeds', 'shortlinks' => 'Shortlink'];
        $portalLabels = [
            'ready' => 'Portal Cookie sẵn sàng',
            'verified' => 'Portal Cookie sẵn sàng',
            'unconfigured' => 'Chưa cấu hình Portal Cookie',
            'unverified' => 'Portal Cookie chưa xác minh',
            'cookie_expired' => 'Portal hết hạn',
            'needs_login' => 'Portal Cookie cần đăng nhập lại',
            'verification_required' => 'Portal Cookie cần xác minh',
            'rate_limited' => 'Portal Cookie đang bị giới hạn',
            'account_mismatch' => 'Tài khoản Portal Cookie không khớp',
        ];
        $offerLabels = ['shop' => 'Gian hàng', 'shopee' => 'Chiến dịch Shopee', 'product' => 'Sản phẩm'];
        $money = static fn ($value) => $value === null ? '—' : number_format((int) $value, 0, ',', '.').' đ';
        $percent = static fn ($value) => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',').'%';
        $cell = static function (mixed $value): string {
            if ($value === null) {
                return '—';
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            if (is_scalar($value)) {
                return mb_strimwidth((string) $value, 0, 120, '…');
            }

            return mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 120, '…');
        };
    @endphp

    <div class="space-y-4 admin-tool-api-workspace" x-data="{ adminQueryTasks: {} }">
        <x-filament::section class="admin-tool-connection">
            <x-slot name="heading">Kết nối Shopee</x-slot>
            <div class="admin-tool-connection-summary">
                <div class="admin-tool-connection-info">
                    <p class="text-sm font-medium text-gray-950 dark:text-white">
                        Tài khoản: {{ $session['affiliate_masked'] ?? 'Chưa xác định' }}
                    </p>
                    <div class="admin-tool-connection-status">
                        <x-filament::badge :color="$session['portal_available'] ? 'success' : 'warning'">
                            {{ $portalLabels[$session['portal_status']] ?? 'Trạng thái Portal: '.$session['portal_status'] }}
                        </x-filament::badge>
                        <x-filament::badge :color="$session['worker_available'] ? 'success' : 'gray'">
                            {{ $session['worker_available'] ? 'LG Worker đã cấu hình' : 'LG Worker chưa cấu hình' }}
                        </x-filament::badge>
                    </div>
                </div>
                <p class="admin-tool-connection-warning">
                    @unless ($session['portal_available']) Kiểm tra phiên Portal trước khi truy vấn. @endunless
                    Chỉ gọi Shopee khi chạy tác vụ.
                </p>
                <div class="admin-tool-connection-actions">
                    <x-filament::link icon="heroicon-o-arrow-right" class="admin-tool-manage-link" :href="\App\Filament\Pages\ShopeeBrowserWorker::getUrl()">
                        Quản lý kết nối
                    </x-filament::link>
                    @if ($session['last_checked_at'])
                        <details class="admin-tool-connection-detail">
                            <summary>Chi tiết kiểm tra <x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                            <p class="admin-tool-connection-warning">Kiểm tra lần trước: {{ $session['last_checked_at'] }}</p>
                        </details>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <div class="alt-tabs" role="tablist" aria-label="API Shopee"
            x-data
            x-on:keydown="
                const tabs = [...$el.querySelectorAll('[role=tab]')];
                const i = tabs.indexOf($event.target);
                if (i < 0) return;
                const next = { ArrowRight: (i + 1) % tabs.length, ArrowLeft: (i + tabs.length - 1) % tabs.length,
                    Home: 0, End: tabs.length - 1 }[$event.key];
                if (next === undefined) return;
                $event.preventDefault();
                tabs[next].focus();
                if (tabs[next].getAttribute('aria-selected') !== 'true') tabs[next].click();
            "
        >
            @foreach ($tabs as $tabKey => $tabLabel)
                <button
                    type="button"
                    role="tab"
                    id="api-tab-{{ $tabKey }}"
                    aria-controls="api-tabpanel"
                    @isset($apiNames[$tabKey]) aria-label="{{ $tabLabel }} ({{ $apiNames[$tabKey] }})" @endisset
                    aria-selected="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === $tabKey ? '0' : '-1' }}"
                    wire:click="setTab('{{ $tabKey }}')"
                    class="alt-tab {{ $activeTab === $tabKey ? 'is-active' : '' }}"
                >
                    {{ $tabLabel }}
                </button>
            @endforeach
        </div>

        <div role="tabpanel" id="api-tabpanel" aria-labelledby="api-tab-{{ $activeTab }}">
            @if ($activeTab === 'offers')
                <x-filament::section heading="Tra cứu ưu đãi" description="Chọn gian hàng, chiến dịch hoặc sản phẩm. Ưu đãi sản phẩm cần kết nối Worker.">
                    <x-admin.pending-query target="runOffers" :retain-failure="true" :validation-fields="['offerType', 'offerKeyword', 'offerShopId', 'offerPage', 'offerLimit']" announcement="Đang tải kết quả ưu đãi Shopee.">
                        <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                            <div class="alt-filter-grid">
                                <label class="alt-field">
                                    <span>Nhóm ưu đãi</span>
                                    <span class="admin-tool-select-control">
                                        <select wire:model="offerType" x-bind:disabled="checking" class="alt-input">
                                            @foreach ($offerLabels as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                    </span>
                                </label>
                                <label class="alt-field">
                                    <span>Từ khóa (tùy chọn)</span>
                                    <input type="text" wire:model="offerKeyword" x-bind:readonly="checking" maxlength="120" class="alt-input" placeholder="VD: áo dài">
                                </label>
                            </div>
                            @php
                                $offerAdvanced = collect([filled($offerShopId), $offerPage !== 1, $offerLimit !== 20])->filter()->count();
                            @endphp
                            <details class="admin-tool-advanced" @if($offerAdvanced || $errors->hasAny(['offerShopId','offerPage','offerLimit'])) open @endif x-data x-on:invalid.capture="$el.open = true">
                                <summary><span class="admin-tool-advanced-copy"><span>Bộ lọc bổ sung</span><span class="admin-tool-advanced-meta">{{ $offerAdvanced ? $offerAdvanced.' thay đổi đang dùng' : 'Mặc định · Trang 1 · 20 dòng' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                <div class="admin-tool-advanced-body alt-filter-grid">
                                <label class="alt-field">
                                    <span>Shop ID (tùy chọn)</span>
                                    <input type="text" wire:model="offerShopId" x-bind:readonly="checking" maxlength="20" inputmode="numeric" class="alt-input" placeholder="VD: 123456">
                                </label>
                                <label class="alt-field">
                                    <span>Trang</span>
                                    <input type="number" wire:model.number="offerPage" x-bind:readonly="checking" min="1" max="100" class="alt-input">
                                </label>
                                <label class="alt-field">
                                    <span>Số dòng / trang</span>
                                    <input type="number" wire:model.number="offerLimit" x-bind:readonly="checking" min="1" max="50" class="alt-input">
                                </label>
                                </div>
                            </details>
                            @error('offerType') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            @error('offerKeyword') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            @error('offerShopId') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            @error('offerPage') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            @error('offerLimit') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            <x-filament::button type="submit" icon="heroicon-o-magnifying-glass" wire:loading.attr="disabled" wire:target="runOffers" x-bind:disabled="checking">
                                Tra cứu ưu đãi
                            </x-filament::button>
                        </form>

                        <div class="mt-4 space-y-3" data-offer-results x-bind:aria-busy="checking ? 'true' : 'false'">
                            <p x-cloak x-show="transportFailed && !checking" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">Không nhận được kết quả mới. Hãy kiểm tra kết nối rồi thử lại.</p>
                            <div x-cloak x-show="!checking && !requestRejected && !!$wire.offerError" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $offerError }}</div>
                            <p x-cloak x-show="!$wire.offerResult && !$wire.offerError && ((!checking && !requestRejected) || (checking && retainSettledShape && !showPending))" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Chưa có kết quả. Chọn nhóm ưu đãi, rồi bấm Tra cứu ưu đãi.</p>

                            <p x-cloak x-show="showPending || (!!$wire.offerResult && !$wire.offerError && (checking ? retainSettledShape : !requestRejected))" class="text-sm text-gray-700 dark:text-gray-200">
                                <span style="display:grid;grid-template-columns:minmax(0,1fr)">
                                    <span style="grid-area:1/1;min-inline-size:0">
                                        <x-admin.pending-value target="runOffers" size="long" pending="checking" visible="showPending && !longPending">
                                            @if ($offerResult)
                                                {{ $offerLabels[$offerResult['type']] ?? 'Offer' }} · Trang {{ $offerResult['page'] }} · {{ count($offerResult['items']) }} dòng
                                                @if ($offerResult['has_next_page']) · còn trang sau @endif
                                                · {{ $offerResult['checked_at'] }}
                                            @endif
                                        </x-admin.pending-value>
                                    </span>
                                    <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center">Vẫn đang chờ dữ liệu…</span>
                                </span>
                            </p>
                            <p x-cloak x-show="!checking && !requestRejected && $wire.offerResult?.items?.length === 0 && !$wire.offerError" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Shopee không trả về dữ liệu phù hợp.</p>

                            {{-- The five fixed columns belong to this actual results table. A cold request
                                 has one neutral row slot; returned rows always use the same cell markup. --}}
                            <div wire:key="offer-table-host" data-offer-table-host x-cloak x-show="showPending || ($wire.offerResult?.items?.length > 0 && !$wire.offerError && (checking ? retainSettledShape : !requestRejected))" class="alt-table-wrap overflow-x-auto">
                                <table class="alt-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Tên / Sản phẩm</th>
                                            <th scope="col">ID</th>
                                            <th scope="col" class="num">Giá</th>
                                            <th scope="col" class="num">Hoa hồng</th>
                                            <th scope="col">Link</th>
                                        </tr>
                                    </thead>
                                    <tbody x-bind:aria-hidden="(checking || requestRejected) ? 'true' : null" x-bind:inert="checking || requestRejected">
                                        @foreach (($offerResult['items'] ?? []) ?: [null] as $item)
                                            <tr>
                                                <td>
                                                    <x-admin.pending-value target="runOffers" :intrinsic-neutral="true" size="long" pending="checking" visible="showPending">
                                                        @if ($item !== null)
                                                            <span class="flex items-center gap-2">
                                                                @if (! empty($item['image']))
                                                                    <img src="{{ $item['image'] }}" alt="" width="36" height="36" loading="lazy" class="rounded-md object-cover">
                                                                @endif
                                                                <span>{{ $item['name'] ?? '—' }}</span>
                                                            </span>
                                                            @if (! empty($item['shop_name']))
                                                                <span class="text-xs text-gray-600 dark:text-gray-300" style="display:block">{{ $item['shop_name'] }}</span>
                                                            @endif
                                                        @endif
                                                    </x-admin.pending-value>
                                                </td>
                                                <td class="text-xs">
                                                    <x-admin.pending-value target="runOffers" :intrinsic-neutral="true" pending="checking" visible="showPending">
                                                        @if (! empty($item['item_id'])) SP: {{ $item['item_id'] }}<br>@endif
                                                        @if (! empty($item['shop_id'])) Shop: {{ $item['shop_id'] }}@endif
                                                    </x-admin.pending-value>
                                                </td>
                                                <td class="num">
                                                    <x-admin.pending-value target="runOffers" :intrinsic-neutral="true" size="short" align="end" pending="checking" visible="showPending">
                                                        @if ($item !== null){{ $money($item['price_vnd'] ?? null) }}@endif
                                                    </x-admin.pending-value>
                                                </td>
                                                <td class="num">
                                                    <x-admin.pending-value target="runOffers" :intrinsic-neutral="true" size="short" align="end" pending="checking" visible="showPending">
                                                        @if ($item !== null){{ $percent($item['commission_rate'] ?? null) }}@endif
                                                    </x-admin.pending-value>
                                                </td>
                                                <td>
                                                    <x-admin.pending-value target="runOffers" :intrinsic-neutral="true" size="short" pending="checking" visible="showPending">
                                                        @if (! empty($item['link']))
                                                            <a href="{{ $item['link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">Mở ↗</a>
                                                        @elseif ($item !== null)
                                                            —
                                                        @endif
                                                    </x-admin.pending-value>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </x-admin.pending-query>
                </x-filament::section>
            @elseif ($activeTab === 'reports')
                <x-filament::section heading="Báo cáo chuyển đổi" description="Báo cáo conversionReport / validatedReport theo ngày; tối đa 100 dòng đầu.">
                    <x-admin.pending-query target="runReport" :retain-failure="true" :validation-fields="['reportType', 'reportFrom', 'reportTo', 'reportPage', 'reportSize']" announcement="Đang tải kết quả báo cáo Shopee.">
                        <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form admin-tool-report-form">
                            <div class="alt-filter-grid admin-tool-report-grid">
                                <label class="alt-field">
                                    <span>Loại báo cáo</span>
                                    <span class="admin-tool-select-control">
                                        <select wire:model="reportType" x-bind:disabled="checking" class="alt-input">
                                            <option value="conversion">Báo cáo chuyển đổi</option>
                                            <option value="validated">Báo cáo đã xác thực</option>
                                        </select>
                                        <x-filament::icon icon="heroicon-o-chevron-down" aria-hidden="true" />
                                    </span>
                                </label>
                                <div class="admin-tool-report-dates">
                                    <label class="alt-field">
                                        <span>Từ ngày</span>
                                        <input type="date" wire:model="reportFrom" x-bind:readonly="checking" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Đến ngày</span>
                                        <input type="date" wire:model="reportTo" x-bind:readonly="checking" class="alt-input">
                                    </label>
                                </div>
                            </div>
                            @php
                                $reportAdvanced = (int)($reportPage !== 1) + (int)($reportSize !== 20);
                            @endphp
                            <details class="admin-tool-advanced" @if($reportAdvanced || $errors->hasAny(['reportPage','reportSize'])) open @endif x-data x-on:invalid.capture="$el.open = true">
                                <summary><span class="admin-tool-advanced-copy"><span>Phân trang</span><span class="admin-tool-advanced-meta">{{ $reportAdvanced ? $reportAdvanced.' thay đổi đang dùng' : 'Mặc định · Trang 1 · 20 dòng' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                <div class="admin-tool-advanced-body alt-filter-grid">
                                <label class="alt-field">
                                    <span>Trang</span>
                                    <input type="number" wire:model.number="reportPage" min="1" max="100" x-bind:readonly="checking" class="alt-input">
                                </label>
                                <label class="alt-field">
                                    <span>Số dòng / trang</span>
                                    <input type="number" wire:model.number="reportSize" min="1" max="100" x-bind:readonly="checking" class="alt-input">
                                </label>
                                </div>
                            </details>
                            @foreach (['reportType', 'reportFrom', 'reportTo', 'reportPage', 'reportSize'] as $field)
                                @error($field) <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            @endforeach
                            <x-filament::button type="submit" icon="heroicon-o-document-chart-bar" wire:loading.attr="disabled" wire:target="runReport" x-bind:disabled="checking">
                                Lấy báo cáo
                            </x-filament::button>
                        </form>

                        <div class="mt-4 space-y-3" data-api-report-results x-bind:aria-busy="checking ? 'true' : 'false'">
                            <p x-cloak x-show="transportFailed && !checking" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">Không nhận được kết quả mới. Hãy kiểm tra kết nối rồi thử lại.</p>
                            <div x-cloak x-show="!checking && !requestRejected && !!$wire.reportError" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $reportError }}</div>
                            <p x-cloak x-show="!$wire.reportResult && !$wire.reportError && ((!checking && !requestRejected) || (checking && retainSettledShape && !showPending))" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Chưa có kết quả. Chọn khoảng ngày rồi bấm lấy báo cáo.</p>

                            <p x-cloak x-show="showPending || (!!$wire.reportResult && !$wire.reportError && (checking ? retainSettledShape : !requestRejected))" class="text-sm text-gray-700 dark:text-gray-200">
                                <span style="display:grid;grid-template-columns:minmax(0,1fr)">
                                    <span style="grid-area:1/1;min-inline-size:0">
                                        <x-admin.pending-value target="runReport" size="long" pending="checking" visible="showPending && !longPending">
                                            @if ($reportResult)
                                                {{ $reportResult['type'] === 'validated' ? 'Validated report' : 'Conversion report' }} · Tổng {{ number_format((int) $reportResult['total']) }} dòng · hiển thị {{ count($reportResult['rows']) }} · {{ $reportResult['checked_at'] }}
                                            @endif
                                        </x-admin.pending-value>
                                    </span>
                                    <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center">Vẫn đang chờ dữ liệu…</span>
                                </span>
                            </p>
                            <p x-cloak x-show="!checking && !requestRejected && $wire.reportResult?.rows?.length === 0 && !$wire.reportError" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Không có dữ liệu trong khoảng ngày này.</p>

                            <x-admin.shopee-api-dynamic-table
                                :rows="$reportResult['rows'] ?? []"
                                :render-cell="$cell"
                                target="runReport"
                                host-key="report-table-host"
                                show="!$wire.reportError && $wire.reportResult?.rows?.length > 0 && (checking ? retainSettledShape && $wire.reportResult.type === $wire.reportType : !requestRejected)"
                            />
                        </div>
                    </x-admin.pending-query>
                </x-filament::section>
            @elseif ($activeTab === 'feeds')
                <div class="space-y-6">
                    <a href="#admin-feed-download" class="alt-link admin-task-jump">Đã có Datafeed ID? Tải dữ liệu sản phẩm →</a>
                    <x-filament::section heading="Danh sách bộ dữ liệu" description="Xem các bộ dữ liệu sản phẩm có thể tải về.">
                        <x-admin.pending-query target="runFeeds" :retain-failure="true" :validation-fields="['feedPage', 'feedSize']" announcement="Đang tải kết quả danh sách feed Shopee.">
                            <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                                @php
                                    $feedAdvanced = (int)($feedPage !== 1) + (int)($feedSize !== 20);
                                @endphp
                                <details class="admin-tool-advanced" @if($feedAdvanced || $errors->hasAny(['feedPage','feedSize'])) open @endif x-data x-on:invalid.capture="$el.open = true">
                                    <summary><span class="admin-tool-advanced-copy"><span>Phân trang</span><span class="admin-tool-advanced-meta">{{ $feedAdvanced ? $feedAdvanced.' thay đổi đang dùng' : 'Mặc định · Trang 1 · 20 dòng' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                                    <div class="admin-tool-advanced-body alt-filter-grid">
                                    <label class="alt-field"><span>Trang</span><input type="number" wire:model.number="feedPage" min="1" max="100" x-bind:readonly="checking" class="alt-input"></label>
                                    <label class="alt-field"><span>Số dòng / trang</span><input type="number" wire:model.number="feedSize" min="1" max="100" x-bind:readonly="checking" class="alt-input"></label>
                                    </div>
                                </details>
                                @foreach (['feedPage', 'feedSize'] as $field)
                                    @error($field) <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                                @endforeach
                                <x-filament::button type="submit" icon="heroicon-o-queue-list" wire:loading.attr="disabled" wire:target="runFeeds" x-bind:disabled="checking">Lấy danh sách feed</x-filament::button>
                            </form>

                            <div class="mt-4 space-y-3" data-api-feed-results x-bind:aria-busy="checking ? 'true' : 'false'">
                                <p x-cloak x-show="transportFailed && !checking" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">Không nhận được kết quả mới. Hãy kiểm tra kết nối rồi thử lại.</p>
                                <div x-cloak x-show="!checking && !requestRejected && !!$wire.feedError" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $feedError }}</div>
                                <p x-cloak x-show="!$wire.feedResult && !$wire.feedError && ((!checking && !requestRejected) || (checking && retainSettledShape && !showPending))" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Chưa tải danh sách feed.</p>

                                <p x-cloak x-show="showPending || (!!$wire.feedResult && !$wire.feedError && (checking ? retainSettledShape : !requestRejected))" class="text-sm text-gray-700 dark:text-gray-200">
                                    <span style="display:grid;grid-template-columns:minmax(0,1fr)">
                                        <span style="grid-area:1/1;min-inline-size:0">
                                            <x-admin.pending-value target="runFeeds" size="long" pending="checking" visible="showPending && !longPending">
                                                @if ($feedResult)
                                                    Tổng {{ number_format((int) $feedResult['total']) }} feed · hiển thị {{ count($feedResult['rows']) }} · {{ $feedResult['checked_at'] }}
                                                @endif
                                            </x-admin.pending-value>
                                        </span>
                                        <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center">Vẫn đang chờ dữ liệu…</span>
                                    </span>
                                </p>
                                <p x-cloak x-show="!checking && !requestRejected && $wire.feedResult?.rows?.length === 0 && !$wire.feedError" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Tài khoản chưa có Product Feed nào.</p>

                                <x-admin.shopee-api-dynamic-table
                                    :rows="$feedResult['rows'] ?? []"
                                    :render-cell="$cell"
                                    target="runFeeds"
                                    host-key="feed-table-host"
                                    show="!$wire.feedError && $wire.feedResult?.rows?.length > 0 && (checking ? retainSettledShape : !requestRejected)"
                                />
                            </div>
                        </x-admin.pending-query>
                    </x-filament::section>

                    <div id="admin-feed-download" tabindex="-1" class="admin-task-anchor"><x-filament::section heading="Tải dữ liệu sản phẩm" description="Nhập mã bộ dữ liệu để lấy đường dẫn tải tệp CSV.">
                        <x-admin.pending-query target="runFeedData" :retain-failure="true" :validation-fields="['datafeedId']" announcement="Đang tải đường dẫn dữ liệu Shopee.">
                            <form x-on:submit.prevent="submitQuery()" class="alt-form admin-task-form">
                                <label class="alt-field">
                                    <span>Datafeed ID</span>
                                    <input type="text" wire:model="datafeedId" maxlength="160" x-bind:readonly="checking" class="alt-input" placeholder="VD: 12345_FULL_20260205">
                                </label>
                                @error('datafeedId') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                                <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray" wire:loading.attr="disabled" wire:target="runFeedData" x-bind:disabled="checking">Lấy link dữ liệu</x-filament::button>
                            </form>

                            <div class="mt-4 space-y-3" data-api-feed-download-results x-bind:aria-busy="checking ? 'true' : 'false'">
                                <p x-cloak x-show="transportFailed && !checking" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">Không nhận được kết quả mới. Hãy kiểm tra kết nối rồi thử lại.</p>
                                <div x-cloak x-show="!checking && !requestRejected && !!$wire.feedDataError" role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $feedDataError }}</div>
                                <p x-cloak x-show="!$wire.feedDataResult && !$wire.feedDataError && ((!checking && !requestRejected) || (checking && retainSettledShape && !showPending))" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Chưa tra cứu feed nào.</p>

                                <p x-cloak x-show="showPending || (!!$wire.feedDataResult && !$wire.feedDataError && (checking ? retainSettledShape : !requestRejected))" class="text-sm text-gray-700 dark:text-gray-200">
                                    <span style="display:grid;grid-template-columns:minmax(0,1fr)">
                                        <span style="grid-area:1/1;min-inline-size:0">
                                            <x-admin.pending-value target="runFeedData" size="long" pending="checking" visible="showPending && !longPending">
                                                @if ($feedDataResult)
                                                    Datafeed {{ $feedDataResult['datafeed_id'] }} · {{ count($feedDataResult['links']) }} link · {{ $feedDataResult['checked_at'] }}
                                                @endif
                                            </x-admin.pending-value>
                                        </span>
                                        <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center">Vẫn đang chờ dữ liệu…</span>
                                    </span>
                                </p>
                                <p x-cloak x-show="!checking && !requestRejected && $wire.feedDataResult?.links?.length === 0 && !$wire.feedDataError" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Không có link tải cho feed này.</p>

                                <ul wire:key="feed-download-list" x-cloak x-show="showPending || (!$wire.feedDataError && $wire.feedDataResult?.links?.length > 0 && (checking ? retainSettledShape : !requestRejected))" class="space-y-2 text-sm" x-bind:aria-hidden="(checking || requestRejected) ? 'true' : null" x-bind:inert="checking || requestRejected">
                                    @foreach (($feedDataResult['links'] ?? []) ?: [null] as $link)
                                        <li class="break-all rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                            <x-admin.pending-value target="runFeedData" size="long" pending="checking" visible="showPending">
                                                @if ($link !== null)
                                                    <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="alt-link">{{ $link }}</a>
                                                @endif
                                            </x-admin.pending-value>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </x-admin.pending-query>
                    </x-filament::section></div>
                </div>
            @else
                <div class="space-y-6">
                    <a href="#admin-batch-shortlink" class="alt-link admin-task-jump">Tạo nhiều link? Chuyển đến tạo hàng loạt →</a>
                    @php
                        $subCount = collect($subIds)->filter(fn($value) => filled($value))->count();
                    @endphp
                    <details class="admin-tool-advanced" @if($subCount || $errors->has('subIds.*')) open @endif x-data x-on:invalid.capture="$el.open = true">
                        <summary><span class="admin-tool-advanced-copy"><span>Sub ID dùng chung</span><span class="admin-tool-advanced-meta">{{ $subCount ? $subCount.' nhãn đang dùng' : 'Tùy chọn · Chưa có nhãn' }}</span></span><x-filament::icon icon="heroicon-o-chevron-down" class="admin-tool-advanced-chevron" aria-hidden="true" /></summary>
                        <p class="admin-tool-advanced-note">Tối đa 5 vị trí, chỉ gồm chữ không dấu, số và dấu gạch dưới.</p>
                        <div class="admin-tool-advanced-body alt-filter-grid">
                            @for ($i = 0; $i < 5; $i++)
                                <label class="alt-field">
                                    <span>Sub ID {{ $i + 1 }}</span>
                                    <input type="text" wire:model="subIds.{{ $i }}" maxlength="50" class="alt-input" autocomplete="off">
                                </label>
                            @endfor
                        </div>
                        @error('subIds.*') <p role="alert" class="admin-tool-advanced-note text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                    </details>

                    <x-filament::section heading="Tạo shortlink" description="Tạo một link affiliate rút gọn (generateShortLink).">
                        <form wire:submit="runShortLink" class="alt-form admin-task-form">
                            <label class="alt-field">
                                <span>URL Shopee</span>
                                <input type="url" wire:model="shortUrl" maxlength="2048" class="alt-input" placeholder="https://shopee.vn/product/...">
                            </label>
                            @error('shortUrl') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            <x-filament::button type="submit" icon="heroicon-o-link" wire:loading.attr="disabled" wire:target="runShortLink">Tạo link</x-filament::button>
                        </form>
                        <div wire:loading wire:target="runShortLink" class="mt-4 flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                            <x-filament::loading-indicator class="h-5 w-5" /> Đang tạo shortlink…
                        </div>
                        <div wire:loading.remove wire:target="runShortLink" class="mt-4 space-y-3">
                            @if ($shortError)
                                <div role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $shortError }}</div>
                            @elseif ($shortResult)
                                <div class="rounded-xl border border-success-300 bg-success-50 p-4 dark:border-success-500/40 dark:bg-success-500/10">
                                    <p class="text-sm font-medium text-gray-950 dark:text-white">Shortlink: <a href="{{ $shortResult['short_link'] }}" target="_blank" rel="noopener noreferrer" class="alt-link break-all">{{ $shortResult['short_link'] }}</a></p>
                                    @if (! empty($shortResult['long_link']))
                                        <p class="mt-1 break-all text-xs text-gray-600 dark:text-gray-300">Long link: {{ $shortResult['long_link'] }}</p>
                                    @endif
                                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $shortResult['checked_at'] }}</p>
                                </div>
                            @else
                                <p class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">Chưa tạo shortlink nào.</p>
                            @endif
                        </div>
                    </x-filament::section>

                    <div id="admin-batch-shortlink" tabindex="-1" class="admin-task-anchor"><x-filament::section heading="Tạo shortlink hàng loạt" description="Mỗi dòng một URL Shopee, tối đa 20 URL (generateBatchShortLink).">
                        <form wire:submit="runBatchShortLink" class="alt-form admin-task-form">
                            <label class="alt-field">
                                <span>Danh sách URL Shopee</span>
                                <textarea wire:model="batchUrls" rows="5" maxlength="20000" class="alt-input" placeholder="https://shopee.vn/product/...&#10;https://shopee.vn/product/..."></textarea>
                            </label>
                            @error('batchUrls') <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p> @enderror
                            <x-filament::button type="submit" icon="heroicon-o-rectangle-stack" wire:loading.attr="disabled" wire:target="runBatchShortLink">Tạo shortlink hàng loạt</x-filament::button>
                        </form>
                        <div wire:loading wire:target="runBatchShortLink" class="mt-4 flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                            <x-filament::loading-indicator class="h-5 w-5" /> Đang tạo danh sách shortlink…
                        </div>
                        <div wire:loading.remove wire:target="runBatchShortLink" class="mt-4 space-y-3">
                            @if ($batchError)
                                <div role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">{{ $batchError }}</div>
                            @elseif ($batchResult)
                                <p class="text-sm text-gray-700 dark:text-gray-200">Đã tạo {{ count(array_filter($batchResult['items'], fn ($item) => ! empty($item['short_url']))) }}/{{ count($batchResult['items']) }} link · {{ $batchResult['checked_at'] }}</p>
                                <div class="alt-table-wrap overflow-x-auto">
                                    <table class="alt-table">
                                        <thead><tr><th scope="col">URL gốc</th><th scope="col">Shortlink</th></tr></thead>
                                        <tbody>
                                            @foreach ($batchResult['items'] as $item)
                                                <tr>
                                                    <td class="break-all text-xs">{{ $item['original_url'] ?? '—' }}</td>
                                                    <td class="break-all text-xs">
                                                        @if (! empty($item['short_url']))
                                                            <a href="{{ $item['short_url'] }}" target="_blank" rel="noopener noreferrer" class="alt-link">{{ $item['short_url'] }}</a>
                                                        @else
                                                            <span class="text-danger-600 dark:text-danger-400">{{ $item['error'] ?? 'Không tạo được' }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </x-filament::section></div>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>

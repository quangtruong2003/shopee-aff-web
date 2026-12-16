@php
    $seoTabs = [
        'overview' => 'Tổng quan & Tích hợp',
        'google' => 'Báo cáo Google (GSC / GA4)',
        'audit' => 'Kiểm toán & Sitemap',
        'content' => 'Nội dung & Từ khóa',
    ];
@endphp

<x-filament-panels::page>
    <div
        class="shopee-admin-seo"
        wire:init="loadSeoCenter"
        x-data="{
            pendingTab: @js($activeTab),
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
    >
        <div
            class="shopee-admin-seo__tabs"
            role="tablist"
            aria-label="Phân mục Trung tâm SEO"
            x-on:keydown="onTabKeydown($event)"
        >
            @foreach ($seoTabs as $tabKey => $tabLabel)
                <button
                    type="button"
                    role="tab"
                    id="seo-tab-{{ $tabKey }}"
                    aria-controls="seo-tabpanel"
                    aria-selected="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === $tabKey ? '0' : '-1' }}"
                    wire:click="setTab('{{ $tabKey }}')"
                    x-on:click="pendingTab = '{{ $tabKey }}'"
                    wire:loading.attr="disabled"
                    wire:target="setTab,syncGoogleReport"
                    class="alt-tab {{ $activeTab === $tabKey ? 'is-active' : '' }}"
                >
                    {{ $tabLabel }}
                </button>
            @endforeach
        </div>

        <div wire:loading.block.delay.short wire:target="setTab" role="status" aria-busy="true" data-seo-tab-skeleton="true">
            <div class="shopee-admin-seo admin-skel-region">
                <span class="fi-sr-only">Đang tải dữ liệu phân mục Trung tâm SEO…</span>

                <div aria-hidden="true" class="shopee-admin-seo" x-show="pendingTab === 'overview'">
                    <x-filament::section heading="Trạng thái SEO tổng quan">
                        <div class="shopee-admin-seo__metrics">
                            @foreach (['w-24', 'w-28', 'w-32', 'w-36'] as $width)
                                <div class="shopee-admin-seo__metric admin-shimmer--card">
                                    <span class="admin-shimmer h-3.5 {{ $width }}"></span>
                                    <span class="admin-shimmer h-7 w-16 rounded-md"></span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-4 admin-shimmer h-3.5 w-2/3 max-w-lg"></div>
                    </x-filament::section>

                    <x-filament::section heading="AI Content Engine · OpenRouter">
                        <div class="space-y-3">
                            <div class="admin-shimmer h-4 w-56"></div>
                            <div class="admin-shimmer h-3.5 w-full max-w-2xl"></div>
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="Tích hợp tìm kiếm & quy trình kiểm duyệt">
                        <div class="space-y-2">
                            @foreach (['w-52', 'w-36', 'w-20', 'w-24', 'w-40'] as $width)
                                <div class="shopee-admin-seo__integration-row">
                                    <span class="admin-shimmer h-4 {{ $width }}"></span>
                                    <span class="admin-shimmer admin-shimmer--pill h-6 w-24 shrink-0"></span>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                </div>

                <div aria-hidden="true" class="shopee-admin-seo" x-show="pendingTab === 'google'" x-cloak>
                    <x-filament::section heading="Google Search Console & GA4 — báo cáo thực tế">
                        <div class="space-y-4">
                            @for ($src = 0; $src < 2; $src++)
                                <div class="shopee-admin-seo__integration-row">
                                    <span class="admin-shimmer h-4 w-44"></span>
                                    <span class="admin-shimmer admin-shimmer--pill h-6 w-28 shrink-0"></span>
                                </div>
                            @endfor
                            <div class="shopee-admin-seo__metrics">
                                @for ($m = 0; $m < 4; $m++)
                                    <div class="shopee-admin-seo__metric admin-shimmer--card">
                                        <span class="admin-shimmer h-3.5 w-20"></span>
                                        <span class="admin-shimmer h-7 w-16 rounded-md"></span>
                                    </div>
                                @endfor
                            </div>
                            <div class="space-y-2.5 rounded-lg border border-gray-200/70 p-3 dark:border-white/10">
                                @for ($row = 0; $row < 4; $row++)
                                    <div class="grid grid-cols-5 gap-3">
                                        <div class="col-span-2 admin-shimmer h-4 w-4/5"></div>
                                        <div class="admin-shimmer h-4 w-12"></div>
                                        <div class="admin-shimmer h-4 w-12"></div>
                                        <div class="admin-shimmer h-4 w-12"></div>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="Xu hướng tìm kiếm & trang đích">
                        <div class="space-y-3">
                            <div class="admin-shimmer h-3.5 w-2/3 max-w-xl"></div>
                            <div class="space-y-2.5 rounded-lg border border-gray-200/70 p-3 dark:border-white/10">
                                @for ($row = 0; $row < 4; $row++)
                                    <div class="grid grid-cols-4 gap-3">
                                        <div class="admin-shimmer h-4 w-28"></div>
                                        <div class="col-span-2 admin-shimmer h-4 w-full"></div>
                                        <div class="admin-shimmer h-4 w-14"></div>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </x-filament::section>
                </div>

                <div aria-hidden="true" class="shopee-admin-seo" x-show="pendingTab === 'audit'" x-cloak>
                    <x-filament::section heading="Kiểm toán SEO định kỳ">
                        <div class="space-y-3">
                            <div class="admin-shimmer h-3.5 w-80 max-w-full"></div>
                            <div class="space-y-2.5 rounded-lg border border-gray-200/70 p-3 dark:border-white/10">
                                @for ($row = 0; $row < 4; $row++)
                                    <div class="grid grid-cols-4 gap-3">
                                        <div class="col-span-2 admin-shimmer h-4 w-11/12"></div>
                                        <div class="admin-shimmer h-4 w-12"></div>
                                        <div class="admin-shimmer h-4 w-24"></div>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="Chất lượng sản phẩm & ngân sách đồng bộ">
                        <div class="space-y-2.5">
                            <div class="admin-shimmer h-4 w-3/4 max-w-xl"></div>
                            <div class="admin-shimmer h-3.5 w-full max-w-2xl"></div>
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="URL đủ điều kiện sitemap">
                        <div class="shopee-admin-seo__url-list">
                            @foreach (['w-2/3', 'w-3/4', 'w-1/2', 'w-4/5', 'w-3/5'] as $width)
                                <div class="shopee-admin-seo__url">
                                    <div class="admin-shimmer h-3.5 {{ $width }}"></div>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                </div>

                <div aria-hidden="true" class="shopee-admin-seo" x-show="pendingTab === 'content'" x-cloak>
                    <x-filament::section heading="Kế hoạch kiểm duyệt & làm mới nội dung">
                        <div class="space-y-3">
                            <div class="admin-shimmer h-3.5 w-2/3 max-w-lg"></div>
                            <div class="admin-shimmer h-4 w-64"></div>
                            <div class="admin-shimmer h-4 w-56"></div>
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="Từ khóa ưu tiên">
                        <div class="space-y-2.5 rounded-lg border border-gray-200/70 p-3 dark:border-white/10">
                            @for ($row = 0; $row < 4; $row++)
                                <div class="grid grid-cols-3 gap-4">
                                    <div class="admin-shimmer h-4 w-36"></div>
                                    <div class="admin-shimmer h-4 w-28"></div>
                                    <div class="admin-shimmer h-4 w-44"></div>
                                </div>
                            @endfor
                        </div>
                    </x-filament::section>

                    <x-filament::section heading="Bộ từ khóa SEO theo nhóm">
                        <div class="space-y-2">
                            @foreach (['w-52', 'w-44', 'w-60'] as $width)
                                <div class="shopee-admin-seo__integration-row">
                                    <span class="admin-shimmer h-4 {{ $width }}"></span>
                                    <span class="admin-shimmer admin-shimmer--pill h-5 w-20 shrink-0"></span>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                </div>
            </div>
        </div>

        <div
            role="tabpanel"
            id="seo-tabpanel"
            aria-labelledby="seo-tab-{{ $activeTab }}"
            wire:loading.remove.delay.short
            wire:target="setTab"
        >
            @if (! $readyToLoad)
                <div class="shopee-admin-seo admin-skel-region" role="status" aria-busy="true" data-seo-initial-skeleton="true">
                    <span class="fi-sr-only">Đang tải số liệu và báo cáo Trung tâm SEO…</span>

                    <x-filament::section heading="Trạng thái SEO tổng quan">
                        <div class="shopee-admin-seo__metrics">
                            @foreach (['URL sitemap', 'Bài đã xuất bản', 'Sản phẩm đủ dữ liệu', 'Metadata / Redirect 301'] as $metricLabel)
                                <div class="shopee-admin-seo__metric admin-shimmer--card">
                                    <span class="shopee-admin-seo__metric-label">{{ $metricLabel }}</span>
                                    <span aria-hidden="true" class="admin-shimmer h-7 w-16 rounded-md"></span>
                                </div>
                            @endforeach
                        </div>
                        <p class="shopee-admin-seo__note">Đây là số liệu từ cơ sở dữ liệu hiện tại, không phải số URL đã được Google lập chỉ mục.</p>
                    </x-filament::section>

                    <x-filament::section heading="AI Content Engine · OpenRouter">
                        <p>{{ $openRouterModel ? 'Model đã chọn: '.$openRouterModel : 'Chưa cấu hình OpenRouter.' }}</p>
                        <p class="shopee-admin-seo__note">
                            Bạn có thể quản lý khóa API, model và giới hạn lượt gọi tại nút <strong>Cấu hình OpenRouter</strong> phía trên hoặc trong
                            <a href="{{ $aiSettingsUrl }}" wire:navigate class="alt-link">Cài đặt hệ thống → AI Nội dung →</a>.
                            Bài AI luôn lưu ở trạng thái bản nháp và bắt buộc được Admin duyệt trước khi xuất bản.
                        </p>
                    </x-filament::section>

                    <x-filament::section heading="Tích hợp tìm kiếm & quy trình kiểm duyệt">
                        <p class="shopee-admin-seo__note">
                            Đang tải trạng thái kiểm duyệt và tích hợp…
                            <a href="{{ $seoSettingsUrl }}" wire:navigate class="alt-link">Mở Cài đặt SEO →</a> ·
                            <a href="{{ $analyticsSettingsUrl }}" wire:navigate class="alt-link">Mở Cài đặt Đo lường →</a>
                        </p>
                        <div aria-hidden="true" class="shopee-admin-seo__integrations">
                            @foreach (['w-52', 'w-36', 'w-20', 'w-24', 'w-40'] as $width)
                                <div class="shopee-admin-seo__integration-row">
                                    <span class="admin-shimmer h-4 {{ $width }}"></span>
                                    <span class="admin-shimmer admin-shimmer--pill h-6 w-24 shrink-0"></span>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                </div>
            @else
                <div class="shopee-admin-seo admin-shimmer-fade-in">
                    @if ($activeTab === 'overview')
                        <x-filament::section heading="Trạng thái SEO tổng quan">
                            <div class="shopee-admin-seo__metrics">
                                <div class="shopee-admin-seo__metric">
                                    <span class="shopee-admin-seo__metric-label">URL sitemap</span>
                                    <strong class="shopee-admin-seo__metric-value">{{ count($urls) }}</strong>
                                </div>
                                <div class="shopee-admin-seo__metric">
                                    <span class="shopee-admin-seo__metric-label">Bài đã xuất bản</span>
                                    <strong class="shopee-admin-seo__metric-value">{{ $articles }}</strong>
                                </div>
                                <div class="shopee-admin-seo__metric">
                                    <span class="shopee-admin-seo__metric-label">Sản phẩm đủ dữ liệu</span>
                                    <strong class="shopee-admin-seo__metric-value">{{ $products }}</strong>
                                </div>
                                <div class="shopee-admin-seo__metric">
                                    <span class="shopee-admin-seo__metric-label">Metadata / Redirect 301</span>
                                    <strong class="shopee-admin-seo__metric-value">{{ $overrides }} / {{ $redirects }}</strong>
                                </div>
                            </div>
                            <p class="shopee-admin-seo__note">Đây là số liệu từ cơ sở dữ liệu hiện tại, không phải số URL đã được Google lập chỉ mục.</p>
                        </x-filament::section>

                        <x-filament::section heading="AI Content Engine · OpenRouter">
                            <p>{{ $openRouterModel ? 'Model đã chọn: '.$openRouterModel : 'Chưa cấu hình OpenRouter.' }}</p>
                            <p class="shopee-admin-seo__note">
                                Bạn có thể quản lý khóa API, model và giới hạn lượt gọi tại nút <strong>Cấu hình OpenRouter</strong> phía trên hoặc trong
                                <a href="{{ $aiSettingsUrl }}" wire:navigate class="alt-link">Cài đặt hệ thống → AI Nội dung →</a>.
                                Bài AI luôn lưu ở trạng thái bản nháp và bắt buộc được Admin duyệt trước khi xuất bản.
                            </p>
                        </x-filament::section>

                        <x-filament::section heading="Tích hợp tìm kiếm & quy trình kiểm duyệt">
                            <p class="shopee-admin-seo__note">
                                Bài nháp hoặc chờ duyệt: <strong>{{ $drafts }}</strong>. Cấu hình bật không đồng nghĩa đã xác minh quyền sở hữu.
                                <a href="{{ $seoSettingsUrl }}" wire:navigate class="alt-link">Mở Cài đặt SEO →</a> ·
                                <a href="{{ $analyticsSettingsUrl }}" wire:navigate class="alt-link">Mở Cài đặt Đo lường →</a>
                            </p>
                            <dl class="shopee-admin-seo__integrations">
                                @foreach ($integrations as $name => $enabled)
                                    <div class="shopee-admin-seo__integration-row">
                                        <dt>{{ $name }}</dt>
                                        <dd class="shopee-admin-seo__integration-status" data-configured="{{ $enabled ? 'true' : 'false' }}">
                                            {{ $enabled ? 'Đã cấu hình' : 'Chưa cấu hình' }}
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </x-filament::section>
                    @endif

                    @if ($activeTab === 'google')
                        <x-filament::section heading="Google Search Console & GA4 — báo cáo thực tế">
                            @foreach (['gsc' => 'Google Search Console', 'ga4' => 'GA4 Organic Search'] as $source => $label)
                                @php
                                    $report = $googleReports[$source];
                                @endphp
                                <div class="shopee-admin-seo__integration-row">
                                    <strong>{{ $label }}</strong>
                                    @if ($report['status'] === 'error')
                                        <span class="shopee-admin-import__badge shopee-admin-import__badge--clawback">
                                            Lần đồng bộ gần nhất thất bại
                                        </span>
                                    @else
                                        <span class="shopee-admin-seo__integration-status" data-configured="{{ $report['status'] === 'ok' ? 'true' : 'false' }}">
                                            {{ match($report['status']) { 'ok' => 'Đã đồng bộ', 'pending' => 'Chưa có báo cáo', default => 'Chưa cấu hình quyền đọc' } }}
                                        </span>
                                    @endif
                                </div>

                                @if ($report['status'] === 'error')
                                    <div class="admin-error-banner" role="alert">
                                        <div class="admin-error-banner__body">
                                            <strong>Không thể đồng bộ {{ $label }}</strong>
                                            <span>
                                                Kiểm tra tệp tài khoản dịch vụ Google JSON, quyền đọc property và bấm thử lại để cập nhật dữ liệu mới nhất.
                                                <a href="{{ $analyticsSettingsUrl }}" wire:navigate class="alt-link">Mở Cài đặt Đo lường →</a>
                                            </span>
                                        </div>
                                        <button
                                            type="button"
                                            class="admin-error-banner__retry"
                                            wire:click="syncGoogleReport('{{ $source }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="syncGoogleReport('{{ $source }}')"
                                        >
                                            <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="syncGoogleReport('{{ $source }}')">
                                                <span class="admin-btn-inline__label">Thử lại</span>
                                                <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                            </span>
                                        </button>
                                    </div>
                                @elseif (! $report['data'])
                                    <div class="admin-empty-state">
                                        <div class="admin-empty-state__icon" aria-hidden="true">
                                            <x-filament::icon icon="heroicon-o-chart-bar-square" class="h-6 w-6" />
                                        </div>
                                        <div class="admin-empty-state__title">
                                            {{ $report['status'] === 'pending' ? "Chưa có dữ liệu đồng bộ cho {$label}" : "Chưa cấu hình quyền đọc {$label}" }}
                                        </div>
                                        <p class="admin-empty-state__desc">
                                            {{ $report['status'] === 'pending'
                                                ? 'Cấu hình đã sẵn sàng nhưng chưa có bản chụp gần đây. Bấm đồng bộ ngay hoặc chờ lịch tự động chạy.'
                                                : 'Cung cấp tài khoản dịch vụ Google (chỉ đọc) và mã property trong Cài đặt Đo lường để xem số liệu thực tế.' }}
                                        </p>
                                        <div class="admin-empty-state__actions">
                                            @if ($report['status'] === 'pending')
                                                <x-filament::button
                                                    type="button"
                                                    color="primary"
                                                    size="sm"
                                                    icon="heroicon-o-arrow-path"
                                                    :loading-indicator="false"
                                                    wire:click="syncGoogleReport('{{ $source }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:target="syncGoogleReport('{{ $source }}')"
                                                >
                                                    <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="syncGoogleReport('{{ $source }}')">
                                                        <span class="admin-btn-inline__label">Đồng bộ ngay</span>
                                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                                    </span>
                                                </x-filament::button>
                                            @endif
                                            <x-filament::button tag="a" :href="$analyticsSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                                Cấu hình GSC / GA4
                                            </x-filament::button>
                                        </div>
                                    </div>
                                @endif

                                @if ($report['data'])
                                    @php
                                        $data = $report['data'];
                                    @endphp
                                    <p class="shopee-admin-seo__note">Kỳ {{ $data['from'] }} – {{ $data['to'] }} · cập nhật {{ $data['synced_at'] }}. Dữ liệu có độ trễ.</p>
                                    @if ($source === 'gsc')
                                        <p>Click: <strong>{{ number_format($data['totals']['clicks']) }}</strong> · Impression: <strong>{{ number_format($data['totals']['impressions']) }}</strong> · CTR: <strong>{{ $data['totals']['ctr'] ?? '—' }}%</strong> · Vị trí TB: <strong>{{ $data['totals']['position'] ?? '—' }}</strong></p>
                                        @if ($data['inspection'])
                                            <p>URL Inspection trang chủ: {{ $data['inspection']['verdict'] ?? '—' }} · {{ $data['inspection']['coverageState'] ?? '—' }}</p>
                                            <p>Robots: {{ $data['inspection']['robotsTxtState'] ?? '—' }} · Fetch: {{ $data['inspection']['pageFetchState'] ?? '—' }} · Indexing: {{ $data['inspection']['indexingState'] ?? '—' }}</p>
                                        @else
                                            <p class="shopee-admin-seo__note">Chưa lấy được trạng thái index trang chủ.</p>
                                        @endif
                                        @if (isset($data['inspections']))
                                            <details class="shopee-admin-seo__integration-row">
                                                <summary>URL Inspection · {{ count($data['inspections']) }} trang chính</summary>
                                                @foreach ($data['inspections'] as $path => $inspection)
                                                    <p>{{ $path }} · {{ $inspection['verdict'] ?? 'Chưa xác minh' }} · {{ $inspection['coverageState'] ?? '—' }}</p>
                                                @endforeach
                                            </details>
                                        @endif
                                        <div class="shopee-admin-seo__table-wrap">
                                            <table class="shopee-admin-seo__table">
                                                <thead><tr><th scope="col">Truy vấn</th><th scope="col">Click</th><th scope="col">Impression</th><th scope="col">CTR</th><th scope="col">Vị trí</th></tr></thead>
                                                <tbody>
                                                    @forelse ($data['queries'] as $row)
                                                        <tr><td>{{ $row['query'] }}</td><td>{{ $row['clicks'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['ctr'] ?? '—' }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                                                    @empty
                                                        <tr><td colspan="5">Không có truy vấn trong dữ liệu Google trả về.</td></tr>
                                                    @endforelse
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <p>Phiên organic: <strong>{{ $data['sessions'] === null ? 'Chưa có dữ liệu' : number_format($data['sessions']) }}</strong> · Người dùng hoạt động: <strong>{{ $data['active_users'] === null ? '—' : number_format($data['active_users']) }}</strong> · Phiên tương tác: <strong>{{ $data['engaged_sessions'] === null ? '—' : number_format($data['engaged_sessions']) }}</strong></p>
                                        @if ($data['thresholded'])<p class="shopee-admin-seo__note">Google đã áp dụng ngưỡng bảo vệ dữ liệu cho báo cáo này.</p>@endif
                                    @endif
                                @endif
                            @endforeach
                            <p class="shopee-admin-seo__note">Quyền đọc báo cáo sử dụng tài khoản dịch vụ Google riêng (tệp JSON trong thư mục riêng tư). <a href="{{ $analyticsSettingsUrl }}" wire:navigate class="alt-link">Cấu hình GSC / GA4 →</a></p>
                        </x-filament::section>

                        <x-filament::section heading="Xu hướng tìm kiếm & trang đích">
                            <p class="shopee-admin-seo__note">Vị trí trung bình từ GSC phản ánh những lượt hiển thị được Google ghi nhận, không phải thứ hạng cố định theo từng thiết bị.</p>
                            @if ($searchInsights['data'])
                                @php
                                    $insight = $searchInsights['data'];
                                @endphp
                                <p class="shopee-admin-seo__note">{{ match($searchInsights['source']) { 'google_api' => 'Nguồn: Google API trực tiếp', 'google_api_stale' => 'Nguồn: Google API, báo cáo lần trước', default => 'Nguồn: bản chụp GSC được nhập thủ công' } }} · {{ $insight['from'] }} – {{ $insight['to'] }} · {{ $insight['synced_at'] }}</p>
                                <div class="shopee-admin-seo__table-wrap">
                                    <table class="shopee-admin-seo__table">
                                        <thead><tr><th scope="col">Ngày (Pacific)</th><th scope="col">Click</th><th scope="col">Impression</th><th scope="col">CTR (%)</th><th scope="col">Vị trí TB</th></tr></thead>
                                        <tbody>
                                            @forelse ($insight['daily'] as $row)
                                                <tr><td>{{ $row['date'] }}</td><td>{{ $row['clicks'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['ctr'] ?? '—' }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                                            @empty
                                                <tr><td colspan="5">Không có ngày nào được trả về.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <h3 class="shopee-admin-seo__subheading">Từ khóa và URL được hiển thị</h3>
                                <div class="shopee-admin-seo__table-wrap">
                                    <table class="shopee-admin-seo__table">
                                        <thead><tr><th scope="col">Truy vấn</th><th scope="col">URL</th><th scope="col">Impression</th><th scope="col">Vị trí TB</th></tr></thead>
                                        <tbody>
                                            @forelse (array_slice($insight['query_pages'], 0, 50) as $row)
                                                <tr><td>{{ $row['query'] }}</td><td class="break-all">{{ $row['page'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                                            @empty
                                                <tr><td colspan="4">Chưa có dữ liệu cặp truy vấn–trang đích.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <h3 class="shopee-admin-seo__subheading">Cảnh báo cạnh tranh từ khóa nội bộ</h3>
                                <p class="shopee-admin-seo__note">Tín hiệu cần xem xét: cùng truy vấn xuất hiện trên nhiều URL, mỗi URL ít nhất 5 impression.</p>
                                @forelse ($searchInsights['overlaps'] as $overlap)
                                    <details class="shopee-admin-seo__integration-row">
                                        <summary>{{ $overlap['query'] }} · {{ $overlap['impressions'] }} impression cộng theo trang</summary>
                                        @foreach ($overlap['pages'] as $row)<p class="break-all">{{ $row['page'] }} · {{ $row['impressions'] }} impression</p>@endforeach
                                    </details>
                                @empty
                                    <p class="shopee-admin-seo__note">Chưa phát hiện tín hiệu cạnh tranh nội bộ trong mẫu báo cáo.</p>
                                @endforelse
                            @else
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">Chưa có báo cáo xu hướng tìm kiếm</div>
                                    <p class="admin-empty-state__desc">Kết nối Google Search Console hoặc nhập bản chụp GSC để theo dõi lượt hiển thị theo ngày và phát hiện cạnh tranh từ khóa nội bộ.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$analyticsSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                            Mở Cài đặt Đo lường
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endif
                        </x-filament::section>

                        <x-filament::section heading="Cơ hội cải thiện thứ hạng">
                            <p class="shopee-admin-seo__note">Dựa trên truy vấn GSC có ít nhất 10 impression trong kỳ.</p>
                            @if ($opportunities['period'])
                                <p class="shopee-admin-seo__note">Kỳ {{ implode(' – ', $opportunities['period']) }}{{ $opportunities['status'] === 'error' ? ' (dữ liệu lần đồng bộ thành công gần nhất)' : '' }}</p>
                            @endif
                            @forelse ($opportunities['rows'] as $row)
                                <div class="shopee-admin-seo__integration-row">
                                    <div><strong>{{ $row['query'] }}</strong><p class="shopee-admin-seo__note">{{ $row['recommendation'] }}</p></div>
                                    <span>{{ $row['impressions'] }} impression · Vị trí TB {{ $row['position'] }}</span>
                                </div>
                            @empty
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-light-bulb" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">
                                        {{ $opportunities['period'] ? 'Chưa có đủ dữ liệu truy vấn để đề xuất.' : 'Chưa đồng bộ báo cáo Google Search Console vào Laravel.' }}
                                    </div>
                                    <p class="admin-empty-state__desc">Khi có các truy vấn đạt tối thiểu 10 impression, hệ thống sẽ tự động gợi ý tối ưu liên kết nội bộ và tiêu đề.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$analyticsSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                            Cấu hình GSC / GA4
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endforelse
                        </x-filament::section>
                    @endif

                    @if ($activeTab === 'audit')
                        <x-filament::section heading="Kiểm toán SEO định kỳ">
                            @if ($healthReport)
                                <p class="shopee-admin-seo__note">Kiểm tra {{ count($healthReport['checks']) }} URL · {{ $healthReport['issues'] }} URL có phát hiện · {{ $healthReport['checked_at'] }}.</p>
                                <div class="shopee-admin-seo__table-wrap">
                                    <table class="shopee-admin-seo__table">
                                        <thead><tr><th scope="col">URL</th><th scope="col">HTTP</th><th scope="col">Thời gian (ms)</th><th scope="col">Phát hiện</th></tr></thead>
                                        <tbody>
                                            @foreach ($healthReport['checks'] as $check)
                                                <tr><td class="break-all">{{ $check['url'] }}</td><td>{{ $check['status'] ?? '—' }}</td><td>{{ $check['ms'] }}</td><td>{{ $check['issues'] ? implode(', ', $check['issues']) : 'Không phát hiện lỗi' }}</td></tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @else
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-shield-check" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">Chưa có kết quả kiểm toán</div>
                                    <p class="admin-empty-state__desc">Lệnh kiểm toán tự động chạy hằng ngày lúc 05:20 giờ Việt Nam để kiểm tra mã HTTP, canonical, robots và cấu trúc H1.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$seoSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                            Mở Cài đặt SEO
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endif
                        </x-filament::section>

                        <x-filament::section heading="Chất lượng sản phẩm & ngân sách đồng bộ">
                            <p>{{ $products }} sản phẩm trong sitemap / {{ $productCandidates }} bản ghi sản phẩm. {{ $pendingCandidates }} ứng viên đang chờ kiểm tra từ các lượt tra cứu.</p>
                            <p class="shopee-admin-seo__note">Ngưỡng chất lượng nội bộ: 80/100, danh tính sản phẩm hợp lệ và tối thiểu 2 mốc giá. Đồng bộ tối đa <strong>{{ $productSyncLimit }}</strong> sản phẩm mỗi <strong>{{ $productSyncHours }} giờ</strong> khi được bật. <a href="{{ $seoSettingsUrl }}" wire:navigate class="alt-link">Điều chỉnh lịch đồng bộ →</a></p>
                            <p class="shopee-admin-seo__note">
                                <a href="https://search.google.com/search-console" target="_blank" rel="noopener" class="alt-link">Mở Google Search Console ↗</a> ·
                                <a href="https://analytics.google.com/" target="_blank" rel="noopener" class="alt-link">Mở Google Analytics ↗</a>
                            </p>
                        </x-filament::section>

                        <x-filament::section heading="URL đủ điều kiện sitemap ({{ count($urls) }})">
                            @if (empty($urls))
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-globe-alt" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">Chưa có URL nào đủ điều kiện sitemap</div>
                                    <p class="admin-empty-state__desc">Kiểm tra cấu hình tên miền canonical hoặc xuất bản bài hướng dẫn mới để bổ sung URL cho sitemap.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$seoSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                            Cài đặt SEO
                                        </x-filament::button>
                                        <x-filament::button tag="a" :href="$articleCreateUrl" :spa-mode="true" color="primary" size="sm">
                                            Tạo bài viết mới
                                        </x-filament::button>
                                    </div>
                                </div>
                            @else
                                <div class="shopee-admin-seo__url-list" role="list" aria-label="URL đủ điều kiện sitemap">
                                    @foreach (array_slice($urls, 0, 100) as $url)
                                        <div class="shopee-admin-seo__url" role="listitem">{{ $url }}</div>
                                    @endforeach
                                </div>
                            @endif
                        </x-filament::section>
                    @endif

                    @if ($activeTab === 'content')
                        <x-filament::section heading="Kế hoạch kiểm duyệt & làm mới nội dung">
                            <p class="shopee-admin-seo__note">Bản nháp phải được Admin duyệt trước khi xuất bản. Bài viết quá ngưỡng độ mới cần rà soát lại thông tin.</p>
                            <h3 class="shopee-admin-seo__subheading">Bản nháp và bài chờ duyệt</h3>
                            @forelse ($editorialQueue['drafts'] as $article)
                                <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}" wire:navigate class="alt-link">{{ $article->title }}</a></p>
                            @empty
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-document-text" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">Không có bài chờ duyệt.</div>
                                    <p class="admin-empty-state__desc">Bạn có thể tạo bài viết thủ công hoặc tạo bản nháp bằng AI OpenRouter để kiểm duyệt trước khi xuất bản.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$articleCreateUrl" :spa-mode="true" color="primary" size="sm">
                                            Tạo bài viết mới
                                        </x-filament::button>
                                        @if ($openRouterModel)
                                            <x-filament::button type="button" color="gray" size="sm" wire:click="mountAction('generateSeoDraft')" wire:loading.attr="disabled" wire:target="mountAction('generateSeoDraft')">
                                                AI tạo bài nháp
                                            </x-filament::button>
                                        @else
                                            <x-filament::button tag="a" :href="$aiSettingsUrl" :spa-mode="true" color="gray" size="sm">
                                                Cấu hình AI Nội dung
                                            </x-filament::button>
                                        @endif
                                    </div>
                                </div>
                            @endforelse

                            <h3 class="shopee-admin-seo__subheading">Bài cần kiểm tra độ mới</h3>
                            @forelse ($editorialQueue['review'] as $article)
                                <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}" wire:navigate class="alt-link">{{ $article->title }}</a> · {{ $article->updated_at->format('d/m/Y') }}</p>
                            @empty
                                <div class="admin-empty-state">
                                    <div class="admin-empty-state__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6" />
                                    </div>
                                    <div class="admin-empty-state__title">Không có bài vượt ngưỡng cần rà soát.</div>
                                    <p class="admin-empty-state__desc">Tất cả bài viết đã xuất bản đều còn trong ngưỡng độ mới cho phép.</p>
                                    <div class="admin-empty-state__actions">
                                        <x-filament::button tag="a" :href="$articleIndexUrl" :spa-mode="true" color="gray" size="sm">
                                            Xem danh sách bài viết
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endforelse
                        </x-filament::section>

                        <x-filament::section heading="Từ khóa ưu tiên ({{ count($priorityKeywords) }})" collapsible>
                            <p class="shopee-admin-seo__note">Danh sách trọng tâm phù hợp với các công cụ hiện có. Dùng một trang đích thống nhất cho các truy vấn cùng mục đích tìm kiếm.</p>
                            <div class="shopee-admin-seo__table-wrap">
                                <table class="shopee-admin-seo__table">
                                    <thead><tr><th scope="col">Từ khóa</th><th scope="col">Nhóm</th><th scope="col">Trang đích</th></tr></thead>
                                    <tbody>
                                        @foreach ($priorityKeywords as $keyword)
                                            <tr><td>{{ $keyword['term'] }}</td><td>{{ $keyword['cluster'] }}</td><td><a href="{{ route($keyword['route']) }}" target="_blank" rel="noopener" class="alt-link">{{ $keyword['intent'] }} ↗</a></td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </x-filament::section>

                        <x-filament::section heading="Bộ từ khóa SEO theo nhóm ({{ $keywordCount }})" collapsible>
                            <p class="shopee-admin-seo__note">Danh sách từ khóa nghiên cứu theo mục đích tìm kiếm (gồm {{ $keywordResearchCount }} gợi ý Google Autocomplete tại Việt Nam).</p>
                            @foreach ($keywordClusters as $cluster)
                                <details class="shopee-admin-seo__integration-row">
                                    <summary>{{ $cluster['label'] }} · {{ count($cluster['terms']) }} từ khóa</summary>
                                    <p><a href="{{ route($cluster['route']) }}" target="_blank" rel="noopener" class="alt-link">Trang đích ↗</a> · {{ $cluster['intent'] }}</p>
                                    <p class="shopee-admin-seo__note">{{ implode(' · ', $cluster['terms']) }}</p>
                                </details>
                            @endforeach
                        </x-filament::section>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>

<x-filament-panels::page>
    <div class="shopee-admin-seo">
        <div class="shopee-admin-seo__tabs" role="tablist" aria-label="Phân mục Trung tâm SEO">
            <button type="button" role="tab" wire:click="setTab('overview')"
                class="alt-tab {{ $activeTab === 'overview' ? 'is-active' : '' }}"
                aria-selected="{{ $activeTab === 'overview' ? 'true' : 'false' }}">
                Tổng quan &amp; Tích hợp
            </button>
            <button type="button" role="tab" wire:click="setTab('google')"
                class="alt-tab {{ $activeTab === 'google' ? 'is-active' : '' }}"
                aria-selected="{{ $activeTab === 'google' ? 'true' : 'false' }}">
                Báo cáo Google (GSC / GA4)
            </button>
            <button type="button" role="tab" wire:click="setTab('audit')"
                class="alt-tab {{ $activeTab === 'audit' ? 'is-active' : '' }}"
                aria-selected="{{ $activeTab === 'audit' ? 'true' : 'false' }}">
                Kiểm toán &amp; Sitemap
            </button>
            <button type="button" role="tab" wire:click="setTab('content')"
                class="alt-tab {{ $activeTab === 'content' ? 'is-active' : '' }}"
                aria-selected="{{ $activeTab === 'content' ? 'true' : 'false' }}">
                Nội dung &amp; Từ khóa
            </button>
        </div>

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
                    @php($report = $googleReports[$source])
                    <div class="shopee-admin-seo__integration-row">
                        <strong>{{ $label }}</strong>
                        <span class="shopee-admin-seo__integration-status" data-configured="{{ $report['status'] === 'ok' ? 'true' : 'false' }}">
                            {{ match($report['status']) { 'ok' => 'Đã đồng bộ', 'error' => 'Lần đồng bộ gần nhất thất bại', 'pending' => 'Chưa có báo cáo', default => 'Chưa cấu hình quyền đọc' } }}
                        </span>
                    </div>
                    @if ($report['data'])
                        @php($data = $report['data'])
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
                    @php($insight = $searchInsights['data'])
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
                    <p class="shopee-admin-seo__note">Chưa có báo cáo xu hướng tìm kiếm.</p>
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
                    <p class="shopee-admin-seo__note">{{ $opportunities['period'] ? 'Chưa có đủ dữ liệu truy vấn để đề xuất.' : 'Chưa đồng bộ báo cáo Google Search Console vào Laravel.' }}</p>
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
                    <p class="shopee-admin-seo__note">Chưa có kết quả kiểm toán. Lệnh kiểm toán tự động chạy hằng ngày lúc 05:20 giờ Việt Nam.</p>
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
                <div class="shopee-admin-seo__url-list" role="list" aria-label="URL đủ điều kiện sitemap">
                    @foreach (array_slice($urls, 0, 100) as $url)
                        <div class="shopee-admin-seo__url" role="listitem">{{ $url }}</div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        @if ($activeTab === 'content')
            <x-filament::section heading="Kế hoạch kiểm duyệt & làm mới nội dung">
                <p class="shopee-admin-seo__note">Bản nháp phải được Admin duyệt trước khi xuất bản. Bài viết quá ngưỡng độ mới cần rà soát lại thông tin.</p>
                <h3 class="shopee-admin-seo__subheading">Bản nháp và bài chờ duyệt</h3>
                @forelse ($editorialQueue['drafts'] as $article)
                    <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}" wire:navigate class="alt-link">{{ $article->title }}</a></p>
                @empty
                    <p class="shopee-admin-seo__note">Không có bài chờ duyệt.</p>
                @endforelse
                <h3 class="shopee-admin-seo__subheading">Bài cần kiểm tra độ mới</h3>
                @forelse ($editorialQueue['review'] as $article)
                    <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}" wire:navigate class="alt-link">{{ $article->title }}</a> · {{ $article->updated_at->format('d/m/Y') }}</p>
                @empty
                    <p class="shopee-admin-seo__note">Không có bài vượt ngưỡng cần rà soát.</p>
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
</x-filament-panels::page>

<x-filament-panels::page>
    <div class="shopee-admin-seo">
        <x-filament::section heading="Trạng thái SEO">
            <div class="shopee-admin-seo__metrics">
                <div class="shopee-admin-seo__metric">
                    <span class="shopee-admin-seo__metric-label">URL sitemap</span>
                    <strong class="shopee-admin-seo__metric-value">{{ count($urls) }}</strong>
                </div>
                <div class="shopee-admin-seo__metric">
                    <span class="shopee-admin-seo__metric-label">Bài đã duyệt</span>
                    <strong class="shopee-admin-seo__metric-value">{{ $articles }}</strong>
                </div>
                <div class="shopee-admin-seo__metric">
                    <span class="shopee-admin-seo__metric-label">Sản phẩm đủ dữ liệu</span>
                    <strong class="shopee-admin-seo__metric-value">{{ $products }}</strong>
                </div>
                <div class="shopee-admin-seo__metric">
                    <span class="shopee-admin-seo__metric-label">Metadata / redirect</span>
                    <strong class="shopee-admin-seo__metric-value">{{ $overrides }} / {{ $redirects }}</strong>
                </div>
            </div>
            <p class="shopee-admin-seo__note">Đây là số liệu từ database, không phải số URL đã được Google index.</p>
        </x-filament::section>

        <x-filament::section heading="Tích hợp và quy trình kiểm duyệt">
            <p class="shopee-admin-seo__note">
                Bài nháp hoặc chờ duyệt: {{ $drafts }}. Cấu hình bật không đồng nghĩa đã xác minh quyền sở hữu hoặc đã gửi dữ liệu thành công.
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

        <x-filament::section heading="Google Search Console & GA4 — báo cáo thực tế">
            @foreach (['gsc' => 'Google Search Console', 'ga4' => 'GA4 Organic Search'] as $source => $label)
                @php($report = $googleReports[$source])
                <div class="shopee-admin-seo__integration-row">
                    <strong>{{ $label }}</strong>
                    <span>{{ match($report['status']) { 'ok' => 'Đã đồng bộ', 'error' => 'Lần đồng bộ gần nhất thất bại', 'pending' => 'Chưa có báo cáo', default => 'Chưa cấu hình quyền đọc' } }}</span>
                </div>
                @if($report['data'])
                    @php($data = $report['data'])
                    <p class="shopee-admin-seo__note">Kỳ {{ $data['from'] }} – {{ $data['to'] }} · cập nhật {{ $data['synced_at'] }}. Dữ liệu có độ trễ.</p>
                    @if($source === 'gsc')
                        <p>Click: {{ number_format($data['totals']['clicks']) }} · Impression: {{ number_format($data['totals']['impressions']) }} · CTR: {{ $data['totals']['ctr'] ?? '—' }}% · Vị trí TB: {{ $data['totals']['position'] ?? '—' }}</p>
                        @if($data['inspection'])
                            <p>URL Inspection trang chủ: {{ $data['inspection']['verdict'] ?? '—' }} · {{ $data['inspection']['coverageState'] ?? '—' }}</p>
                            <p>Robots: {{ $data['inspection']['robotsTxtState'] ?? '—' }} · Fetch: {{ $data['inspection']['pageFetchState'] ?? '—' }} · Indexing: {{ $data['inspection']['indexingState'] ?? '—' }}</p>
                        @else
                            <p>Chưa lấy được trạng thái index trang chủ.</p>
                        @endif
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead><tr><th scope="col">Truy vấn</th><th scope="col">Click</th><th scope="col">Impression</th><th scope="col">CTR</th><th scope="col">Vị trí</th></tr></thead>
                                <tbody>
                                    @forelse($data['queries'] as $row)
                                        <tr><td>{{ $row['query'] }}</td><td>{{ $row['clicks'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['ctr'] ?? '—' }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                                    @empty
                                        <tr><td colspan="5">Không có truy vấn trong dữ liệu Google trả về.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p>Phiên organic: {{ $data['sessions'] === null ? 'Chưa có dữ liệu' : number_format($data['sessions']) }} · Người dùng hoạt động: {{ $data['active_users'] === null ? '—' : number_format($data['active_users']) }} · Phiên tương tác: {{ $data['engaged_sessions'] === null ? '—' : number_format($data['engaged_sessions']) }}</p>
                        @if($data['thresholded'])<p>Google đã áp dụng ngưỡng bảo vệ dữ liệu cho báo cáo này.</p>@endif
                    @endif
                @endif
            @endforeach
            <p class="shopee-admin-seo__note">Quyền đọc báo cáo sử dụng service account riêng, không phải mã đo lường GA4 hoặc thẻ xác minh GSC. Không hiển thị số 0 khi chưa có kết nối.</p>
        </x-filament::section>

        <x-filament::section heading="Bộ từ khóa SEO ({{ $keywordCount }})">
            <p class="shopee-admin-seo__note">Danh sách ứng viên theo mục đích tìm kiếm, gồm {{ $keywordResearchCount }} gợi ý Google Autocomplete tại Việt Nam thu thập ngày 14/12/2026. Chưa xác minh lượng tìm kiếm, độ khó hoặc thứ hạng. Không tự động xuất bản trang cho từng từ khóa.</p>
            @foreach ($keywordClusters as $cluster)
                <details class="shopee-admin-seo__integration-row">
                    <summary>{{ $cluster['label'] }} · {{ count($cluster['terms']) }} từ khóa</summary>
                    <p><a href="{{ route($cluster['route']) }}" target="_blank" rel="noopener">Trang đích</a> · {{ $cluster['intent'] }}</p>
                    <p>{{ implode(' · ', $cluster['terms']) }}</p>
                </details>
            @endforeach
        </x-filament::section>

        <x-filament::section heading="Chất lượng sản phẩm và ngân sách API">
            <p>{{ $products }} sản phẩm trong sitemap / {{ $productCandidates }} bản ghi sản phẩm. Không đồng nghĩa Google đã index.</p>
            <p>{{ $pendingCandidates }} ứng viên đang chờ kiểm tra từ các lượt tra cứu. Chỉ xuất bản khi xác minh đúng shop, tên sản phẩm và lịch sử giá; ứng viên quá 30 ngày không có lượt tra cứu sẽ bị xóa.</p>
            <p>Ngưỡng nội bộ: 80/100, danh tính sản phẩm hợp lệ và tối thiểu 2 mốc giá. Đồng bộ tối đa {{ $productSyncLimit }} truy vấn lịch sử mỗi {{ $productSyncHours }} giờ khi được bật.</p>
            <p>Không đưa đơn hàng, mã theo dõi Affiliate hay lịch sử người dùng vào sitemap.</p>
            <p><a href="https://search.google.com/search-console" target="_blank" rel="noopener">Mở Google Search Console</a> · <a href="https://analytics.google.com/" target="_blank" rel="noopener">Mở Google Analytics</a></p>
        </x-filament::section>

        <x-filament::section heading="URL đủ điều kiện sitemap">
            <div class="shopee-admin-seo__url-list" role="list" aria-label="URL đủ điều kiện sitemap">
                @foreach (array_slice($urls, 0, 100) as $url)
                    <div class="shopee-admin-seo__url" role="listitem">{{ $url }}</div>
                @endforeach
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>

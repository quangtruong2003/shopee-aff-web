<x-filament-panels::page>
    <div class="shopee-admin-seo">
        <x-filament::section heading="AI Content Engine · OpenRouter" collapsible>
            <p>{{ $openRouterModel ? 'Model đã chọn: '.$openRouterModel : 'Chưa cấu hình OpenRouter.' }}</p>
            <p class="shopee-admin-seo__note">Nhập key và chọn model từ nút Cấu hình OpenRouter. Kiểm tra API chỉ xác minh key. Tạo bài nháp theo từ khóa khi Admin xác nhận; tối đa 5 lượt gọi trong 24 giờ. Không có lịch gọi AI tự động, không gửi dữ liệu tài khoản hay đơn hàng.</p>
            <p class="shopee-admin-seo__note">Bài AI phải được kiểm duyệt; model không tự nghiên cứu web hoặc xác minh giá/voucher thực tế.</p>
        </x-filament::section>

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
                        @if(isset($data['inspections']))
                            <details class="shopee-admin-seo__integration-row">
                                <summary>URL Inspection · {{ count($data['inspections']) }} trang chính</summary>
                                @foreach($data['inspections'] as $path => $inspection)
                                    <p>{{ $path }} · {{ $inspection['verdict'] ?? 'Chưa xác minh' }} · {{ $inspection['coverageState'] ?? '—' }}</p>
                                @endforeach
                            </details>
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

        <x-filament::section heading="Xu hướng tìm kiếm và trang đích" collapsible>
            <p class="shopee-admin-seo__note">Vị trí trung bình từ GSC phản ánh những lượt hiển thị được Google ghi nhận, không phải kết quả rank tracking theo thiết bị cố định. Các truy vấn ẩn danh có thể không xuất hiện trong bảng trang đích.</p>
            @if($searchInsights['data'])
                @php($insight = $searchInsights['data'])
                <p>{{ match($searchInsights['source']) { 'google_api' => 'Nguồn: Google API trực tiếp', 'google_api_stale' => 'Nguồn: Google API, báo cáo lần trước', default => 'Nguồn: bản chụp GSC được nhập thủ công, không phải kết nối trực tiếp; dữ liệu gần nhất có thể chưa đầy đủ' } }} · {{ $insight['from'] }} – {{ $insight['to'] }} · {{ $insight['synced_at'] }}</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col">Ngày (Pacific)</th><th scope="col">Click</th><th scope="col">Impression</th><th scope="col">CTR (%)</th><th scope="col">Vị trí TB</th></tr></thead>
                        <tbody>@forelse($insight['daily'] as $row)
                            <tr><td>{{ $row['date'] }}</td><td>{{ $row['clicks'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['ctr'] ?? '—' }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                        @empty<tr><td colspan="5">Không có ngày nào được trả về.</td></tr>@endforelse</tbody>
                    </table>
                </div>
                <h3 class="font-medium">Từ khóa và URL được hiển thị</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col">Truy vấn</th><th scope="col">URL</th><th scope="col">Impression</th><th scope="col">Vị trí TB</th></tr></thead>
                        <tbody>@forelse(array_slice($insight['query_pages'], 0, 50) as $row)
                            <tr><td>{{ $row['query'] }}</td><td class="break-all">{{ $row['page'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['position'] ?? '—' }}</td></tr>
                        @empty<tr><td colspan="4">Chưa có dữ liệu cặp truy vấn–trang đích.</td></tr>@endforelse</tbody>
                    </table>
                </div>
                <h3 class="font-medium">Cảnh báo cạnh tranh từ khóa nội bộ</h3>
                <p class="shopee-admin-seo__note">Tín hiệu cần xem xét: cùng truy vấn xuất hiện trên nhiều URL, mỗi URL ít nhất 5 impression. Không tự động đổi canonical, noindex hay redirect.</p>
                @forelse($searchInsights['overlaps'] as $overlap)
                    <details><summary>{{ $overlap['query'] }} · {{ $overlap['impressions'] }} impression cộng theo trang</summary>
                        @foreach($overlap['pages'] as $row)<p class="break-all">{{ $row['page'] }} · {{ $row['impressions'] }} impression</p>@endforeach
                    </details>
                @empty<p>Chưa phát hiện tín hiệu trong mẫu báo cáo.</p>@endforelse
            @else
                <p>Chưa có báo cáo xu hướng. Không suy diễn từ khóa chưa xuất hiện thành thứ hạng 0.</p>
            @endif
        </x-filament::section>

        <x-filament::section heading="Kiểm toán SEO định kỳ" collapsible>
            @if ($healthReport)
                <p class="shopee-admin-seo__note">Kiểm tra {{ count($healthReport['checks']) }} URL · {{ $healthReport['issues'] }} URL có phát hiện · {{ $healthReport['checked_at'] }}. Kiểm tra HTTP và HTML của website, không phải kết quả Google Index hoặc Core Web Vitals.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col">URL</th><th scope="col">HTTP</th><th scope="col">Thời gian (ms)</th><th scope="col">Phát hiện</th></tr></thead>
                        <tbody>
                            @foreach($healthReport['checks'] as $check)
                                <tr><td class="break-all">{{ $check['url'] }}</td><td>{{ $check['status'] ?? '—' }}</td><td>{{ $check['ms'] }}</td><td>{{ $check['issues'] ? implode(', ', $check['issues']) : 'Không phát hiện lỗi' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p>Chưa có kết quả kiểm toán. Lệnh seo:audit-health chạy hằng ngày lúc 05:20 giờ Việt Nam.</p>
            @endif
        </x-filament::section>

        <x-filament::section heading="Cơ hội cải thiện thứ hạng" collapsible>
            <p class="shopee-admin-seo__note">Dựa trên truy vấn GSC có ít nhất 10 impression trong kỳ, không phải điểm độ khó hoặc thứ hạng dự đoán.</p>
            @if($opportunities['period'])
                <p>Kỳ {{ implode(' – ', $opportunities['period']) }}{{ $opportunities['status'] === 'error' ? ' (dữ liệu lần đồng bộ thành công gần nhất)' : '' }}</p>
            @endif
            @forelse($opportunities['rows'] as $row)
                <div class="shopee-admin-seo__integration-row">
                    <div><strong>{{ $row['query'] }}</strong><p>{{ $row['recommendation'] }}</p></div>
                    <span>{{ $row['impressions'] }} impression · Vị trí TB {{ $row['position'] }}</span>
                </div>
            @empty
                <p>{{ $opportunities['period'] ? 'Chưa có đủ dữ liệu truy vấn để đề xuất.' : 'Chưa đồng bộ báo cáo Google Search Console vào Laravel.' }}</p>
            @endforelse
        </x-filament::section>

        <x-filament::section heading="Từ khóa ưu tiên ({{ count($priorityKeywords) }})" collapsible collapsed>
            <p class="shopee-admin-seo__note">Danh sách trọng tâm theo mức phù hợp với công cụ hiện có, không phải xếp hạng theo search volume. Dùng một trang đích cho các truy vấn cùng intent.</p>
            <div class="overflow-x-auto"><table class="w-full text-left text-sm">
                <thead><tr><th scope="col">Từ khóa</th><th scope="col">Nhóm</th><th scope="col">Trang đích</th></tr></thead>
                <tbody>@foreach($priorityKeywords as $keyword)<tr><td>{{ $keyword['term'] }}</td><td>{{ $keyword['cluster'] }}</td><td><a href="{{ route($keyword['route']) }}">{{ $keyword['intent'] }}</a></td></tr>@endforeach</tbody>
            </table></div>
        </x-filament::section>

        <x-filament::section heading="Kế hoạch nội dung" collapsible>
            <p class="shopee-admin-seo__note">Bản nháp phải được Admin duyệt trước khi xuất bản. Nội dung trên 90 ngày cần rà soát lại; không tự đổi ngày hoặc tự duyệt.</p>
            <h3 class="font-medium">Bản nháp và bài chờ duyệt</h3>
            @forelse($editorialQueue['drafts'] as $article)
                <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}">{{ $article->title }}</a></p>
            @empty
                <p>Không có bài chờ duyệt.</p>
            @endforelse
            <h3 class="font-medium">Bài cần kiểm tra độ mới</h3>
            @forelse($editorialQueue['review'] as $article)
                <p><a href="{{ \App\Filament\Resources\Articles\ArticleResource::getUrl('edit', ['record' => $article->id]) }}">{{ $article->title }}</a> · {{ $article->updated_at->format('d/m/Y') }}</p>
            @empty
                <p>Không có bài vượt ngưỡng 90 ngày.</p>
            @endforelse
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

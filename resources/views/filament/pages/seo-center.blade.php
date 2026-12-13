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

        <x-filament::section heading="URL đủ điều kiện sitemap">
            <div class="shopee-admin-seo__url-list" role="list" aria-label="URL đủ điều kiện sitemap">
                @foreach (array_slice($urls, 0, 100) as $url)
                    <div class="shopee-admin-seo__url" role="listitem">{{ $url }}</div>
                @endforeach
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>

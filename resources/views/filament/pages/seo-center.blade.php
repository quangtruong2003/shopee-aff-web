<x-filament-panels::page>
    <x-filament::section heading="Trạng thái SEO">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>URL sitemap <strong>{{ count($urls) }}</strong></div>
            <div>Bài đã duyệt <strong>{{ $articles }}</strong></div>
            <div>Sản phẩm đủ dữ liệu <strong>{{ $products }}</strong></div>
            <div>Metadata / redirect <strong>{{ $overrides }} / {{ $redirects }}</strong></div>
        </div>
        <p class="mt-4 text-sm">Đây là số liệu từ database, không phải số URL đã được Google index.</p>
    </x-filament::section>
    <x-filament::section heading="Tích hợp và quy trình kiểm duyệt">
        <p class="mb-3 text-sm">Bài nháp hoặc chờ duyệt: {{ $drafts }}. Cấu hình bật không đồng nghĩa đã xác minh quyền sở hữu hoặc đã gửi dữ liệu thành công.</p>
        <dl class="space-y-2">
            @foreach($integrations as $name => $enabled)
                <div class="flex flex-wrap justify-between gap-2"><dt>{{ $name }}</dt><dd>{{ $enabled ? 'Đã cấu hình' : 'Chưa cấu hình' }}</dd></div>
            @endforeach
        </dl>
    </x-filament::section>
    <x-filament::section heading="URL đủ điều kiện sitemap">
        <div class="space-y-2 max-h-96 overflow-auto">@foreach(array_slice($urls,0,100) as $url)<div class="break-all text-sm">{{ $url }}</div>@endforeach</div>
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section heading="Khoảng thời gian">
        <form wire:submit="applyRange" class="space-y-4 shopee-admin-analytics__range-form">
            <div class="shopee-admin-analytics__presets" role="group" aria-label="Khoảng thời gian nhanh">@foreach([1=>'Hôm nay',7=>'7 ngày',30=>'30 ngày',90=>'90 ngày'] as $days=>$label)<x-filament::button type="button" color="gray" wire:click="preset({{ $days }})" wire:loading.attr="disabled" wire:target="preset">{{ $label }}</x-filament::button>@endforeach</div>
            <div class="shopee-admin-analytics__range-fields">
                <label class="grid gap-1 text-sm">Từ ngày <x-filament::input.wrapper><x-filament::input type="date" wire:model="fromDate" /></x-filament::input.wrapper></label>
                <label class="grid gap-1 text-sm">Đến ngày <x-filament::input.wrapper><x-filament::input type="date" wire:model="toDate" /></x-filament::input.wrapper></label>
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="applyRange">Áp dụng</x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="export" wire:loading.attr="disabled" wire:target="export">Xuất CSV</x-filament::button>
            </div>
            @error('fromDate')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
            @error('toDate')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
        </form>
        <p class="mt-3 text-sm text-gray-500" aria-live="polite">Múi giờ Việt Nam · {{ $appliedFrom }} đến {{ $appliedTo }} · Bộ đếm nội bộ {{ $enabled?'đang bật':'đã tắt' }}.</p>
    </x-filament::section>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach(['views'=>'Lượt xem công khai','registrations'=>'Đăng ký mới','links'=>'Link đã tạo','clicks'=>'Lượt mở link quan sát được','orders'=>'Đơn ghi nhận lần đầu','paid'=>'Đơn được cộng ví lần đầu','credited'=>'Tiền đã cộng ví (VND)'] as $key=>$label)
            <x-filament::section><p class="text-sm text-gray-500">{{ $label }}</p><p class="text-2xl font-semibold tabular-nums">{{ number_format($report[$key],0,',','.') }}</p><p class="text-xs text-gray-500">Kỳ trước: {{ number_format($previous[$key],0,',','.') }}</p></x-filament::section>
        @endforeach
    </div>
    <x-filament::section heading="Xu hướng truy cập">
        <p class="mb-3 text-sm text-gray-500">Lượt xem và mở link là số lượt ước tính, không phải số khách duy nhất; không có dữ liệu lịch sử trước khi triển khai bộ đếm.</p>
        @php($peak=max(1,...array_column($report['days'],'views'),...array_column($report['days'],'clicks'),...array_column($report['days'],'links')))
        <svg viewBox="0 0 640 180" role="img" aria-label="Biểu đồ lượt xem, mở link và tạo link theo ngày" style="width:100%;height:auto">
            @foreach([0,1,2,3,4] as $i)<path d="M0 {{ 10+$i*40 }} H640" stroke="currentColor" opacity=".10"/>@endforeach
            @foreach(['views'=>'views','clicks'=>'clicks','links'=>'links'] as $key=>$series)
                <polyline class="shopee-admin-analytics__series--{{ $series }}" fill="none" stroke-width="2" points="{{ collect(array_values($report['days']))->map(fn($row,$i)=>round(8+$i*624/max(1,count($report['days'])-1),2).','.round(170-160*$row[$key]/$peak,2))->implode(' ') }}"/>
            @endforeach
        </svg>
        <div class="shopee-admin-analytics__chart-caption text-xs text-gray-500">
            <span>{{ $appliedFrom }}</span>
            <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ">
                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--views"></span>Lượt xem</span>
                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--clicks"></span>Mở link</span>
                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--links"></span>Tạo link</span>
            </div>
            <span>{{ $appliedTo }}</span>
        </div>
        <details class="mt-4"><summary class="cursor-pointer text-sm">Xem bảng số liệu theo ngày</summary><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th scope="col" class="text-start">Ngày</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th><th scope="col">Tạo link</th><th scope="col">Đăng ký</th></tr></thead><tbody>@foreach($report['days'] as $date=>$day)<tr><td>{{ $date }}</td><td class="text-center">{{ $day['views'] }}</td><td class="text-center">{{ $day['clicks'] }}</td><td class="text-center">{{ $day['links'] }}</td><td class="text-center">{{ $day['registrations'] }}</td></tr>@endforeach</tbody></table></div></details>
    </x-filament::section>
    <div class="grid gap-4 lg:grid-cols-2">
        <x-filament::section heading="Nhóm trang phổ biến">
            @forelse($report['pages'] as $group=>$count)<div class="flex justify-between gap-2 py-2"><span>{{ $labels[$group] ?? $group }}</span><strong>{{ number_format($count,0,',','.') }}</strong></div>@empty<p class="text-sm text-gray-500">Chưa có lượt xem trong kỳ.</p>@endforelse
        </x-filament::section>
        <x-filament::section heading="Nguồn tạo link">
            @foreach(['web'=>'Website','tg'=>'Telegram'] as $key=>$label)<div class="flex justify-between gap-2 py-2"><span>{{ $label }}</span><strong>{{ number_format($report['sources'][$key] ?? 0,0,',','.') }}</strong></div>@endforeach
            <p class="mt-3 text-sm text-gray-500">Tiền cộng ví là tổng ghi có trước clawback, không phải lợi nhuận. Đối soát tài chính dùng Dashboard vận hành.</p>
        </x-filament::section>
    </div>
    <x-filament::section heading="Lưu trữ theo tháng">
        <p class="mb-3 text-sm text-gray-500">Tổng hợp theo tháng từ dữ liệu ngày còn giữ và kho lưu trữ tháng, không cộng trùng.</p>
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th scope="col" class="text-start">Tháng</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th></tr></thead><tbody>
        @forelse($archive as $period=>$rows)<tr><td>{{ $period }}</td><td class="text-center">{{ $rows->firstWhere('metric','page_view')?->total ?? 0 }}</td><td class="text-center">{{ $rows->firstWhere('metric','affiliate_click')?->total ?? 0 }}</td></tr>@empty<tr><td colspan="3" class="py-3 text-gray-500">Chưa có dữ liệu lưu trữ.</td></tr>@endforelse
        </tbody></table></div>
    </x-filament::section>
</x-filament-panels::page>

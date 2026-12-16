<x-filament-panels::page>
    <div class="shopee-admin-analytics" wire:init="loadAnalytics">
        <x-filament::section heading="Khoảng thời gian">
            <form wire:submit="applyRange" class="shopee-admin-analytics__range-form">
                <div class="shopee-admin-analytics__presets" role="group" aria-label="Khoảng thời gian nhanh">
                    @foreach ([1 => 'Hôm nay', 7 => '7 ngày', 30 => '30 ngày', 90 => '90 ngày'] as $days => $label)
                        <x-filament::button
                            type="button"
                            :color="$activePreset === $days ? 'primary' : 'gray'"
                            wire:click="preset({{ $days }})"
                            wire:loading.attr="disabled"
                            wire:target="preset,applyRange"
                        >
                            {{ $label }}
                        </x-filament::button>
                    @endforeach
                </div>
                <div class="shopee-admin-analytics__range-fields">
                    <label class="grid gap-1 text-sm font-medium text-gray-700 dark:text-gray-200">
                        Từ ngày
                        <x-filament::input.wrapper><x-filament::input type="date" wire:model="fromDate" /></x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1 text-sm font-medium text-gray-700 dark:text-gray-200">
                        Đến ngày
                        <x-filament::input.wrapper><x-filament::input type="date" wire:model="toDate" /></x-filament::input.wrapper>
                    </label>
                    <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="preset,applyRange">
                        <span wire:loading.remove wire:target="applyRange">Áp dụng</span>
                        <span wire:loading wire:target="applyRange">Đang tải…</span>
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" wire:click="export" wire:loading.attr="disabled" wire:target="export">Xuất CSV</x-filament::button>
                </div>
                @error('fromDate')<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
                @error('toDate')<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
            </form>
            <p class="shopee-admin-analytics__note" aria-live="polite">
                Múi giờ Việt Nam · {{ $appliedFrom }} đến {{ $appliedTo }} · Bộ đếm nội bộ <strong>{{ $enabled ? 'đang bật' : 'đã tắt' }}</strong>
                · <a href="{{ $settingsUrl }}" wire:navigate class="alt-link">Cấu hình đo lường →</a>
            </p>
        </x-filament::section>

        @php
            $metricPlaceholders = [
                ['label' => 'w-28', 'value' => 'w-20', 'prev' => 'w-32'],
                ['label' => 'w-24', 'value' => 'w-16', 'prev' => 'w-28'],
                ['label' => 'w-20', 'value' => 'w-20', 'prev' => 'w-32'],
                ['label' => 'w-36', 'value' => 'w-24', 'prev' => 'w-32'],
                ['label' => 'w-32', 'value' => 'w-16', 'prev' => 'w-28'],
                ['label' => 'w-36', 'value' => 'w-16', 'prev' => 'w-28'],
                ['label' => 'w-36', 'value' => 'w-28', 'prev' => 'w-36'],
            ];
            $chartBarHeights = ['h-16', 'h-24', 'h-20', 'h-32', 'h-28', 'h-36', 'h-24', 'h-32', 'h-20', 'h-28', 'h-36', 'h-24'];
        @endphp

        @if (! $readyToLoad)
            <div class="shopee-admin-analytics admin-skel-region" role="status" aria-busy="true" data-analytics-skeleton="initial">
                <span class="fi-sr-only">Đang tải số liệu thống kê tăng trưởng…</span>

                <div aria-hidden="true" class="shopee-admin-analytics__metrics">
                    @foreach ($metricPlaceholders as $card)
                        <x-filament::section class="shopee-admin-analytics__metric admin-shimmer--card">
                            <div class="space-y-3">
                                <div class="admin-shimmer h-3.5 {{ $card['label'] }} max-w-full"></div>
                                <div class="admin-shimmer h-7 {{ $card['value'] }} max-w-full rounded-md"></div>
                                <div class="flex items-center gap-2">
                                    <div class="admin-shimmer h-3.5 {{ $card['prev'] }} max-w-full"></div>
                                    <div class="admin-shimmer admin-shimmer--pill h-4 w-12 shrink-0"></div>
                                </div>
                            </div>
                        </x-filament::section>
                    @endforeach
                </div>

                <x-filament::section heading="Xu hướng truy cập">
                    <div aria-hidden="true" class="space-y-4">
                        <div class="admin-shimmer h-3.5 w-3/4 max-w-xl"></div>
                        <div class="flex aspect-[640/190] min-h-44 w-full items-end gap-2 rounded-lg border border-gray-200/70 p-4 dark:border-white/10">
                            @foreach ($chartBarHeights as $barHeight)
                                <div class="admin-shimmer flex-1 {{ $barHeight }} rounded-t-md"></div>
                            @endforeach
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="admin-shimmer h-3 w-20"></div>
                            <div class="flex items-center gap-4">
                                <div class="admin-shimmer h-3 w-16"></div>
                                <div class="admin-shimmer h-3 w-16"></div>
                                <div class="admin-shimmer h-3 w-16"></div>
                            </div>
                            <div class="admin-shimmer h-3 w-20"></div>
                        </div>
                    </div>
                </x-filament::section>

                <div aria-hidden="true" class="shopee-admin-analytics__breakdown">
                    <x-filament::section heading="Nhóm trang phổ biến">
                        @foreach (['w-40', 'w-32', 'w-36', 'w-28'] as $width)
                            <div class="shopee-admin-analytics__breakdown-row">
                                <span class="admin-shimmer h-4 {{ $width }}"></span>
                                <span class="admin-shimmer h-4 w-14 shrink-0"></span>
                            </div>
                        @endforeach
                    </x-filament::section>
                    <x-filament::section heading="Nguồn tạo link">
                        @foreach (['w-24', 'w-28'] as $width)
                            <div class="shopee-admin-analytics__breakdown-row">
                                <span class="admin-shimmer h-4 {{ $width }}"></span>
                                <span class="admin-shimmer h-4 w-14 shrink-0"></span>
                            </div>
                        @endforeach
                        <div class="mt-3 space-y-2">
                            <div class="admin-shimmer h-3.5 w-full"></div>
                            <div class="admin-shimmer h-3.5 w-4/5"></div>
                        </div>
                    </x-filament::section>
                </div>

                <x-filament::section heading="Lưu trữ theo tháng">
                    <div aria-hidden="true" class="space-y-3">
                        <div class="admin-shimmer h-3.5 w-2/3 max-w-lg"></div>
                        <div class="space-y-2.5 rounded-lg border border-gray-200/70 p-3 dark:border-white/10">
                            @for ($row = 0; $row < 3; $row++)
                                <div class="grid grid-cols-3 gap-4">
                                    <div class="admin-shimmer h-4 w-24"></div>
                                    <div class="admin-shimmer mx-auto h-4 w-16"></div>
                                    <div class="admin-shimmer mx-auto h-4 w-16"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                </x-filament::section>
            </div>
        @else
            <div wire:loading.block.delay.short wire:target="preset,applyRange" role="status" aria-busy="true" data-analytics-skeleton="updating">
                <div class="shopee-admin-analytics admin-skel-region">
                    <span class="fi-sr-only">Đang cập nhật số liệu theo khoảng thời gian mới…</span>

                    <div aria-hidden="true" class="shopee-admin-analytics__metrics">
                        @foreach ($metricPlaceholders as $card)
                            <x-filament::section class="shopee-admin-analytics__metric admin-shimmer--card">
                                <div class="space-y-3">
                                    <div class="admin-shimmer h-3.5 {{ $card['label'] }} max-w-full"></div>
                                    <div class="admin-shimmer h-7 {{ $card['value'] }} max-w-full rounded-md"></div>
                                    <div class="flex items-center gap-2">
                                        <div class="admin-shimmer h-3.5 {{ $card['prev'] }} max-w-full"></div>
                                        <div class="admin-shimmer admin-shimmer--pill h-4 w-12 shrink-0"></div>
                                    </div>
                                </div>
                            </x-filament::section>
                        @endforeach
                    </div>

                    <x-filament::section heading="Xu hướng truy cập">
                        <div aria-hidden="true" class="space-y-4">
                            <div class="admin-shimmer h-3.5 w-3/4 max-w-xl"></div>
                            <div class="flex aspect-[640/190] min-h-44 w-full items-end gap-2 rounded-lg border border-gray-200/70 p-4 dark:border-white/10">
                                @foreach ($chartBarHeights as $barHeight)
                                    <div class="admin-shimmer flex-1 {{ $barHeight }} rounded-t-md"></div>
                                @endforeach
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="admin-shimmer h-3 w-20"></div>
                                <div class="flex items-center gap-4">
                                    <div class="admin-shimmer h-3 w-16"></div>
                                    <div class="admin-shimmer h-3 w-16"></div>
                                    <div class="admin-shimmer h-3 w-16"></div>
                                </div>
                                <div class="admin-shimmer h-3 w-20"></div>
                            </div>
                        </div>
                    </x-filament::section>

                    <div aria-hidden="true" class="shopee-admin-analytics__breakdown">
                        <x-filament::section heading="Nhóm trang phổ biến">
                            @foreach (['w-40', 'w-32', 'w-36', 'w-28'] as $width)
                                <div class="shopee-admin-analytics__breakdown-row">
                                    <span class="admin-shimmer h-4 {{ $width }}"></span>
                                    <span class="admin-shimmer h-4 w-14 shrink-0"></span>
                                </div>
                            @endforeach
                        </x-filament::section>
                        <x-filament::section heading="Nguồn tạo link">
                            @foreach (['w-24', 'w-28'] as $width)
                                <div class="shopee-admin-analytics__breakdown-row">
                                    <span class="admin-shimmer h-4 {{ $width }}"></span>
                                    <span class="admin-shimmer h-4 w-14 shrink-0"></span>
                                </div>
                            @endforeach
                            <div class="mt-3 space-y-2">
                                <div class="admin-shimmer h-3.5 w-full"></div>
                                <div class="admin-shimmer h-3.5 w-4/5"></div>
                            </div>
                        </x-filament::section>
                    </div>
                </div>
            </div>

            <div wire:loading.remove.delay.short wire:target="preset,applyRange">
                <div class="shopee-admin-analytics admin-shimmer-fade-in">
                    <div class="shopee-admin-analytics__metrics">
                        @foreach (['views' => 'Lượt xem công khai', 'registrations' => 'Đăng ký mới', 'links' => 'Link đã tạo', 'clicks' => 'Lượt mở link quan sát được', 'orders' => 'Đơn ghi nhận lần đầu', 'paid' => 'Đơn được cộng ví lần đầu', 'credited' => 'Tiền đã cộng ví (VND)'] as $key => $label)
                            @php
                                $currVal = (int) ($report[$key] ?? 0);
                                $prevVal = (int) ($previous[$key] ?? 0);
                                $deltaPct = $prevVal > 0 ? round((($currVal - $prevVal) / $prevVal) * 100, 1) : ($currVal > 0 ? 100.0 : 0.0);
                                $deltaTone = $currVal > $prevVal ? 'up' : ($currVal < $prevVal ? 'down' : 'flat');
                                $deltaSign = $deltaPct > 0 ? '+' : '';
                            @endphp
                            <x-filament::section class="shopee-admin-analytics__metric">
                                <p class="shopee-admin-analytics__metric-label">{{ $label }}</p>
                                <p class="shopee-admin-analytics__metric-value">{{ number_format($currVal, 0, ',', '.') }}</p>
                                <p class="shopee-admin-analytics__metric-previous">
                                    Kỳ trước: {{ number_format($prevVal, 0, ',', '.') }}
                                    <span class="shopee-admin-analytics__delta shopee-admin-analytics__delta--{{ $deltaTone }}">
                                        {{ $deltaSign }}{{ number_format($deltaPct, 1, ',', '.') }}%
                                    </span>
                                </p>
                            </x-filament::section>
                        @endforeach
                    </div>

                    <x-filament::section heading="Xu hướng truy cập">
                        <p class="shopee-admin-analytics__note">
                            Lượt xem và mở link là số lượt ước tính, không phải số khách duy nhất; không có dữ liệu lịch sử trước khi triển khai bộ đếm.
                        </p>
                        @php($peak = max(1, ...array_column($report['days'], 'views'), ...array_column($report['days'], 'clicks'), ...array_column($report['days'], 'links')))
                        <svg class="shopee-admin-analytics__chart" viewBox="0 0 640 190" role="img" aria-label="Biểu đồ lượt xem, mở link và tạo link theo ngày">
                            @foreach ([0 => $peak, 1 => (int) round($peak * 0.75), 2 => (int) round($peak * 0.5), 3 => (int) round($peak * 0.25), 4 => 0] as $i => $tickVal)
                                <path d="M44 {{ 12 + $i * 40 }} H636" stroke="currentColor" opacity=".10" />
                                <text x="40" y="{{ 16 + $i * 40 }}" text-anchor="end" fill="currentColor" opacity=".55" font-size="10">{{ number_format($tickVal, 0, ',', '.') }}</text>
                            @endforeach
                            @foreach (['views' => 'views', 'clicks' => 'clicks', 'links' => 'links'] as $key => $series)
                                <polyline class="shopee-admin-analytics__series--{{ $series }}" fill="none" stroke-width="2" points="{{ collect(array_values($report['days']))->map(fn ($row, $i) => round(48 + $i * 584 / max(1, count($report['days']) - 1), 2).','.round(172 - 160 * $row[$key] / $peak, 2))->implode(' ') }}" />
                            @endforeach
                        </svg>
                        <div class="shopee-admin-analytics__chart-caption">
                            <span>{{ $appliedFrom }}</span>
                            <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ">
                                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--views"></span>Lượt xem</span>
                                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--clicks"></span>Mở link</span>
                                <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--links"></span>Tạo link</span>
                            </div>
                            <span>{{ $appliedTo }}</span>
                        </div>
                        <details class="shopee-admin-analytics__details">
                            <summary>Xem bảng số liệu theo ngày</summary>
                            <div class="shopee-admin-analytics__table-wrap">
                                <table class="shopee-admin-analytics__table">
                                    <thead>
                                        <tr><th scope="col">Ngày</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th><th scope="col">Tạo link</th><th scope="col">Đăng ký</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($report['days'] as $date => $day)
                                            <tr><td>{{ $date }}</td><td>{{ $day['views'] }}</td><td>{{ $day['clicks'] }}</td><td>{{ $day['links'] }}</td><td>{{ $day['registrations'] }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </x-filament::section>

                    <div class="shopee-admin-analytics__breakdown">
                        <x-filament::section heading="Nhóm trang phổ biến">
                            @forelse ($report['pages'] as $group => $count)
                                <div class="shopee-admin-analytics__breakdown-row"><span>{{ $labels[$group] ?? $group }}</span><strong>{{ number_format($count, 0, ',', '.') }}</strong></div>
                            @empty
                                <p class="shopee-admin-analytics__note">Chưa có lượt xem trong kỳ.</p>
                            @endforelse
                        </x-filament::section>
                        <x-filament::section heading="Nguồn tạo link">
                            @foreach (['web' => 'Website', 'tg' => 'Telegram'] as $key => $label)
                                <div class="shopee-admin-analytics__breakdown-row"><span>{{ $label }}</span><strong>{{ number_format($report['sources'][$key] ?? 0, 0, ',', '.') }}</strong></div>
                            @endforeach
                            <p class="shopee-admin-analytics__note">
                                Tiền cộng ví là tổng ghi có trước truy thu, không phải lợi nhuận. Đối soát tài chính dùng Tổng quan vận hành.
                            </p>
                        </x-filament::section>
                    </div>

                    <x-filament::section heading="Lưu trữ theo tháng">
                        <p class="shopee-admin-analytics__note">
                            Tổng hợp theo tháng từ dữ liệu ngày còn giữ và kho lưu trữ tháng, không cộng trùng.
                        </p>
                        <div class="shopee-admin-analytics__table-wrap">
                            <table class="shopee-admin-analytics__table">
                                <thead><tr><th scope="col">Tháng</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th></tr></thead>
                                <tbody>
                                    @forelse ($archive as $period => $rows)
                                        <tr><td>{{ $period }}</td><td>{{ $rows->firstWhere('metric', 'page_view')?->total ?? 0 }}</td><td>{{ $rows->firstWhere('metric', 'affiliate_click')?->total ?? 0 }}</td></tr>
                                    @empty
                                        <tr><td colspan="3">Chưa có dữ liệu lưu trữ.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </x-filament::section>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>

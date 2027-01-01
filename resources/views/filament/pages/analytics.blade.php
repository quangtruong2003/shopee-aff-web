<x-filament-panels::page>
    @php
        $rangeTargets = 'preset,applyRange,resetRange,fromDate,toDate,activePreset';
        $errorMessage = $loadError ?? $rangeError ?? ($errors->first('fromDate') ?: $errors->first('toDate'));
        $metricLabels = ['views' => 'Lượt xem công khai', 'registrations' => 'Đăng ký mới', 'links' => 'Link đã tạo', 'clicks' => 'Lượt mở link quan sát được', 'orders' => 'Đơn ghi nhận lần đầu', 'paid' => 'Đơn được cộng ví lần đầu', 'credited' => 'Tiền đã cộng ví (VND)'];
    @endphp

    <div class="shopee-admin-analytics" data-analytics-report wire:init="loadAnalytics">
        @if ($loadError)
            @include('filament.pages.partials.report-range-error', [
                'loadErrorTitle' => 'Không thể tải dữ liệu thống kê',
                'resetLabel' => 'Đặt lại 7 ngày',
            ])
        @endif

        <div class="admin-report-range-context">
            <p class="shopee-admin-analytics__note" aria-live="polite">
                Múi giờ Việt Nam · {{ $appliedFrom }} đến {{ $appliedTo }} · Bộ đếm nội bộ <strong>{{ $enabled ? 'đang bật' : 'đã tắt' }}</strong>
                · <a href="{{ $settingsUrl }}" wire:navigate class="alt-link">Cấu hình đo lường →</a>
            </p>
            <a href="#analytics-range" class="alt-link admin-report-range-jump">Đổi kỳ</a>
        </div>

        <div class="shopee-admin-analytics__metrics" @if (! $readyToLoad) aria-busy="true" @else wire:loading.attr="aria-busy" wire:target="{{ $rangeTargets }}" @endif data-analytics-metrics>
            @foreach ($metricLabels as $key => $label)
                @include('filament.pages.partials.analytics-comparison-metric', [
                    'label' => $label,
                    'current' => (int) ($report[$key] ?? 0),
                    'prior' => (int) ($previous[$key] ?? 0),
                    'pending' => ! $readyToLoad,
                    'rangeTargets' => $rangeTargets,
                ])
            @endforeach
        </div>

        <x-filament::section id="analytics-range" tabindex="-1" class="admin-report-range-anchor" heading="Khoảng thời gian">
            <form wire:submit="applyRange" class="shopee-admin-analytics__range-form">
                <div class="shopee-admin-analytics__presets" role="group" aria-label="Khoảng thời gian nhanh">
                    @foreach ([1 => 'Hôm nay', 7 => '7 ngày', 30 => '30 ngày', 90 => '90 ngày'] as $days => $label)
                        <x-filament::button
                            type="button"
                            :color="$activePreset === $days ? 'primary' : 'gray'"
                            :aria-pressed="$activePreset === $days ? 'true' : 'false'"
                            :loading-indicator="false"
                            wire:click="preset({{ $days }})"
                            wire:loading.attr="disabled"
                            wire:target="{{ $rangeTargets }}"
                        >
                            <span class="admin-btn-inline">
                                <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="preset({{ $days }})" aria-hidden="true"></span>
                                <span class="admin-btn-inline__label">{{ $label }}</span>
                            </span>
                        </x-filament::button>
                    @endforeach
                </div>
                <div class="shopee-admin-analytics__range-fields">
                    <label class="grid gap-1 text-sm font-medium text-gray-700 dark:text-gray-200">
                        Từ ngày
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="date"
                                wire:model="fromDate"
                                wire:loading.attr="disabled"
                                wire:target="preset,applyRange,resetRange"
                            />
                        </x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1 text-sm font-medium text-gray-700 dark:text-gray-200">
                        Đến ngày
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="date"
                                wire:model="toDate"
                                wire:loading.attr="disabled"
                                wire:target="preset,applyRange,resetRange"
                            />
                        </x-filament::input.wrapper>
                    </label>
                    <x-filament::button
                        type="submit"
                        :loading-indicator="false"
                        wire:loading.attr="disabled"
                        wire:target="{{ $rangeTargets }}"
                    >
                        <span class="admin-btn-inline">
                            <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="applyRange" aria-hidden="true"></span>
                            <span class="admin-btn-inline__label">Áp dụng</span>
                        </span>
                    </x-filament::button>
                    <x-filament::button
                        type="button"
                        color="gray"
                        :loading-indicator="false"
                        wire:click="export"
                        wire:loading.attr="disabled"
                        wire:target="export"
                    >
                        <span class="admin-btn-inline">
                            <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="export" aria-hidden="true"></span>
                            <span class="admin-btn-inline__label">Xuất CSV</span>
                        </span>
                    </x-filament::button>
                </div>

                @if ($errorMessage && ! $loadError)
                    @include('filament.pages.partials.report-range-error', [
                        'loadErrorTitle' => 'Không thể tải dữ liệu thống kê',
                        'resetLabel' => 'Đặt lại 7 ngày',
                    ])
                @endif
            </form>
        </x-filament::section>

        <x-filament::section heading="Xu hướng truy cập">
            <p class="shopee-admin-analytics__note">Lượt xem và mở link là số lượt ước tính, không phải số khách duy nhất; không có dữ liệu lịch sử trước khi triển khai bộ đếm.</p>
            <div class="admin-report-data-swap" @if (! $readyToLoad) aria-busy="true" @else wire:loading.attr="aria-busy" wire:target="{{ $rangeTargets }}" @endif>
                @if ($readyToLoad)
                    <div wire:loading.class.delay.short="admin-report-data-hidden" wire:loading.attr.delay.short="inert" wire:target="{{ $rangeTargets }}">
            @if (! $hasChartActivity)
                <div class="admin-empty-state">
                    <div class="admin-empty-state__icon" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-chart-bar" />
                    </div>
                    <p class="admin-empty-state__title">
                        @if (! $enabled)
                            Bộ đếm truy cập nội bộ đang tắt
                        @elseif (! $hasAnyActivity)
                            Chưa có dữ liệu tăng trưởng trong khoảng thời gian này
                        @else
                            Chưa có lượt xem, mở link hoặc tạo link trong kỳ này
                        @endif
                    </p>
                    <p class="admin-empty-state__desc">
                        Từ {{ $appliedFrom }} đến {{ $appliedTo }} chưa ghi nhận lượt xem công khai, mở link hay tạo link nào.
                        @if (! $enabled)
                            Bật bộ đếm nội bộ trong phần cấu hình để bắt đầu thu thập dữ liệu truy cập.
                        @else
                            Hãy mở rộng khoảng thời gian để xem xu hướng tổng thể.
                        @endif
                    </p>
                    <div class="admin-empty-state__actions">
                        @if ($activePreset !== 30)
                            <x-filament::button
                                type="button"
                                size="sm"
                                color="primary"
                                wire:click="preset(30)"
                                wire:loading.attr="disabled"
                                wire:target="{{ $rangeTargets }}"
                            >
                                Xem 30 ngày gần nhất
                            </x-filament::button>
                        @else
                            <x-filament::button
                                type="button"
                                size="sm"
                                color="primary"
                                wire:click="preset(90)"
                                wire:loading.attr="disabled"
                                wire:target="{{ $rangeTargets }}"
                            >
                                Xem 90 ngày gần nhất
                            </x-filament::button>
                        @endif
                        @if (! $enabled)
                            <x-filament::button
                                tag="a"
                                size="sm"
                                color="gray"
                                :href="$settingsUrl"
                                wire:navigate
                            >
                                Mở cấu hình đo lường
                            </x-filament::button>
                        @endif
                    </div>
                </div>
            @else
                <div
                    wire:key="analytics-chart-{{ $appliedFrom }}-{{ $appliedTo }}-{{ $chart['peak'] }}"
                    x-data="{
                        activeIdx: null,
                        points: @js($chart['points']),
                        fmt(n) { return Number(n || 0).toLocaleString('vi-VN'); },
                        step(delta) {
                            if (!this.points.length) { return; }
                            if (this.activeIdx === null) {
                                this.activeIdx = delta > 0 ? 0 : this.points.length - 1;
                                return;
                            }
                            this.activeIdx = Math.max(0, Math.min(this.points.length - 1, this.activeIdx + delta));
                        }
                    }"
                    tabindex="0"
                    role="region"
                    aria-label="Biểu đồ xu hướng truy cập tương tác. Dùng phím mũi tên trái phải để xem từng ngày."
                    x-on:keydown.arrow-right.prevent="step(1)"
                    x-on:keydown.arrow-left.prevent="step(-1)"
                    x-on:keydown.home.prevent="activeIdx = points.length ? 0 : null"
                    x-on:keydown.end.prevent="activeIdx = points.length ? points.length - 1 : null"
                    x-on:keydown.escape="activeIdx = null"
                    x-on:mouseleave="activeIdx = null"
                >
                    <div class="admin-report-plot">
                        @include('filament.pages.partials.report-chart-axis', ['ticks' => $chart['ticks'], 'canvasHeight' => 210])
                        <svg
                            class="shopee-admin-analytics__chart"
                            viewBox="0 0 640 210"
                        preserveAspectRatio="none"
                            role="img"
                            aria-label="Biểu đồ lượt xem, mở link và tạo link theo ngày"
                        >
                            @foreach ($chart['ticks'] as $tick)
                                <path d="M{{ $chart['plotLeft'] }} {{ $tick['y'] }} H{{ $chart['plotRight'] }}" stroke="currentColor" opacity=".12" />
                                <text class="admin-report-plot__svg-tick" x="{{ $chart['plotLeft'] - 6 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end" fill="currentColor" opacity=".68" font-size="12">{{ $tick['label'] }}</text>
                            @endforeach

                            @if (count($chart['points']) > 1)
                                @foreach (['views', 'clicks', 'links'] as $series)
                                    <polyline
                                        class="shopee-admin-analytics__series--{{ $series }}"
                                        fill="none"
                                        stroke-width="2.25"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        points="{{ $chart['polylines'][$series] }}"
                                    />
                                @endforeach
                            @else
                                @php($only = $chart['points'][0])
                                <circle cx="{{ $only['x'] }}" cy="{{ $only['yViews'] }}" r="5" class="shopee-admin-analytics__series--views" fill="currentColor" stroke-width="2" />
                                <circle cx="{{ $only['x'] }}" cy="{{ $only['yClicks'] }}" r="5" class="shopee-admin-analytics__series--clicks" fill="currentColor" stroke-width="2" />
                                <circle cx="{{ $only['x'] }}" cy="{{ $only['yLinks'] }}" r="5" class="shopee-admin-analytics__series--links" fill="currentColor" stroke-width="2" />
                            @endif

                            <g x-show="activeIdx !== null && Boolean(points[activeIdx])" x-cloak pointer-events="none">
                                <line
                                    :x1="points[activeIdx]?.x ?? 0"
                                    :x2="points[activeIdx]?.x ?? 0"
                                    y1="{{ $chart['plotTop'] }}"
                                    y2="{{ $chart['plotBottom'] }}"
                                    stroke="currentColor"
                                    stroke-dasharray="3 3"
                                    opacity=".35"
                                />
                                <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yViews ?? 0" r="4.5" class="shopee-admin-analytics__series--views" fill="var(--shopee-surface, #fff)" stroke-width="2.5" />
                                <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yClicks ?? 0" r="4.5" class="shopee-admin-analytics__series--clicks" fill="var(--shopee-surface, #fff)" stroke-width="2.5" />
                                <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yLinks ?? 0" r="4.5" class="shopee-admin-analytics__series--links" fill="var(--shopee-surface, #fff)" stroke-width="2.5" />
                            </g>

                            @foreach ($chart['points'] as $idx => $point)
                                <rect
                                    x="{{ $point['hitX'] }}"
                                    y="{{ $chart['plotTop'] }}"
                                    width="{{ $point['hitW'] }}"
                                    height="{{ $chart['plotBottom'] - $chart['plotTop'] }}"
                                    fill="transparent"
                                    style="cursor: pointer;"
                                    x-on:mouseenter="activeIdx = {{ $idx }}"
                                    x-on:click="activeIdx = {{ $idx }}"
                                >
                                    <title>{{ $point['label'] }} · Xem: {{ number_format($point['views'], 0, ',', '.') }} · Mở link: {{ number_format($point['clicks'], 0, ',', '.') }} · Tạo link: {{ number_format($point['links'], 0, ',', '.') }}</title>
                                </rect>
                            @endforeach
                        </svg>
                    </div>

                    <div class="admin-operations__chart-readout" aria-live="polite" style="margin-bottom: 0.4rem;">
                        <span x-show="activeIdx === null">Chạm, di chuột hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                        <template x-if="activeIdx !== null && points[activeIdx]">
                            <span style="display: inline-flex; flex-wrap: wrap; gap: 0.35rem 0.75rem; align-items: center;">
                                <strong x-text="points[activeIdx].label"></strong>
                                <span>Lượt xem: <strong x-text="fmt(points[activeIdx].views)"></strong></span>
                                <span>Mở link: <strong x-text="fmt(points[activeIdx].clicks)"></strong></span>
                                <span>Tạo link: <strong x-text="fmt(points[activeIdx].links)"></strong></span>
                                <span>Đăng ký: <strong x-text="fmt(points[activeIdx].registrations)"></strong></span>
                            </span>
                        </template>
                        <strong>Đỉnh ngày: {{ number_format($chart['peak'], 0, ',', '.') }}</strong>
                    </div>
                </div>

                <div class="shopee-admin-analytics__chart-caption">
                    <span>{{ $appliedFrom }}</span>
                    <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ">
                        <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--views"></span>Lượt xem</span>
                        <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--clicks"></span>Mở link</span>
                        <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--links"></span>Tạo link</span>
                    </div>
                    <span>{{ $appliedTo }}</span>
                </div>
            @endif

            <details
                class="shopee-admin-analytics__details"
                x-on:toggle="$nextTick(() => $el.querySelectorAll('[data-scroll-sync]').forEach((node) => node.dispatchEvent(new CustomEvent('admin-scroll-sync'))))"
            >
                <summary>Xem bảng số liệu theo ngày</summary>
                <div
                    class="shopee-admin-scroll-shell"
                    data-scroll-sync
                    x-data="{
                        canLeft: false,
                        canRight: false,
                        sync() {
                            const el = this.$refs.scroller;
                            if (!el) return;
                            this.canLeft = el.scrollLeft > 2;
                            this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 2;
                        },
                    }"
                    x-init="$nextTick(() => sync())"
                    x-on:resize.window.debounce.100ms="sync()"
                    x-on:admin-scroll-sync="sync()"
                    x-bind:data-scroll-left="canLeft ? 'true' : 'false'"
                    x-bind:data-scroll-right="canRight ? 'true' : 'false'"
                >
                    <p class="shopee-admin-scroll-cue" x-show="canLeft || canRight" x-cloak>
                        Cuộn ngang hoặc nhấn Tab rồi dùng phím mũi tên trái/phải để xem đủ các cột
                    </p>
                    <div
                        x-ref="scroller"
                        class="shopee-admin-analytics__table-wrap shopee-admin-scroll-table"
                        tabindex="0"
                        role="region"
                        aria-label="Bảng số liệu truy cập theo ngày — có thể cuộn ngang bằng phím mũi tên"
                        x-on:scroll.passive="sync()"
                        x-on:keydown.arrow-right.prevent="$refs.scroller.scrollBy({ left: 120, behavior: 'auto' })"
                        x-on:keydown.arrow-left.prevent="$refs.scroller.scrollBy({ left: -120, behavior: 'auto' })"
                        x-on:keydown.home.prevent="$refs.scroller.scrollLeft = 0"
                        x-on:keydown.end.prevent="$refs.scroller.scrollLeft = $refs.scroller.scrollWidth"
                    >
                        <table class="shopee-admin-analytics__table">
                            <thead>
                                <tr><th scope="col" class="admin-report-identity">Ngày</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th><th scope="col">Tạo link</th><th scope="col">Đăng ký</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($report['days'] as $date => $day)
                                    <tr><td class="admin-report-identity">{{ $date }}</td><td>{{ $day['views'] }}</td><td>{{ $day['clicks'] }}</td><td>{{ $day['links'] }}</td><td>{{ $day['registrations'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>
                    </div>
                @endif
                <div @if (! $readyToLoad) data-analytics-skeleton="initial" @else data-analytics-skeleton="updating" style="display: none" wire:loading.block.delay.short wire:target="{{ $rangeTargets }}" @endif>
                    <span class="fi-sr-only" role="status">Đang tải số liệu tăng trưởng.</span>
                    <div>
                        <div class="admin-shimmer admin-report-neutral-plot rounded-lg" aria-hidden="true"></div>
                        <div class="admin-operations__chart-readout" style="margin-bottom: 0.4rem;">
                            <span>Chạm, di chuột hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                            <strong>Đỉnh ngày: <span class="admin-shimmer inline-block h-3 align-middle" style="width: 2ch;" aria-hidden="true"></span></strong>
                        </div>
                    </div>
                    <div class="shopee-admin-analytics__chart-caption">
                        <span>{{ $appliedFrom }}</span>
                        <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ">
                            <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--views"></span>Lượt xem</span>
                            <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--clicks"></span>Mở link</span>
                            <span><span class="shopee-admin-analytics__legend-swatch shopee-admin-analytics__legend-swatch--links"></span>Tạo link</span>
                        </div>
                        <span>{{ $appliedTo }}</span>
                    </div>
                    <details class="shopee-admin-analytics__details" inert>
                        <summary tabindex="-1" aria-disabled="true">Xem bảng số liệu theo ngày</summary>
                    </details>
                </div>
            </div>
        </x-filament::section>

        <div class="shopee-admin-analytics__breakdown">
            <x-filament::section heading="Nhóm trang phổ biến">
                <div class="admin-report-data-swap" @if (! $readyToLoad) aria-busy="true" @else wire:loading.attr="aria-busy" wire:target="{{ $rangeTargets }}" @endif>
                    @if ($readyToLoad)
                        <div wire:loading.class.delay.short="admin-report-data-hidden" wire:loading.attr.delay.short="inert" wire:target="{{ $rangeTargets }}">
                            @forelse ($report['pages'] as $group => $count)
                                <div class="shopee-admin-analytics__breakdown-row"><span>{{ $labels[$group] ?? $group }}</span><strong>{{ number_format($count, 0, ',', '.') }}</strong></div>
                            @empty
                                <p class="shopee-admin-analytics__note">Chưa có lượt xem trong kỳ.</p>
                            @endforelse
                        </div>
                    @endif
                    <div @if ($readyToLoad) style="display: none" wire:loading.block.delay.short wire:target="{{ $rangeTargets }}" @endif aria-hidden="true">
                        @foreach (['w-40', 'w-32', 'w-36', 'w-28'] as $width)
                            <div class="shopee-admin-analytics__breakdown-row"><span class="admin-shimmer h-4 {{ $width }}"></span><span class="admin-shimmer h-4 w-14 shrink-0"></span></div>
                        @endforeach
                    </div>
                </div>
            </x-filament::section>
            <x-filament::section heading="Nguồn tạo link">
                @foreach (['web' => 'Website', 'tg' => 'Telegram'] as $key => $label)
                    <div class="shopee-admin-analytics__breakdown-row">
                        <span>{{ $label }}</span>
                        @if ($readyToLoad)
                            <strong class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ number_format($report['sources'][$key] ?? 0, 0, ',', '.') }}</span></strong>
                        @else
                            <span class="admin-shimmer h-4 w-14 shrink-0" aria-hidden="true"></span>
                        @endif
                    </div>
                @endforeach
                <p class="shopee-admin-analytics__note">
                    Tiền cộng ví là tổng ghi có trước truy thu, không phải lợi nhuận. Đối soát tài chính dùng <a href="{{ $dashboardUrl }}" wire:navigate class="alt-link">Tổng quan vận hành</a>.
                </p>
            </x-filament::section>
        </div>

        <x-filament::section heading="Lưu trữ theo tháng">
            <p class="shopee-admin-analytics__note">
                Tổng hợp theo tháng từ dữ liệu ngày còn giữ và kho lưu trữ tháng, không cộng trùng.
            </p>
            <div
                class="shopee-admin-scroll-shell"
                data-scroll-sync
                x-data="{
                    canLeft: false,
                    canRight: false,
                    sync() {
                        const el = this.$refs.scroller;
                        if (!el) return;
                        this.canLeft = el.scrollLeft > 2;
                        this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 2;
                    },
                }"
                x-init="$nextTick(() => sync())"
                x-on:resize.window.debounce.100ms="sync()"
                x-on:admin-scroll-sync="sync()"
                x-bind:data-scroll-left="canLeft ? 'true' : 'false'"
                x-bind:data-scroll-right="canRight ? 'true' : 'false'"
            >
                <p class="shopee-admin-scroll-cue" x-show="canLeft || canRight" x-cloak>
                    Cuộn ngang hoặc nhấn Tab rồi dùng phím mũi tên trái/phải để xem đủ các cột
                </p>
                <div
                    x-ref="scroller"
                    class="shopee-admin-analytics__table-wrap shopee-admin-scroll-table"
                    tabindex="0"
                    role="region"
                    aria-label="Bảng lưu trữ số liệu theo tháng — có thể cuộn ngang bằng phím mũi tên"
                    x-on:scroll.passive="sync()"
                    x-on:keydown.arrow-right.prevent="$refs.scroller.scrollBy({ left: 120, behavior: 'auto' })"
                    x-on:keydown.arrow-left.prevent="$refs.scroller.scrollBy({ left: -120, behavior: 'auto' })"
                    x-on:keydown.home.prevent="$refs.scroller.scrollLeft = 0"
                    x-on:keydown.end.prevent="$refs.scroller.scrollLeft = $refs.scroller.scrollWidth"
                >
                    <table class="shopee-admin-analytics__table">
                        <thead><tr><th scope="col" class="admin-report-identity">Tháng</th><th scope="col">Lượt xem</th><th scope="col">Mở link</th></tr></thead>
                        <tbody>
                            @if (! $readyToLoad)
                                @for ($row = 0; $row < 3; $row++)
                                    <tr aria-hidden="true"><td><span class="admin-shimmer inline-block h-4 w-24"></span></td><td><span class="admin-shimmer inline-block h-4 w-16"></span></td><td><span class="admin-shimmer inline-block h-4 w-16"></span></td></tr>
                                @endfor
                            @else
                            @forelse ($archive as $period => $rows)
                                <tr><td class="admin-report-identity">{{ $period }}</td><td>{{ $rows->firstWhere('metric', 'page_view')?->total ?? 0 }}</td><td>{{ $rows->firstWhere('metric', 'affiliate_click')?->total ?? 0 }}</td></tr>
                            @empty
                                <tr><td colspan="3">Chưa có dữ liệu lưu trữ.</td></tr>
                            @endforelse
                            @endif
                        </tbody>
                    </table>
                </div>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>

<x-filament-panels::page>
    @php
        $money = static fn (mixed $amount): string => \App\Filament\Support\AdminTable::money($amount);
    @endphp
    <div class="admin-operations">
        <section class="admin-queue" aria-labelledby="queue-title">
            <div class="admin-queue__head">
                <h2 id="queue-title">Cần xử lý</h2>
                <p>Số liệu hiện tại · bấm để mở danh sách đã lọc đúng hàng đợi</p>
            </div>
            <ul class="admin-queue__list">
                @foreach ($queue as $item)
                    <li data-tone="{{ $item['tone'] }}">
                        <a
                            class="admin-queue__item"
                            href="{{ $item['url'] }}"
                            wire:navigate
                            aria-label="{{ $item['label'] }}: {{ number_format($item['count'], 0, ',', '.') }} {{ $item['unit'] }}. {{ $item['detail'] }}"
                        >
                            <span class="admin-queue__count">
                                <strong>{{ number_format($item['count'], 0, ',', '.') }}</strong>
                                <span>{{ $item['unit'] }}</span>
                            </span>
                            <span class="admin-queue__body">
                                <strong>{{ $item['label'] }}</strong>
                                <small>{{ $item['detail'] }}</small>
                            </span>
                            <span class="admin-queue__go" aria-hidden="true">→</span>
                        </a>
                        @if (! empty($item['risk']))
                            <a class="admin-queue__risk" href="{{ $item['riskUrl'] }}" wire:navigate>
                                <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
                                <span>{{ $item['risk'] }}</span>
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($showMonetizationStrip)
            <section class="admin-queue admin-queue--secondary" aria-labelledby="growth-profit-title">
                <div class="admin-queue__head">
                    <h2 id="growth-profit-title">Kiểm duyệt Giới thiệu &amp; VIP</h2>
                    <a class="admin-operations__link" href="{{ $executiveProfitUrl }}" wire:navigate>Báo cáo P&amp;L chi tiết</a>
                </div>
                <ul class="admin-queue__list">
                    @foreach ($monetizationQueue as $item)
                        <li data-tone="{{ $item['tone'] }}">
                            <a
                                class="admin-queue__item"
                                href="{{ $item['url'] }}"
                                wire:navigate
                                aria-label="{{ $item['label'] }}: {{ number_format($item['count'], 0, ',', '.') }} {{ $item['unit'] }}. {{ $item['detail'] }}"
                            >
                                <span class="admin-queue__count">
                                    <strong>{{ number_format($item['count'], 0, ',', '.') }}</strong>
                                    <span>{{ $item['unit'] }}</span>
                                </span>
                                <span class="admin-queue__body">
                                    <strong>{{ $item['label'] }}</strong>
                                    <small>{{ $item['detail'] }}</small>
                                </span>
                                <span class="admin-queue__go" aria-hidden="true">→</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="admin-operations__money" aria-labelledby="money-title">
            <div class="admin-operations__section-head">
                <h2 id="money-title">Dòng tiền</h2>
                <p>Số dư và giá trị đang chờ, cập nhật tự động.</p>
            </div>
            <div aria-label="Trạng thái tài chính hiện tại">
                {{ $this->content }}
            </div>
        </section>

        <section
            class="admin-operations__card admin-loading-shell"
            aria-labelledby="credited-title"
            wire:loading.attr="aria-busy"
            wire:target="days,setDays"
            x-data="{ activeBar: '', activeIndex: 0, labels: @js(collect($series)->map(fn ($day) => $day['date'].' · '.$money($day['amount']))->values()->all()) }"
        >
            <div class="admin-operations__head">
                <div wire:loading.class="admin-loading-dim" wire:target="days,setDays">
                    <h2 id="credited-title">Tiền hoàn đã cộng ví</h2>
                    <strong class="admin-operations__amount">{{ $money($credited) }}</strong>
                </div>
                <label class="admin-operations__range">
                    <span>Khoảng thời gian</span>
                    <select
                        wire:model.live="days"
                        wire:loading.attr="disabled"
                        wire:target="days,setDays"
                    >
                        <option value="7">7 ngày</option>
                        <option value="14">14 ngày</option>
                        <option value="30">30 ngày</option>
                        <option value="90">90 ngày</option>
                    </select>
                </label>
            </div>

            <div wire:loading.class="admin-loading-dim" wire:target="days,setDays">
                @if ($credited === 0)
                    <div
                        class="admin-operations__chart admin-operations__chart--empty"
                        role="list"
                        aria-label="Tiền hoàn theo ngày"
                    >
                        <p class="admin-operations__empty" style="text-align: center; padding: 0; margin: 0;">
                            Chưa có tiền hoàn được cộng vào ví khả dụng trong {{ $range }} ngày gần nhất.
                        </p>
                        <div class="admin-empty-state__actions">
                            @if ($range !== '90')
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    :loading-indicator="false"
                                    wire:click="setDays('90')"
                                    wire:loading.attr="disabled"
                                    wire:target="days,setDays"
                                >
                                    <span class="admin-btn-inline">
                                        <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="setDays" aria-hidden="true"></span>
                                        <span class="admin-btn-inline__label">Xem 90 ngày</span>
                                    </span>
                                </x-filament::button>
                            @endif
                            <x-filament::button
                                tag="a"
                                size="xs"
                                color="primary"
                                :href="$importUrl"
                                wire:navigate
                            >
                                Import báo cáo Shopee
                            </x-filament::button>
                        </div>
                    </div>
                @else
                    <div
                        class="admin-operations__chart"
                        role="list"
                        tabindex="0"
                        aria-label="Tiền hoàn theo ngày. Dùng phím mũi tên trái, phải, Home hoặc End để xem từng ngày."
                        x-on:keydown.arrow-right.prevent="activeIndex = Math.min(labels.length - 1, activeIndex + 1); activeBar = labels[activeIndex]"
                        x-on:keydown.arrow-left.prevent="activeIndex = Math.max(0, activeIndex - 1); activeBar = labels[activeIndex]"
                        x-on:keydown.arrow-down.prevent="activeBar = activeBar || labels[activeIndex]"
                        x-on:keydown.home.prevent="activeIndex = 0; activeBar = labels[0]"
                        x-on:keydown.end.prevent="activeIndex = labels.length - 1; activeBar = labels[activeIndex]"
                    >
                        @foreach ($series as $day)
                            @php
                                $height = (int) round($day['amount'] / $maxAmount * 100);
                                $label = $day['date'].' · '.$money($day['amount']);
                            @endphp
                            <div
                                role="listitem"
                                class="admin-operations__bar-slot"
                                title="{{ $label }}"
                                x-on:mouseenter="activeBar = @js($label); activeIndex = {{ $loop->index }}"
                                x-on:click="activeBar = @js($label); activeIndex = {{ $loop->index }}"
                            >
                                <span class="admin-operations__bar" style="--amount: {{ $height }}%"></span>
                                <span class="fi-sr-only">{{ $day['date'] }} {{ $money($day['amount']) }}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="admin-operations__chart-readout" aria-live="polite">
                        <span x-text="activeBar || 'Chạm hoặc di chuột vào cột để xem chi tiết từng ngày'"></span>
                        <strong>Đỉnh ngày: {{ $money($maxAmount) }}</strong>
                    </div>
                @endif

                <div class="admin-operations__dates" aria-hidden="true"><span>{{ $series[0]['date'] }}</span><span>{{ end($series)['date'] }}</span></div>
                <div class="admin-operations__mini">
                    <a href="{{ $linksUrl }}" wire:navigate><span>Link đã đổi</span><strong>{{ number_format($linkCount, 0, ',', '.') }}</strong></a>
                    <a href="{{ $executiveProfitUrl }}" wire:navigate>
                        <span>Lợi nhuận ròng ({{ $range }} ngày · biên {{ number_format($executiveNetMargin, 1, ',', '.') }}%)</span>
                        <strong style="color: {{ ($executiveNetProfit < 0 || $executiveMarginAlert) ? 'var(--shopee-error-ink)' : 'var(--shopee-success-ink)' }};">{{ $money($executiveNetProfit) }}</strong>
                    </a>
                </div>
            </div>

            <div
                class="admin-loading-overlay"
                wire:loading.flex.delay.default
                wire:target="days,setDays"
                aria-hidden="true"
            >
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; width: 100%;">
                    <div style="display: grid; gap: 0.45rem; flex: 1;">
                        <div class="admin-skeleton-line admin-skeleton-line--sm admin-shimmer" style="width: 9rem;"></div>
                        <div class="admin-skeleton-line admin-skeleton-line--xl admin-shimmer" style="width: 12rem;"></div>
                    </div>
                    <div class="admin-skeleton-line admin-skeleton-line--lg admin-shimmer" style="width: 6.25rem;"></div>
                </div>
                <div
                    style="display: flex; align-items: flex-end; gap: 0.35rem; height: 9rem; width: 100%; margin-top: 1rem; padding-top: 0.5rem;"
                >
                    @foreach ([34, 58, 42, 76, 62, 88, 48, 70, 52, 92, 64, 44] as $barHeight)
                        <div class="admin-shimmer" style="flex: 1 1 0; height: {{ $barHeight }}%; border-radius: 3px 3px 0 0;"></div>
                    @endforeach
                </div>
                <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; width: 100%; margin-top: 1rem;">
                    <div class="admin-skeleton-block admin-shimmer" style="height: 2.85rem;"></div>
                    <div class="admin-skeleton-block admin-shimmer" style="height: 2.85rem;"></div>
                </div>
            </div>
        </section>

        <section class="admin-operations__card" aria-labelledby="services-title">
            <h2 id="services-title">Tích hợp &amp; đối soát</h2>
            <div class="admin-operations__services">
                <a href="{{ $telegramUrl }}" wire:navigate>
                    <x-filament::icon icon="heroicon-o-paper-airplane" />
                    <span><strong>Bot Telegram</strong><small>{{ $telegramReady ? 'Đã cấu hình bot' : 'Chưa cấu hình bot' }}</small></span>
                </a>
                <a href="{{ $shopeeUrl }}" wire:navigate>
                    <x-filament::icon icon="heroicon-o-shopping-bag" />
                    <span><strong>API Shopee &amp; AddLiveTag</strong><small>{{ $shopeeApiReady ? 'Đang kết nối dữ liệu' : 'Chưa cấu hình API Key' }}</small></span>
                </a>
                <a href="{{ $importUrl }}" wire:navigate>
                    <x-filament::icon icon="heroicon-o-arrow-path" />
                    <span><strong>Đồng bộ &amp; Import đơn</strong><small>{{ $lastImport ? 'Báo cáo gần nhất '.$lastImport->format('H:i · d/m') : 'Chưa có báo cáo nhập' }}</small></span>
                </a>
            </div>
        </section>
    </div>
</x-filament-panels::page>

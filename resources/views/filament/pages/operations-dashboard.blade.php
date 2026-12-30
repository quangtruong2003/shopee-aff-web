<x-filament-panels::page>
    <div class="admin-operations">
        <section aria-label="Trạng thái tài chính hiện tại">
            {{ $this->content }}
        </section>

        <div class="admin-operations__grid">
            <section
                class="admin-operations__card admin-loading-shell"
                aria-labelledby="credited-title"
                wire:loading.attr="aria-busy"
                wire:target="days,setDays"
                x-data="{ activeBar: '', activeIndex: 0, labels: @js(collect($series)->map(fn ($day) => $day['date'].' · '.number_format($day['amount'], 0, ',', '.').' ₫')->values()->all()) }"
            >
                <div class="admin-operations__head">
                    <div wire:loading.class="admin-loading-dim" wire:target="days,setDays">
                        <h2 id="credited-title">Tiền hoàn đã cộng ví</h2>
                        <strong class="admin-operations__amount">{{ number_format($credited, 0, ',', '.') }} ₫</strong>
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
                                    $label = $day['date'].' · '.number_format($day['amount'], 0, ',', '.').' ₫';
                                @endphp
                                <div
                                    role="listitem"
                                    class="admin-operations__bar-slot"
                                    title="{{ $label }}"
                                    x-on:mouseenter="activeBar = @js($label); activeIndex = {{ $loop->index }}"
                                    x-on:click="activeBar = @js($label); activeIndex = {{ $loop->index }}"
                                >
                                    <span class="admin-operations__bar" style="--amount: {{ $height }}%"></span>
                                    <span class="fi-sr-only">{{ $day['date'] }} {{ number_format($day['amount'], 0, ',', '.') }} đồng</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="admin-operations__chart-readout" aria-live="polite">
                            <span x-text="activeBar || 'Chạm hoặc di chuột vào cột để xem chi tiết từng ngày'"></span>
                            <strong>Đỉnh ngày: {{ number_format($maxAmount, 0, ',', '.') }} ₫</strong>
                        </div>
                    @endif

                    <div class="admin-operations__dates" aria-hidden="true"><span>{{ $series[0]['date'] }}</span><span>{{ end($series)['date'] }}</span></div>
                    <div class="admin-operations__mini">
                        <a href="{{ $linksUrl }}" wire:navigate><span>Link đã đổi</span><strong>{{ number_format($linkCount, 0, ',', '.') }}</strong></a>
                        <a href="{{ $executiveProfitUrl }}" wire:navigate>
                            <span>Lợi nhuận ròng ({{ $range }} ngày · biên {{ number_format($executiveNetMargin, 1, ',', '.') }}%)</span>
                            <strong style="color: {{ ($executiveNetProfit < 0 || $executiveMarginAlert) ? 'var(--shopee-error-ink)' : 'var(--shopee-success-ink)' }};">{{ number_format($executiveNetProfit, 0, ',', '.') }} ₫</strong>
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

            <section class="admin-operations__card" aria-labelledby="pending-title">
                <div class="admin-operations__head">
                    <h2 id="pending-title">Cần xử lý</h2>
                    <a class="admin-operations__link" href="{{ $pendingUrl }}" wire:navigate>Tất cả lệnh chờ</a>
                </div>
                <ul class="admin-operations__queue">
                    @forelse ($withdrawals as $withdrawal)
                        <li>
                            <a href="{{ $withdrawalUrls[$withdrawal->id] }}" wire:navigate>
                                <span><strong>{{ $withdrawal->transfer_code }}</strong><small>{{ $withdrawal->created_at->format('H:i · d/m') }}</small></span>
                                <strong>{{ number_format($withdrawal->net_amount_vnd, 0, ',', '.') }} ₫</strong>
                            </a>
                        </li>
                    @empty
                        <li class="admin-operations__empty">Không có lệnh rút chờ xử lý.</li>
                    @endforelse
                </ul>
                <a class="admin-operations__followup" href="{{ $readyOrdersUrl }}" wire:navigate>
                    <span>Đơn chờ chốt kỳ</span><strong>{{ number_format($readyOrdersCount, 0, ',', '.') }} đơn</strong>
                </a>
                <a class="admin-operations__followup" href="{{ $clawbackUrl }}" wire:navigate>
                    <span>Cảnh báo Clawback (truy thu)</span><strong>{{ number_format($clawbacks, 0, ',', '.') }} đơn</strong>
                </a>
                <a class="admin-operations__followup" href="{{ $privacyUrl }}" wire:navigate>
                    <span>Yêu cầu dữ liệu &amp; khiếu nại mở</span><strong>{{ number_format($openPrivacyCount, 0, ',', '.') }} yêu cầu</strong>
                </a>
            </section>
        </div>

        @if ($showMonetizationStrip)
            <section class="admin-operations__card" aria-labelledby="growth-profit-title">
                <div class="admin-operations__head">
                    <h2 id="growth-profit-title">Kiểm duyệt Giới thiệu &amp; VIP ({{ $range }} ngày)</h2>
                    <a class="admin-operations__link" href="{{ $executiveProfitUrl }}" wire:navigate>Báo cáo P&amp;L chi tiết</a>
                </div>
                <div class="admin-operations__services">
                    <a href="{{ $executiveProfitUrl }}" wire:navigate>
                        <x-filament::icon icon="heroicon-o-chart-bar-square" />
                        <span>
                            <strong style="color: {{ ($executiveNetProfit < 0 || $executiveMarginAlert) ? 'var(--shopee-error-ink)' : 'var(--shopee-success-ink)' }};">
                                {{ number_format($executiveNetProfit, 0, ',', '.') }} ₫
                            </strong>
                            <small>
                                Lợi nhuận ròng · Biên {{ number_format($executiveNetMargin, 1, ',', '.') }}%{{ $executiveMarginAlert ? ' · Cảnh báo thấp' : '' }}
                            </small>
                        </span>
                    </a>
                    @if ($referralEnabled || $flaggedReferralsCount > 0)
                        <a href="{{ $flaggedReferralsUrl }}" wire:navigate>
                            <x-filament::icon icon="heroicon-o-shield-exclamation" />
                            <span>
                                <strong @if ($flaggedReferralsCount > 0) style="color: var(--shopee-warning-ink);" @endif>
                                    {{ number_format($flaggedReferralsCount, 0, ',', '.') }} hồ sơ giới thiệu
                                </strong>
                                <small>{{ $flaggedReferralsCount > 0 ? 'Đang gắn cờ chờ kiểm duyệt gian lận' : 'Không có hồ sơ giới thiệu nghi ngờ' }}</small>
                            </span>
                        </a>
                    @endif
                    @if ($vipEnabled || $pendingVipCount > 0)
                        <a href="{{ $pendingVipUrl }}" wire:navigate>
                            <x-filament::icon icon="heroicon-o-star" />
                            <span>
                                <strong @if ($pendingVipCount > 0) style="color: var(--shopee-info-ink);" @endif>
                                    {{ number_format($pendingVipCount, 0, ',', '.') }} đơn VIP VietQR
                                </strong>
                                <small>{{ $pendingVipCount > 0 ? 'Đang chờ đối soát chuyển khoản' : 'Không có đơn VIP chờ xác nhận' }}</small>
                            </span>
                        </a>
                    @endif
                </div>
            </section>
        @endif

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

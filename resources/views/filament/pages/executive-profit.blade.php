<x-filament-panels::page>
    @php
        $rangeTargets = 'preset,applyRange,resetRange,fromDate,toDate,activePreset';
        $errorMessage = $loadError ?? $rangeError ?? ($errors->first('fromDate') ?: $errors->first('toDate'));
        $hasMarginBase = $pnl['gross_platform_revenue_vnd'] > 0;
        $fmtVnd = static fn (int $amount): string => number_format($amount, 0, ',', '.').' ₫';

        $totalLiabilityVnd = (int) ($liability['pending_balance_vnd'] ?? 0)
            + (int) ($liability['available_balance_vnd'] ?? 0)
            + (int) ($liability['pending_withdrawals_vnd'] ?? 0)
            + (int) ($liability['referral_holding_vnd'] ?? 0);

        $promoSpent = (int) ($liability['promo_daily_spent_vnd'] ?? 0);
        $promoCap = (int) ($liability['promo_daily_cap_vnd'] ?? 0);
        $promoPct = $promoCap > 0 ? min(100, (int) round(($promoSpent * 100) / $promoCap)) : 0;

        $missionsSpent = (int) ($liability['missions_daily_spent_vnd'] ?? 0);
        $missionsCap = (int) ($liability['missions_daily_cap_vnd'] ?? 0);

        $coreSteps = $coreFunnelSteps ?? [];
        $referralSteps = $referralFunnelSteps ?? [];
        $legacyFunnelSteps = $funnel['steps'] ?? [];

        $corePeak = max(1, ...array_map(static fn (array $step): int => (int) ($step['count'] ?? 0), $coreSteps ?: [['count' => 0]]));
        $referralPeak = max(1, ...array_map(static fn (array $step): int => (int) ($step['count'] ?? 0), $referralSteps ?: [['count' => 0]]));
        $legacyPeak = max(1, ...array_map(static fn (array $step): int => (int) ($step['count'] ?? 0), $legacyFunnelSteps ?: [['count' => 0]]));
    @endphp

    <div class="shopee-admin-analytics" data-profit-report>
        {{-- Margin Health / Alert Banner --}}
        @if ($pnl['margin_alert'])
            <div class="shopee-admin-settings__status shopee-admin-settings__status--error" role="alert">
                <div class="shopee-admin-settings__status-header">
                    <strong>Cảnh báo biên lợi nhuận ròng thấp ({{ number_format($pnl['net_margin_percent'], 1, ',', '.') }}%)</strong>
                    <span class="shopee-admin-settings__time">Ngưỡng cảnh báo &lt; {{ $pnl['alert_threshold_percent'] }}% · Mục tiêu &ge; {{ $pnl['min_margin_target_percent'] }}%</span>
                </div>
                <div>
                    Biên lợi nhuận thực tế đang dưới vùng an toàn. Hãy rà soát trần Boost, mã khuyến mãi hoặc điều chỉnh tỷ lệ tại
                    <a href="{{ $marginSettingsUrl }}" wire:navigate class="alt-link">Biên LN &amp; Ngân sách →</a>
                </div>
            </div>
        @elseif ($pnl['gross_platform_revenue_vnd'] > 0)
            <div class="shopee-admin-settings__status shopee-admin-settings__status--success" role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>Biên lợi nhuận ròng khỏe mạnh: {{ number_format($pnl['net_margin_percent'], 1, ',', '.') }}%</strong>
                    <span class="shopee-admin-settings__time">Mục tiêu &ge; {{ $pnl['min_margin_target_percent'] }}% · Cảnh báo &lt; {{ $pnl['alert_threshold_percent'] }}%</span>
                </div>
                <div>
                    Doanh thu gộp {{ $fmtVnd($pnl['gross_platform_revenue_vnd']) }} · Lợi nhuận ròng {{ $fmtVnd($pnl['net_platform_profit_vnd']) }}.
                    <a href="{{ $marginSettingsUrl }}" wire:navigate class="alt-link">Quản trị ngưỡng biên lợi nhuận →</a>
                </div>
            </div>
        @else
            <div class="shopee-admin-settings__status shopee-admin-settings__status--neutral" role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>Chưa ghi nhận doanh thu trong kỳ {{ $appliedFrom }} → {{ $appliedTo }}</strong>
                    <span class="shopee-admin-settings__time">Biên LN tối thiểu đang đặt: {{ $pnl['min_margin_target_percent'] }}%</span>
                </div>
                <div>
                    Dữ liệu P&amp;L sẽ tự động cập nhật khi có đơn Shopee, giao dịch VIP VietQR hoặc phí rút tiền trong khoảng thời gian đã chọn.
                </div>
            </div>
        @endif

        @if ($loadError)
            @include('filament.pages.partials.report-range-error', [
                'loadErrorTitle' => 'Không thể tải báo cáo lợi nhuận',
                'resetLabel' => 'Đặt lại 30 ngày',
            ])
        @endif

        <div class="admin-report-range-context">
            <p class="shopee-admin-analytics__note" aria-live="polite">
                UTC+7 (Việt Nam) · {{ $appliedFrom }} → {{ $appliedTo }} ({{ $report['range']['days'] ?? 0 }} ngày) · VNĐ.
                <span class="fi-sr-only" style="display: none" wire:loading.delay.short wire:target="{{ $rangeTargets }}" role="status" data-profit-range-pending>Đang cập nhật — các cảnh báo và bảng đối soát hiện tại thuộc kỳ đang hiển thị.</span>
            </p>
            <a href="#profit-range" class="alt-link admin-report-range-jump">Đổi kỳ</a>
        </div>

        {{-- 6 Executive P&L KPI Cards --}}
        <div
            class="admin-profit-summary"
            wire:loading.attr="aria-busy"
            wire:target="{{ $rangeTargets }}"
        >
            <div
                class="shopee-admin-analytics__metrics admin-profit-kpis"
            >
                {{-- Card 4: Net Profit & Net Margin % --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">Lợi nhuận Ròng &amp; % Biên LN</p>
                    <p class="shopee-admin-analytics__metric-value {{ ($pnl['net_platform_profit_vnd'] < 0 || $pnl['margin_alert']) ? 'admin-profit-tone--error' : ($hasMarginBase ? 'admin-profit-tone--success' : '') }}">
                        <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['net_platform_profit_vnd']) }}</span></span>
                    </p>
                    <p class="shopee-admin-analytics__metric-previous">
                        <span @class(['admin-profit-pill', 'admin-profit-pill--error' => $hasMarginBase && $pnl['margin_alert'], 'admin-profit-pill--success' => $hasMarginBase && ! $pnl['margin_alert']])>
                            <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $hasMarginBase ? 'Biên LN: '.number_format($pnl['net_margin_percent'], 1, ',', '.').'%' : 'Chưa có doanh thu để tính biên' }}</span></span>
                        </span>
                        <span style="margin-left: 0.35rem;">Mục tiêu &ge; {{ $pnl['min_margin_target_percent'] }}%</span>
                    </p>
                </x-filament::section>

                {{-- Card 2: Gross Platform Revenue --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">Doanh thu gộp nền tảng</p>
                    <p class="shopee-admin-analytics__metric-value admin-profit-tone--info"><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['gross_platform_revenue_vnd']) }}</span></span></p>
                    <p class="shopee-admin-analytics__metric-previous">
                        Shopee <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['shopee_net_commission_vnd']) }}</span></span> (Khách lẻ 100%: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['guest_100pct_commission_vnd']) }}</span></span>) · VIP: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['cash_vip_revenue_vnd']) }}</span></span> · Phí rút: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['withdrawal_fee_revenue_vnd']) }}</span></span>
                    </p>
                </x-filament::section>

                {{-- Card 3: Total Incentive Cost --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">Tổng chi phí Hoa hồng &amp; KM</p>
                    <p class="shopee-admin-analytics__metric-value admin-profit-tone--error"><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['total_incentive_cost_vnd']) }}</span></span></p>
                    <p class="shopee-admin-analytics__metric-previous">
                        Hoàn gốc <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['buyer_base_cashback_vnd']) }}</span></span> · Boost <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['buyer_boost_cost_vnd']) }}</span></span> · Giới thiệu <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['referral_commission_cost_vnd']) }}</span></span> · KM/NV <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['promo_mission_bonus_cost_vnd']) }}</span></span>
                    </p>
                </x-filament::section>

                {{-- Card 1: GMV Shopee --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">GMV Shopee ghi nhận</p>
                    <p class="shopee-admin-analytics__metric-value"><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['shopee_gmv_vnd']) }}</span></span></p>
                    <p class="shopee-admin-analytics__metric-previous">
                        HH ròng Shopee: <strong><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($pnl['shopee_net_commission_vnd']) }}</span></span></strong>
                    </p>
                </x-filament::section>

                {{-- Card 5: Total Liability & Holds --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">Tổng dư nợ &amp; Tạm giữ hiện hành</p>
                    <p class="shopee-admin-analytics__metric-value"><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($totalLiabilityVnd) }}</span></span></p>
                    <p class="shopee-admin-analytics__metric-previous">
                        Chờ duyệt: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($liability['pending_balance_vnd']) }}</span></span> · Khả dụng: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($liability['available_balance_vnd']) }}</span></span> · Rút chờ: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($liability['pending_withdrawals_vnd']) }}</span></span> · Hold GT: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($liability['referral_holding_vnd']) }}</span></span>
                    </p>
                </x-filament::section>

                {{-- Card 6: Today's Promo Budget Utilization --}}
                <x-filament::section class="shopee-admin-analytics__metric">
                    <p class="shopee-admin-analytics__metric-label">Ngân sách KM hôm nay đã dùng</p>
                    <p class="shopee-admin-analytics__metric-value">
                        <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($promoSpent) }}</span></span>
                        <span style="font-size: 0.85rem; font-weight: 500; color: var(--shopee-muted);">/ <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($promoCap) }}</span></span></span>
                    </p>
                    <div
                        class="admin-profit-bar-track"
                        style="margin: 0.35rem 0;"
                        aria-label="Tỷ lệ sử dụng ngân sách khuyến mãi hôm nay {{ $promoPct }}%"
                    >
                        <div wire:loading.class.delay.short="admin-report-data-hidden" wire:target="{{ $rangeTargets }}" class="admin-profit-bar-fill {{ $promoPct >= 85 ? 'admin-profit-bar-fill--error' : 'admin-profit-bar-fill--success' }}" style="width: {{ $promoPct }}%;"></div>
                    </div>
                    <p class="shopee-admin-analytics__metric-previous">
                        Quỹ NV/ĐD hôm nay: <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($missionsSpent) }}</span></span> / <span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ $fmtVnd($missionsCap) }}</span></span> · VIP đang chạy: <strong><span class="admin-report-value" wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}"><span>{{ number_format($liability['vip_active_count'], 0, ',', '.') }}</span></span></strong>
                    </p>
                </x-filament::section>
            </div>
        </div>

        {{-- Date Range & Export Bar --}}
        <x-filament::section id="profit-range" tabindex="-1" class="admin-report-range-anchor" heading="Kỳ báo cáo & Xuất dữ liệu">
            <form wire:submit="applyRange" class="shopee-admin-analytics__range-form">
                <div class="shopee-admin-analytics__presets" role="group" aria-label="Khoảng thời gian báo cáo lợi nhuận">
                    @foreach ($presets as $presetKey => $presetLabel)
                        <x-filament::button
                            type="button"
                            :color="$activePreset === $presetKey ? 'primary' : 'gray'"
                            :aria-pressed="$activePreset === $presetKey ? 'true' : 'false'"
                            :loading-indicator="false"
                            wire:click="preset('{{ $presetKey }}')"
                            wire:loading.attr="disabled"
                            wire:target="{{ $rangeTargets }}"
                        >
                            <span class="admin-btn-inline">
                                <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="preset('{{ $presetKey }}')" aria-hidden="true"></span>
                                <span class="admin-btn-inline__label">{{ $presetLabel }}</span>
                            </span>
                        </x-filament::button>
                    @endforeach
                </div>

                <div class="shopee-admin-analytics__range-fields">
                    <label class="grid gap-1 text-sm">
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
                    <label class="grid gap-1 text-sm">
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
                        icon="heroicon-o-arrow-down-tray"
                        :loading-indicator="false"
                        wire:click="export"
                        wire:loading.attr="disabled"
                        wire:target="export"
                    >
                        <span class="admin-btn-inline">
                            <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="export" aria-hidden="true"></span>
                            <span class="admin-btn-inline__label">Xuất CSV P&amp;L</span>
                        </span>
                    </x-filament::button>
                </div>

                @if ($errorMessage && ! $loadError)
                    @include('filament.pages.partials.report-range-error', [
                        'loadErrorTitle' => 'Không thể tải báo cáo lợi nhuận',
                        'resetLabel' => 'Đặt lại 30 ngày',
                    ])
                @endif
            </form>
        </x-filament::section>

        {{-- Interactive Daily P&L SVG Chart --}}
        <x-filament::section heading="Xu hướng tài chính theo ngày">
            <div
                class="admin-report-data-swap"
                wire:loading.attr="aria-busy"
                wire:target="{{ $rangeTargets }}"
            >
                <div wire:loading.class.delay.short="admin-report-data-hidden" wire:loading.attr.delay.short="inert" wire:target="{{ $rangeTargets }}">
                    @if (! $hasChartActivity)
                        <div class="admin-empty-state">
                            <div class="admin-empty-state__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-chart-bar-square" />
                            </div>
                            <p class="admin-empty-state__title">Chưa có biến động doanh thu hoặc chi phí trong kỳ này</p>
                            <p class="admin-empty-state__desc">
                                Từ {{ $appliedFrom }} đến {{ $appliedTo }} chưa ghi nhận giao dịch phát sinh doanh thu hay chi phí hoàn tiền. Hãy thử mở rộng sang 30 ngày hoặc 90 ngày.
                            </p>
                            <div class="admin-empty-state__actions">
                                @if ($activePreset !== '90d')
                                    <x-filament::button
                                        type="button"
                                        size="sm"
                                        color="primary"
                                        wire:click="preset('90d')"
                                        wire:loading.attr="disabled"
                                        wire:target="{{ $rangeTargets }}"
                                    >
                                        Xem 90 ngày gần nhất
                                    </x-filament::button>
                                @endif
                            </div>
                        </div>
                    @else
                        <div
                            wire:key="profit-chart-{{ $appliedFrom }}-{{ $appliedTo }}-{{ $chart['maxVal'] }}-{{ $chart['minVal'] }}"
                            x-data="{
                                activeIdx: null,
                                points: @js($chart['points']),
                                fmtVnd(n) { return Number(n || 0).toLocaleString('vi-VN') + ' ₫'; },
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
                            aria-label="Biểu đồ doanh thu, chi phí và lợi nhuận ròng theo ngày. Dùng phím mũi tên trái phải để xem từng ngày."
                            x-on:keydown.arrow-right.prevent="step(1)"
                            x-on:keydown.arrow-left.prevent="step(-1)"
                            x-on:keydown.home.prevent="activeIdx = points.length ? 0 : null"
                            x-on:keydown.end.prevent="activeIdx = points.length ? points.length - 1 : null"
                            x-on:keydown.escape="activeIdx = null"
                            x-on:mouseleave="activeIdx = null"
                        >
                            <div class="admin-report-plot">
                                @include('filament.pages.partials.report-chart-axis', ['ticks' => $chart['ticks'], 'canvasHeight' => 218])
                                <svg
                                    class="shopee-admin-analytics__chart"
                                    viewBox="0 0 680 218"
                                    preserveAspectRatio="none"
                                    role="img"
                                    aria-label="Biểu đồ Doanh thu gộp, Chi phí ưu đãi và Lợi nhuận ròng theo ngày"
                                >
                                    {{-- Horizontal Grid Lines & Y-Axis Ticks --}}
                                    @foreach ($chart['ticks'] as $tick)
                                        <path d="M{{ $chart['plotLeft'] }} {{ $tick['y'] }} H{{ $chart['plotRight'] }}" stroke="currentColor" opacity=".12" />
                                        <text class="admin-report-plot__svg-tick" x="{{ $chart['plotLeft'] - 8 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end" fill="currentColor" opacity=".7" font-size="11.5">{{ $tick['label'] }}</text>
                                    @endforeach

                                    {{-- Zero Baseline --}}
                                    <path d="M{{ $chart['plotLeft'] }} {{ $chart['yZero'] }} H{{ $chart['plotRight'] }}" stroke="currentColor" stroke-dasharray="4 3" opacity=".32" />

                                    @if (count($chart['points']) > 1)
                                        <polyline
                                            fill="none"
                                            stroke="var(--shopee-info-ink)"
                                            stroke-width="2.25"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            points="{{ $chart['polylines']['revenue'] }}"
                                        />
                                        <polyline
                                            fill="none"
                                            stroke="var(--shopee-error-ink)"
                                            stroke-width="2.25"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            points="{{ $chart['polylines']['cost'] }}"
                                        />
                                        <polyline
                                            fill="none"
                                            stroke="var(--shopee-success-ink)"
                                            stroke-width="2.75"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            points="{{ $chart['polylines']['profit'] }}"
                                        />
                                    @else
                                        @php
                                            $only = $chart['points'][0];
                                        @endphp
                                        <circle cx="{{ $only['x'] }}" cy="{{ $only['yRevenue'] }}" r="5" fill="var(--shopee-info-ink)" />
                                        <circle cx="{{ $only['x'] }}" cy="{{ $only['yCost'] }}" r="5" fill="var(--shopee-error-ink)" />
                                        <circle cx="{{ $only['x'] }}" cy="{{ $only['yProfit'] }}" r="5.5" fill="var(--shopee-success-ink)" />
                                    @endif

                                    {{-- Interactive Hover Marker --}}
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
                                        <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yRevenue ?? 0" r="4.5" stroke="var(--shopee-info-ink)" fill="var(--shopee-surface)" stroke-width="2.5" />
                                        <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yCost ?? 0" r="4.5" stroke="var(--shopee-error-ink)" fill="var(--shopee-surface)" stroke-width="2.5" />
                                        <circle :cx="points[activeIdx]?.x ?? 0" :cy="points[activeIdx]?.yProfit ?? 0" r="5" stroke="var(--shopee-success-ink)" fill="var(--shopee-surface)" stroke-width="2.5" />
                                    </g>

                                    {{-- Hit Regions --}}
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
                                            <title>{{ $point['label'] }} · Doanh thu: {{ $fmtVnd($point['revenue_vnd']) }} · Chi phí: {{ $fmtVnd($point['cost_vnd']) }} · Lợi nhuận ròng: {{ $fmtVnd($point['net_profit_vnd']) }}</title>
                                        </rect>
                                    @endforeach
                                </svg>
                            </div>

                            <div class="admin-operations__chart-readout" aria-live="polite" style="margin-bottom: 0.45rem;">
                                <span x-show="activeIdx === null">Di chuột, chạm hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                                <template x-if="activeIdx !== null && points[activeIdx]">
                                    <span style="display: inline-flex; flex-wrap: wrap; gap: 0.35rem 0.85rem; align-items: center;">
                                        <strong x-text="points[activeIdx].label"></strong>
                                        <span>Doanh thu gộp: <strong style="color: var(--shopee-info-ink);" x-text="fmtVnd(points[activeIdx].revenue_vnd)"></strong></span>
                                        <span>Chi phí ưu đãi: <strong style="color: var(--shopee-error-ink);" x-text="fmtVnd(points[activeIdx].cost_vnd)"></strong></span>
                                        <span>Lợi nhuận ròng: <strong style="color: var(--shopee-success-ink);" x-text="fmtVnd(points[activeIdx].net_profit_vnd)"></strong></span>
                                        <span>GMV: <strong x-text="fmtVnd(points[activeIdx].gmv_vnd)"></strong></span>
                                    </span>
                                </template>
                                <strong>Đỉnh ngày: {{ $fmtVnd($chart['maxVal']) }}</strong>
                            </div>
                        </div>

                        <div class="shopee-admin-analytics__chart-caption">
                            <span>{{ $appliedFrom }}</span>
                            <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ lợi nhuận">
                                <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-info-ink);"></span>Doanh thu gộp</span>
                                <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-error-ink);"></span>Chi phí ưu đãi</span>
                                <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-success-ink);"></span>Lợi nhuận ròng</span>
                            </div>
                            <span>{{ $appliedTo }}</span>
                        </div>
                    @endif

                    <details
                        class="shopee-admin-analytics__details"
                        x-on:toggle="$nextTick(() => $el.querySelectorAll('[data-scroll-sync]').forEach((node) => node.dispatchEvent(new CustomEvent('admin-scroll-sync'))))"
                    >
                        <summary>Xem bảng P&amp;L chi tiết theo ngày</summary>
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
                                aria-label="Bảng P&amp;L chi tiết theo ngày — có thể cuộn ngang bằng phím mũi tên"
                                x-on:scroll.passive="sync()"
                                x-on:keydown.arrow-right.prevent="$refs.scroller.scrollBy({ left: 120, behavior: 'auto' })"
                                x-on:keydown.arrow-left.prevent="$refs.scroller.scrollBy({ left: -120, behavior: 'auto' })"
                                x-on:keydown.home.prevent="$refs.scroller.scrollLeft = 0"
                                x-on:keydown.end.prevent="$refs.scroller.scrollLeft = $refs.scroller.scrollWidth"
                            >
                                <table class="shopee-admin-analytics__table">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="admin-report-identity">Ngày</th>
                                            <th scope="col">GMV Shopee</th>
                                            <th scope="col">Doanh thu gộp</th>
                                            <th scope="col">Chi phí ưu đãi</th>
                                            <th scope="col">Lợi nhuận ròng</th>
                                            <th scope="col">Biên LN (%)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($dailySeries as $day)
                                            @php
                                                $dayMargin = $day['revenue_vnd'] > 0 ? round(($day['net_profit_vnd'] * 100) / $day['revenue_vnd'], 1) : null;
                                            @endphp
                                            <tr>
                                                <td class="admin-report-identity">{{ $day['date'] }}</td>
                                                <td>{{ $fmtVnd($day['gmv_vnd']) }}</td>
                                                <td>{{ $fmtVnd($day['revenue_vnd']) }}</td>
                                                <td>{{ $fmtVnd($day['cost_vnd']) }}</td>
                                                <td style="font-weight: 650; color: {{ $day['net_profit_vnd'] < 0 ? 'var(--shopee-error-ink)' : 'var(--shopee-success-ink)' }};">{{ $fmtVnd($day['net_profit_vnd']) }}</td>
                                                <td>{{ $dayMargin === null ? 'Không xác định' : number_format($dayMargin, 1, ',', '.').'%' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </details>
                </div>

                <div
                    style="display: none"
                    wire:loading.block.delay.short
                    wire:target="{{ $rangeTargets }}"
                >
                    <span class="fi-sr-only" role="status">Đang tải xu hướng tài chính.</span>
                    <div>
                        <div class="admin-shimmer admin-report-neutral-plot rounded-lg" aria-hidden="true"></div>
                        <div class="admin-operations__chart-readout" style="margin-bottom: 0.45rem;">
                            <span>Di chuột, chạm hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                            <strong>Đỉnh ngày: <span class="admin-shimmer inline-block h-3 align-middle" style="width: 9ch;" aria-hidden="true"></span></strong>
                        </div>
                    </div>
                    <div class="shopee-admin-analytics__chart-caption">
                        <span>{{ $appliedFrom }}</span>
                        <div class="shopee-admin-analytics__chart-legend" aria-label="Chú giải biểu đồ lợi nhuận">
                            <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-info-ink);"></span>Doanh thu gộp</span>
                            <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-error-ink);"></span>Chi phí ưu đãi</span>
                            <span><span class="shopee-admin-analytics__legend-swatch" style="background-color: var(--shopee-success-ink);"></span>Lợi nhuận ròng</span>
                        </div>
                        <span>{{ $appliedTo }}</span>
                    </div>
                    <details class="shopee-admin-analytics__details" inert>
                        <summary tabindex="-1" aria-disabled="true">Xem bảng P&amp;L chi tiết theo ngày</summary>
                    </details>
                </div>
            </div>
        </x-filament::section>

        {{-- Separated Core & Referral Funnels + P&L Waterfall Breakdown --}}
        <div class="shopee-admin-analytics__breakdown">
            <x-filament::section heading="Phễu chuyển đổi (tách theo từng luồng)">
                @if ($coreSteps !== [] || $referralSteps !== [])
                    <div style="display: grid; gap: 1.15rem;">
                        <div>
                            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.65rem;">
                                <h3 style="margin: 0; font-size: 0.9rem; font-weight: 700; color: var(--shopee-ink);">Phễu hoàn tiền cốt lõi</h3>
                                <span style="font-size: 0.75rem; color: var(--shopee-muted);">Tỷ lệ chuyển đổi từng bước (0%–100%)</span>
                            </div>
                            @if ($coreSteps === [])
                                <p class="shopee-admin-analytics__note" style="margin: 0;">Chưa có dữ liệu phễu hoàn tiền cốt lõi trong kỳ này.</p>
                            @else
                                <div style="display: grid; gap: 0.65rem;">
                                    @foreach ($coreSteps as $stepIndex => $step)
                                        @php
                                            $stepCount = (int) ($step['count'] ?? 0);
                                            $barWidth = $stepCount > 0 ? max(4, min(100, (int) round(($stepCount * 100) / $corePeak))) : 0;
                                            $stepRate = $step['conversion_rate_percent'] ?? null;
                                        @endphp
                                        <div style="display: grid; gap: 0.3rem;">
                                            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; font-size: 0.85rem;">
                                                <span style="min-width: 0; overflow-wrap: anywhere;">
                                                    <strong style="color: var(--shopee-muted); margin-right: 0.35rem;">{{ $stepIndex + 1 }}.</strong>
                                                    {{ $step['label'] }}
                                                </span>
                                                <span style="display: inline-flex; align-items: center; gap: 0.45rem; flex: none; font-variant-numeric: tabular-nums;">
                                                    <strong>{{ number_format($stepCount, 0, ',', '.') }}</strong>
                                                    @if ($stepRate !== null)
                                                        <span style="font-size: 0.75rem; padding: 0.1rem 0.45rem; border-radius: 999px; border: 1px solid var(--shopee-line); background: var(--shopee-nav); color: var(--shopee-muted);">
                                                            {{ number_format(max(0.0, min(100.0, (float) $stepRate)), 1, ',', '.') }}%
                                                        </span>
                                                    @endif
                                                </span>
                                            </div>
                                            <div style="height: 0.45rem; border-radius: 999px; background: var(--shopee-nav); overflow: hidden;">
                                                <div style="height: 100%; width: {{ $barWidth }}%; background: var(--shopee-link); border-radius: 999px; transition: width 180ms ease;"></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div style="padding-top: 1rem; border-top: 1px solid var(--shopee-line);">
                            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.65rem;">
                                <h3 style="margin: 0; font-size: 0.9rem; font-weight: 700; color: var(--shopee-ink);">Phễu giới thiệu</h3>
                                <span style="font-size: 0.75rem; color: var(--shopee-muted);">Click link → Đăng ký → Đủ điều kiện (0%–100%)</span>
                            </div>
                            @if ($referralSteps === [])
                                <p class="shopee-admin-analytics__note" style="margin: 0;">Chưa có dữ liệu phễu giới thiệu trong kỳ này.</p>
                            @else
                                <div style="display: grid; gap: 0.65rem;">
                                    @foreach ($referralSteps as $stepIndex => $step)
                                        @php
                                            $stepCount = (int) ($step['count'] ?? 0);
                                            $barWidth = $stepCount > 0 ? max(4, min(100, (int) round(($stepCount * 100) / $referralPeak))) : 0;
                                            $stepRate = $step['conversion_rate_percent'] ?? null;
                                        @endphp
                                        <div style="display: grid; gap: 0.3rem;">
                                            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; font-size: 0.85rem;">
                                                <span style="min-width: 0; overflow-wrap: anywhere;">
                                                    <strong style="color: var(--shopee-muted); margin-right: 0.35rem;">{{ $stepIndex + 1 }}.</strong>
                                                    {{ $step['label'] }}
                                                </span>
                                                <span style="display: inline-flex; align-items: center; gap: 0.45rem; flex: none; font-variant-numeric: tabular-nums;">
                                                    <strong>{{ number_format($stepCount, 0, ',', '.') }}</strong>
                                                    @if ($stepRate !== null)
                                                        <span style="font-size: 0.75rem; padding: 0.1rem 0.45rem; border-radius: 999px; border: 1px solid var(--shopee-line); background: var(--shopee-nav); color: var(--shopee-muted);">
                                                            {{ number_format(max(0.0, min(100.0, (float) $stepRate)), 1, ',', '.') }}%
                                                        </span>
                                                    @endif
                                                </span>
                                            </div>
                                            <div style="height: 0.45rem; border-radius: 999px; background: var(--shopee-nav); overflow: hidden;">
                                                <div style="height: 100%; width: {{ $barWidth }}%; background: var(--shopee-info-ink); border-radius: 999px; transition: width 180ms ease;"></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @else
                    <div style="display: grid; gap: 0.7rem;">
                        @forelse ($legacyFunnelSteps as $stepIndex => $step)
                            @php
                                $stepCount = (int) ($step['count'] ?? 0);
                                $barWidth = $stepCount > 0 ? max(4, min(100, (int) round(($stepCount * 100) / $legacyPeak))) : 0;
                                $stepRate = $step['conversion_rate_percent'] ?? null;
                            @endphp
                            <div style="display: grid; gap: 0.3rem;">
                                <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; font-size: 0.85rem;">
                                    <span style="min-width: 0; overflow-wrap: anywhere;">
                                        <strong style="color: var(--shopee-muted); margin-right: 0.35rem;">{{ $stepIndex + 1 }}.</strong>
                                        {{ $step['label'] }}
                                    </span>
                                    <span style="display: inline-flex; align-items: center; gap: 0.45rem; flex: none; font-variant-numeric: tabular-nums;">
                                        <strong>{{ number_format($stepCount, 0, ',', '.') }}</strong>
                                        @if ($stepRate !== null)
                                            <span style="font-size: 0.75rem; padding: 0.1rem 0.45rem; border-radius: 999px; border: 1px solid var(--shopee-line); background: var(--shopee-nav); color: var(--shopee-muted);">
                                                {{ number_format(max(0.0, min(100.0, (float) $stepRate)), 1, ',', '.') }}%
                                            </span>
                                        @endif
                                    </span>
                                </div>
                                <div style="height: 0.45rem; border-radius: 999px; background: var(--shopee-nav); overflow: hidden;">
                                    <div style="height: 100%; width: {{ $barWidth }}%; background: var(--shopee-link); border-radius: 999px; transition: width 180ms ease;"></div>
                                </div>
                            </div>
                        @empty
                            <p class="shopee-admin-analytics__note" style="margin: 0;">Chưa có dữ liệu phễu chuyển đổi trong kỳ này.</p>
                        @endforelse
                    </div>
                @endif
            </x-filament::section>

            <x-filament::section heading="Đối soát thác nước P&L & Rủi ro tăng trưởng">
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Hoa hồng ròng Shopee (trong đó khách lẻ 100%: {{ $fmtVnd($pnl['guest_100pct_commission_vnd']) }})</span>
                    <strong>+{{ $fmtVnd($pnl['shopee_net_commission_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Doanh thu VIP tiền mặt (VietQR)</span>
                    <strong>+{{ $fmtVnd($pnl['cash_vip_revenue_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Doanh thu Phí rút tiền</span>
                    <strong>+{{ $fmtVnd($pnl['withdrawal_fee_revenue_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Hoàn tiền gốc cho người mua</span>
                    <strong style="color: var(--shopee-error-ink);">-{{ $fmtVnd($pnl['buyer_base_cashback_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Thưởng cộng thêm (VIP / Flash / Vé thưởng)</span>
                    <strong style="color: var(--shopee-error-ink);">-{{ $fmtVnd($pnl['buyer_boost_cost_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Hoa hồng Giới thiệu &amp; Thưởng kích hoạt</span>
                    <strong style="color: var(--shopee-error-ink);">-{{ $fmtVnd($pnl['referral_commission_cost_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row">
                    <span>Thưởng Mã ưu đãi, Điểm danh &amp; Nhiệm vụ</span>
                    <strong style="color: var(--shopee-error-ink);">-{{ $fmtVnd($pnl['promo_mission_bonus_cost_vnd']) }}</strong>
                </div>
                <div class="shopee-admin-analytics__breakdown-row" style="border-bottom: 0; padding-top: 0.85rem;">
                    <strong>Lợi nhuận ròng nền tảng</strong>
                    <strong style="color: {{ $pnl['net_platform_profit_vnd'] < 0 ? 'var(--shopee-error-ink)' : 'var(--shopee-success-ink)' }};">{{ $fmtVnd($pnl['net_platform_profit_vnd']) }}</strong>
                </div>
                <div class="admin-profit-note-box">
                    <strong>Ghi chú tham khảo — Truy thu (Clawback) thu hồi:</strong>
                    <strong>{{ $fmtVnd($pnl['clawbacks_recovered_vnd']) }}</strong>.
                    <span>Số liệu theo dõi riêng (các đơn hoàn/hủy đã được hạch toán trực tiếp vào Hoa hồng ròng Shopee và Hoàn tiền gốc ở trên, không cộng/trừ trùng vào dòng Lợi nhuận ròng).</span>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 0.85rem; padding-top: 0.85rem; border-top: 1px solid var(--shopee-line); font-size: 0.8125rem;">
                    @if ($flaggedReferralsUrl)
                        <a href="{{ $flaggedReferralsUrl }}" wire:navigate class="alt-link">
                            Giới thiệu nghi ngờ ({{ number_format($liability['flagged_referrals_count'], 0, ',', '.') }}) →
                        </a>
                    @else
                        <span class="shopee-admin-analytics__note" style="margin: 0;">Giới thiệu nghi ngờ: <strong>{{ number_format($liability['flagged_referrals_count'], 0, ',', '.') }}</strong></span>
                    @endif
                    <span>·</span>
                    <span>Đang đóng băng: <strong>{{ number_format($liability['frozen_referrers_count'], 0, ',', '.') }}</strong></span>
                    @if ($pendingVipUrl)
                        <span>·</span>
                        <a href="{{ $pendingVipUrl }}" wire:navigate class="alt-link">Duyệt VIP VietQR →</a>
                    @endif
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 0.5rem; font-size: 0.8125rem;">
                    <a href="{{ $marginSettingsUrl }}" wire:navigate class="alt-link">Biên LN &amp; Ngân sách</a>
                    <span>·</span>
                    <a href="{{ $referralSettingsUrl }}" wire:navigate class="alt-link">Cài đặt Giới thiệu</a>
                    <span>·</span>
                    <a href="{{ $vipSettingsUrl }}" wire:navigate class="alt-link">Cài đặt VIP</a>
                    <span>·</span>
                    <a href="{{ $promoSettingsUrl }}" wire:navigate class="alt-link">Khuyến mãi &amp; Nhiệm vụ</a>
                </div>
            </x-filament::section>
        </div>

        {{-- Top 15 Referrers Leaderboard --}}
        <x-filament::section heading="Top 15 Cộng tác viên đóng góp Lợi nhuận ròng cao nhất">
            @if ($topReferrers === [])
                <div class="admin-empty-state">
                    <div class="admin-empty-state__icon" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-users" />
                    </div>
                    <p class="admin-empty-state__title">Chưa có hoạt động giới thiệu trong khoảng thời gian này</p>
                    <p class="admin-empty-state__desc">
                        Bảng xếp hạng Top 15 CTV theo lợi nhuận ròng đóng góp sẽ tự động hiển thị khi có lượt nhấn link, đăng ký hoặc đơn hàng phát sinh qua mã giới thiệu.
                    </p>
                </div>
            @else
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
                        aria-label="Bảng xếp hạng Top 15 cộng tác viên — có thể cuộn ngang bằng phím mũi tên"
                        x-on:scroll.passive="sync()"
                        x-on:keydown.arrow-right.prevent="$refs.scroller.scrollBy({ left: 120, behavior: 'auto' })"
                        x-on:keydown.arrow-left.prevent="$refs.scroller.scrollBy({ left: -120, behavior: 'auto' })"
                        x-on:keydown.home.prevent="$refs.scroller.scrollLeft = 0"
                        x-on:keydown.end.prevent="$refs.scroller.scrollLeft = $refs.scroller.scrollWidth"
                    >
                        <table class="shopee-admin-analytics__table">
                            <thead>
                                <tr>
                                    <th scope="col">#</th>
                                    <th scope="col" class="admin-report-identity admin-report-contributor">Cộng tác viên</th>
                                    <th scope="col">Hạng</th>
                                    <th scope="col">Clicks</th>
                                    <th scope="col">Đăng ký</th>
                                    <th scope="col">Đủ ĐK</th>
                                    <th scope="col">GMV giới thiệu</th>
                                    <th scope="col">Chi trả GT</th>
                                    <th scope="col">Lợi nhuận ròng đóng góp</th>
                                    <th scope="col">Rủi ro / Trạng thái</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($topReferrers as $index => $ref)
                                    <tr>
                                        <td><strong>{{ $index + 1 }}</strong></td>
                                        <td class="admin-report-identity admin-report-contributor">
                                            <a href="{{ $referrerEditUrls[$ref['user_id']] ?? '#' }}" wire:navigate class="alt-link" style="font-weight: 600;">
                                                {{ $ref['name'] }}
                                            </a>
                                            <div style="font-size: 0.75rem; color: var(--shopee-muted);">
                                                <code>{{ $ref['referral_code'] ?: 'u'.$ref['user_id'] }}</code>
                                                @if ($ref['email'])
                                                    · {{ $ref['email'] }}
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            <span class="admin-profit-pill">
                                                {{ $ref['tier_label'] }}
                                            </span>
                                        </td>
                                        <td>{{ number_format($ref['clicks'], 0, ',', '.') }}</td>
                                        <td>{{ number_format($ref['signups'], 0, ',', '.') }}</td>
                                        <td>{{ number_format($ref['qualified'], 0, ',', '.') }}</td>
                                        <td>{{ $fmtVnd($ref['referred_gmv']) }}</td>
                                        <td>{{ $fmtVnd($ref['referral_payout']) }}</td>
                                        <td class="{{ $ref['net_profit_contributed'] < 0 ? 'admin-profit-tone--error' : 'admin-profit-tone--success' }}" style="font-weight: 700;">
                                            {{ $fmtVnd($ref['net_profit_contributed']) }}
                                        </td>
                                        <td>
                                            <div style="display: inline-flex; flex-wrap: wrap; gap: 0.35rem; justify-content: center;">
                                                @if ($ref['frozen'])
                                                    <span class="admin-profit-pill admin-profit-pill--error">
                                                        Đang đóng băng
                                                    </span>
                                                @endif
                                                @if ($ref['flagged_count'] > 0)
                                                    <span class="admin-profit-pill admin-profit-pill--warning">
                                                        {{ $ref['flagged_count'] }} cờ rủi ro
                                                    </span>
                                                @endif
                                                @if (! $ref['frozen'] && $ref['flagged_count'] === 0)
                                                    <span class="admin-profit-pill admin-profit-pill--success">
                                                        An toàn
                                                    </span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>

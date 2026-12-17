<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Models\Referral;
use App\Models\VipSubscription;
use App\Services\ExecutiveProfitService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

class ExecutiveProfit extends Page
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** @var array<string, string> */
    private const PRESETS = [
        'today' => 'Hôm nay',
        '7d' => '7 ngày',
        '14d' => '14 ngày',
        '30d' => '30 ngày',
        '90d' => '90 ngày',
        'month' => 'Tháng này',
        'custom' => 'Tùy chỉnh',
    ];

    protected string $view = 'filament.pages.executive-profit';

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính & Thành viên';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Lợi nhuận & Tăng trưởng';

    protected static ?string $title = 'Lợi nhuận & Tăng trưởng';

    protected static ?string $slug = 'executive-profit';

    #[Url(as: 'preset', except: '30d', history: true)]
    public string $activePreset = '30d';

    #[Url(as: 'from', history: true)]
    public string $fromDate = '';

    #[Url(as: 'to', history: true)]
    public string $toDate = '';

    #[Locked]
    public string $appliedFrom = '';

    #[Locked]
    public string $appliedTo = '';

    #[Locked]
    public ?string $rangeError = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public function getSubheading(): ?string
    {
        return 'Báo cáo lãi lỗ ròng (P&L), biên lợi nhuận nền tảng, dư nợ ví, ngân sách khuyến mãi, phễu hoàn tiền cốt lõi, phễu giới thiệu và bảng xếp hạng CTV sinh lời.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Tài chính & Thành viên',
            $this->getTitle(),
        ];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $hasFrom = trim($this->fromDate) !== '';
        $hasTo = trim($this->toDate) !== '';

        if ($hasFrom || $hasTo) {
            if ($hasFrom && ! $hasTo) {
                $this->toDate = $today->toDateString();
            } elseif (! $hasFrom && $hasTo) {
                $this->fromDate = $this->toDate;
            }

            $error = $this->validateDateRange($this->fromDate, $this->toDate);
            if ($error === null) {
                $this->appliedFrom = $this->fromDate;
                $this->appliedTo = $this->toDate;
                $this->rangeError = null;
                $this->activePreset = $this->detectMatchingPreset($this->appliedFrom, $this->appliedTo);

                return;
            }

            $this->applyPresetDates('30d');
            $this->rangeError = $error.' Đã hiển thị mặc định 30 ngày gần nhất.';

            return;
        }

        if (isset(self::PRESETS[$this->activePreset]) && $this->activePreset !== 'custom') {
            $this->applyPresetDates($this->activePreset);

            return;
        }

        $requestedPreset = $this->activePreset;
        $this->applyPresetDates('30d');
        if ($requestedPreset !== '30d' && $requestedPreset !== 'custom') {
            $this->rangeError = 'Khoảng thời gian nhanh trên URL không hợp lệ. Đã hiển thị mặc định 30 ngày gần nhất.';
        }
    }

    public function updatedFromDate(): void
    {
        $this->syncAppliedRangeIfValid();
    }

    public function updatedToDate(): void
    {
        $this->syncAppliedRangeIfValid();
    }

    public function preset(string $preset): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(isset(self::PRESETS[$preset]), 422);

        if ($preset === 'custom') {
            $this->activePreset = 'custom';

            return;
        }

        $this->applyPresetDates($preset);
    }

    public function resetRange(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->applyPresetDates('30d');
    }

    public function applyRange(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->resetValidation();
        $error = $this->validateDateRange($this->fromDate, $this->toDate);

        if ($error !== null) {
            $this->rangeError = $error;
            $this->addError('fromDate', $error);

            return;
        }

        $this->rangeError = null;
        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        $this->activePreset = $this->detectMatchingPreset($this->appliedFrom, $this->appliedTo);
    }

    public function export(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);

        [$from, $to] = $this->resolvedRange();
        $rows = app(ExecutiveProfitService::class)->exportCsvRows($from, $to);

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($stream, $row, ',', '"', '');
            }
            fclose($stream);
        }, 'executive-profit-'.$this->appliedFrom.'-'.$this->appliedTo.'.csv', ['Cache-Control' => 'private, no-store']);
    }

    public static function formatCompactVnd(int $value): string
    {
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);

        if ($abs >= 1_000_000_000) {
            $scaled = $abs / 1_000_000_000;

            return $sign.rtrim(rtrim(number_format($scaled, $scaled >= 10 ? 0 : 1, ',', ''), '0'), ',').'B';
        }

        if ($abs >= 1_000_000) {
            $scaled = $abs / 1_000_000;

            return $sign.rtrim(rtrim(number_format($scaled, $scaled >= 10 ? 0 : 1, ',', ''), '0'), ',').'M';
        }

        if ($abs >= 1_000) {
            $scaled = $abs / 1_000;

            return $sign.rtrim(rtrim(number_format($scaled, $scaled >= 10 ? 0 : 1, ',', ''), '0'), ',').'k';
        }

        return $sign.(string) $abs;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        [$from, $to] = $this->resolvedRange();
        $loadError = null;

        try {
            $report = app(ExecutiveProfitService::class)->report($from, $to);
        } catch (Throwable $exception) {
            report($exception);
            $loadError = 'Không thể tải dữ liệu báo cáo lợi nhuận lúc này. Vui lòng thử lại.';
            $report = $this->emptyReport($from, $to);
        }

        $chart = $this->buildChartData($report['daily_series']);
        $hasChartActivity = $chart['hasActivity'];

        $referrerEditUrls = [];
        foreach ($report['top_referrers'] as $row) {
            $referrerEditUrls[$row['user_id']] = UserResource::getUrl('edit', ['record' => $row['user_id']]);
        }

        $rawCoreFunnel = $report['core_funnel'] ?? ($report['funnel']['core_funnel'] ?? null);
        $rawReferralFunnel = $report['referral_funnel'] ?? ($report['funnel']['referral_funnel'] ?? null);

        return [
            'presets' => self::PRESETS,
            'report' => $report,
            'pnl' => $report['pnl'],
            'liability' => $report['liability'],
            'topReferrers' => $report['top_referrers'],
            'referrerEditUrls' => $referrerEditUrls,
            'funnel' => $report['funnel'],
            'coreFunnelSteps' => $this->extractFunnelSteps($rawCoreFunnel),
            'referralFunnelSteps' => $this->extractFunnelSteps($rawReferralFunnel),
            'dailySeries' => $report['daily_series'],
            'chart' => $chart,
            'hasChartActivity' => $hasChartActivity,
            'loadError' => $loadError,
            'marginSettingsUrl' => ManageSettings::getUrl(['section' => 'margin_guardrails']),
            'referralSettingsUrl' => ManageSettings::getUrl(['section' => 'referral']),
            'vipSettingsUrl' => ManageSettings::getUrl(['section' => 'vip_membership']),
            'promoSettingsUrl' => ManageSettings::getUrl(['section' => 'promotions_missions']),
            'flaggedReferralsUrl' => $this->resolvePeerResourceUrl(
                ReferralResource::class,
                ['filters' => ['fraud_status' => ['value' => Referral::FRAUD_FLAGGED]]],
            ),
            'pendingVipUrl' => $this->resolvePeerResourceUrl(
                VipSubscriptionResource::class,
                ['filters' => ['status' => ['value' => VipSubscription::STATUS_PENDING_PAYMENT]]],
            ),
        ];
    }

    /**
     * @return list<array{key: string, label: string, count: int, conversion_rate_percent: ?float}>
     */
    private function extractFunnelSteps(mixed $funnelData): array
    {
        if (! is_array($funnelData)) {
            return [];
        }

        $rawSteps = is_array($funnelData['steps'] ?? null) ? $funnelData['steps'] : $funnelData;
        if (! array_is_list($rawSteps)) {
            return [];
        }

        $steps = [];
        foreach ($rawSteps as $step) {
            if (! is_array($step) || ! isset($step['label'])) {
                continue;
            }

            $rawRate = $step['conversion_rate_percent'] ?? null;
            $rate = is_numeric($rawRate)
                ? round(max(0.0, min(100.0, (float) $rawRate)), 1)
                : null;

            $steps[] = [
                'key' => (string) ($step['key'] ?? ''),
                'label' => (string) $step['label'],
                'count' => max(0, (int) ($step['count'] ?? 0)),
                'conversion_rate_percent' => $rate,
            ];
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function resolvePeerResourceUrl(string $resourceClass, array $parameters = []): ?string
    {
        if (! class_exists($resourceClass) || ! method_exists($resourceClass, 'getUrl')) {
            return null;
        }

        try {
            return $resourceClass::getUrl('index', $parameters);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolvedRange(): array
    {
        $from = $this->parseDate($this->appliedFrom);
        $to = $this->parseDate($this->appliedTo);

        if ($from === null || $to === null || $from->gt($to)) {
            $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
            $from = $today->subDays(29);
            $to = $today;
            $this->appliedFrom = $from->toDateString();
            $this->appliedTo = $to->toDateString();
        }

        return [$from, $to];
    }

    private function applyPresetDates(string $preset): void
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        $from = match ($preset) {
            'today' => $today,
            '7d' => $today->subDays(6),
            '14d' => $today->subDays(13),
            '90d' => $today->subDays(89),
            'month' => $today->startOfMonth(),
            default => $today->subDays(29),
        };

        $this->fromDate = $from->toDateString();
        $this->toDate = $today->toDateString();
        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        $this->activePreset = isset(self::PRESETS[$preset]) ? $preset : '30d';
        $this->rangeError = null;
        $this->resetValidation();
    }

    private function syncAppliedRangeIfValid(): void
    {
        if ($this->validateDateRange($this->fromDate, $this->toDate) !== null) {
            return;
        }

        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        $this->rangeError = null;
        $this->resetValidation();
        $this->activePreset = $this->detectMatchingPreset($this->appliedFrom, $this->appliedTo);
    }

    private function validateDateRange(string $fromValue, string $toValue): ?string
    {
        $from = $this->parseDate($fromValue);
        $to = $this->parseDate($toValue);

        if ($from === null || $to === null) {
            return 'Vui lòng chọn ngày bắt đầu và ngày kết thúc hợp lệ (YYYY-MM-DD).';
        }

        if ($from->gt($to)) {
            return 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc.';
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        if ($to->gt($today)) {
            return 'Ngày kết thúc không được vượt quá hôm nay ('.$today->format('d/m/Y').').';
        }

        if ($from->diffInDays($to) > 365) {
            return 'Khoảng thời gian tối đa là 366 ngày cho mỗi lần đối soát.';
        }

        return null;
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        $trimmed = trim($value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, self::TIMEZONE);
        if ($parsed === false || $parsed->toDateString() !== $trimmed) {
            return null;
        }

        return $parsed;
    }

    private function detectMatchingPreset(string $fromDate, string $toDate): string
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        if ($toDate !== $today->toDateString()) {
            return 'custom';
        }

        return match ($fromDate) {
            $today->toDateString() => 'today',
            $today->subDays(6)->toDateString() => '7d',
            $today->subDays(13)->toDateString() => '14d',
            $today->subDays(29)->toDateString() => '30d',
            $today->subDays(89)->toDateString() => '90d',
            $today->startOfMonth()->toDateString() => 'month',
            default => 'custom',
        };
    }

    /**
     * @param  list<array{date: string, label: string, gmv_vnd: int, revenue_vnd: int, cost_vnd: int, net_profit_vnd: int}>  $dailySeries
     * @return array{
     *     hasActivity: bool,
     *     maxVal: int,
     *     minVal: int,
     *     plotLeft: int,
     *     plotRight: int,
     *     plotTop: int,
     *     plotBottom: int,
     *     yZero: float,
     *     ticks: list<array{y: float, label: string}>,
     *     polylines: array{revenue: string, cost: string, profit: string},
     *     points: list<array{date: string, label: string, x: float, hitX: float, hitW: float, gmv_vnd: int, revenue_vnd: int, cost_vnd: int, net_profit_vnd: int, yRevenue: float, yCost: float, yProfit: float}>
     * }
     */
    private function buildChartData(array $dailySeries): array
    {
        $plotLeft = 64;
        $plotRight = 664;
        $plotTop = 18;
        $plotBottom = 194;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;

        $revenues = array_column($dailySeries, 'revenue_vnd');
        $costs = array_column($dailySeries, 'cost_vnd');
        $profits = array_column($dailySeries, 'net_profit_vnd');

        $hasActivity = array_sum($revenues) !== 0 || array_sum($costs) !== 0 || array_sum($profits) !== 0;

        $rawMax = max(1, ...($revenues ?: [0]), ...($costs ?: [0]), ...($profits ?: [0]));
        $rawMin = min(0, ...($profits ?: [0]));
        $span = max(1, $rawMax - $rawMin);

        $mapY = static fn (int $val): float => round($plotBottom - ($plotHeight * ($val - $rawMin) / $span), 2);
        $yZero = $mapY(0);

        $ticks = [];
        for ($i = 0; $i <= 4; $i++) {
            $ratio = 1 - ($i / 4);
            $val = (int) round($rawMin + ($span * $ratio));
            $ticks[] = [
                'y' => round($plotTop + ($plotHeight * ($i / 4)), 2),
                'label' => self::formatCompactVnd($val),
            ];
        }

        $count = count($dailySeries);
        $step = $count > 1 ? $plotWidth / ($count - 1) : $plotWidth;
        $points = [];
        $polylines = ['revenue' => [], 'cost' => [], 'profit' => []];

        foreach (array_values($dailySeries) as $index => $row) {
            $x = $count === 1
                ? round($plotLeft + ($plotWidth / 2), 2)
                : round($plotLeft + ($index * $step), 2);

            $hitX = $count === 1 ? (float) $plotLeft : max((float) $plotLeft, round($x - ($step / 2), 2));
            $hitRight = $count === 1 ? (float) $plotRight : min((float) $plotRight, round($x + ($step / 2), 2));
            $hitW = max(1.0, round($hitRight - $hitX, 2));

            $yRevenue = $mapY((int) $row['revenue_vnd']);
            $yCost = $mapY((int) $row['cost_vnd']);
            $yProfit = $mapY((int) $row['net_profit_vnd']);

            $polylines['revenue'][] = $x.','.$yRevenue;
            $polylines['cost'][] = $x.','.$yCost;
            $polylines['profit'][] = $x.','.$yProfit;

            $parsed = $this->parseDate($row['date']);
            $points[] = [
                'date' => $row['date'],
                'label' => $parsed ? $parsed->format('d/m/Y') : $row['label'],
                'x' => $x,
                'hitX' => $hitX,
                'hitW' => $hitW,
                'gmv_vnd' => (int) $row['gmv_vnd'],
                'revenue_vnd' => (int) $row['revenue_vnd'],
                'cost_vnd' => (int) $row['cost_vnd'],
                'net_profit_vnd' => (int) $row['net_profit_vnd'],
                'yRevenue' => $yRevenue,
                'yCost' => $yCost,
                'yProfit' => $yProfit,
            ];
        }

        return [
            'hasActivity' => $hasActivity,
            'maxVal' => $rawMax,
            'minVal' => $rawMin,
            'plotLeft' => $plotLeft,
            'plotRight' => $plotRight,
            'plotTop' => $plotTop,
            'plotBottom' => $plotBottom,
            'yZero' => $yZero,
            'ticks' => $ticks,
            'polylines' => [
                'revenue' => implode(' ', $polylines['revenue']),
                'cost' => implode(' ', $polylines['cost']),
                'profit' => implode(' ', $polylines['profit']),
            ],
            'points' => $points,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyReport(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $series = [];
        for ($cursor = $from; $cursor->lte($to); $cursor = $cursor->addDay()) {
            $series[] = [
                'date' => $cursor->toDateString(),
                'label' => $cursor->format('d/m'),
                'gmv_vnd' => 0,
                'revenue_vnd' => 0,
                'cost_vnd' => 0,
                'net_profit_vnd' => 0,
            ];
        }

        return [
            'range' => ['start' => $from->toDateString(), 'end' => $to->toDateString(), 'days' => count($series)],
            'pnl' => [
                'shopee_gmv_vnd' => 0,
                'shopee_net_commission_vnd' => 0,
                'guest_100pct_commission_vnd' => 0,
                'cash_vip_revenue_vnd' => 0,
                'withdrawal_fee_revenue_vnd' => 0,
                'gross_platform_revenue_vnd' => 0,
                'buyer_base_cashback_vnd' => 0,
                'buyer_boost_cost_vnd' => 0,
                'referral_commission_cost_vnd' => 0,
                'promo_mission_bonus_cost_vnd' => 0,
                'clawbacks_recovered_vnd' => 0,
                'total_incentive_cost_vnd' => 0,
                'net_platform_profit_vnd' => 0,
                'net_margin_percent' => 0.0,
                'min_margin_target_percent' => 15,
                'alert_threshold_percent' => 18,
                'margin_alert' => false,
            ],
            'liability' => [
                'pending_balance_vnd' => 0,
                'available_balance_vnd' => 0,
                'pending_withdrawals_vnd' => 0,
                'referral_holding_vnd' => 0,
                'promo_daily_spent_vnd' => 0,
                'promo_daily_cap_vnd' => 0,
                'missions_daily_spent_vnd' => 0,
                'missions_daily_cap_vnd' => 0,
                'vip_active_count' => 0,
                'flagged_referrals_count' => 0,
                'frozen_referrers_count' => 0,
            ],
            'top_referrers' => [],
            'funnel' => [
                'steps' => [],
                'core_funnel' => ['steps' => []],
                'referral_funnel' => ['steps' => []],
            ],
            'core_funnel' => ['steps' => []],
            'referral_funnel' => ['steps' => []],
            'daily_series' => $series,
        ];
    }
}

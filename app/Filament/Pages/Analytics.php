<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\InternalAnalyticsService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

class Analytics extends Page
{
    /** @var list<int> */
    private const ALLOWED_PRESETS = [1, 7, 30, 90];

    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    protected string $view = 'filament.pages.analytics';

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Thống kê tăng trưởng';

    protected static ?string $title = 'Thống kê tăng trưởng';

    #[Url(as: 'from', history: true)]
    public string $fromDate = '';

    #[Url(as: 'to', history: true)]
    public string $toDate = '';

    #[Locked]
    public string $appliedFrom = '';

    #[Locked]
    public string $appliedTo = '';

    #[Url(as: 'preset', except: 7, history: true)]
    public ?int $activePreset = 7;

    #[Locked]
    public bool $readyToLoad = false;

    #[Locked]
    public ?string $rangeError = null;

    public function getSubheading(): ?string
    {
        return 'Theo dõi lượt xem công khai, lượt tạo/mở link affiliate, đăng ký mới và tiền hoàn cộng ví theo khoảng thời gian.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'SEO & Tăng trưởng',
            $this->getTitle(),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $hasFrom = trim($this->fromDate) !== '';
        $hasTo = trim($this->toDate) !== '';
        $validPreset = in_array($this->activePreset, self::ALLOWED_PRESETS, true) ? $this->activePreset : null;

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

            $this->applyPresetDates(7);
            $this->rangeError = $error.' Đã hiển thị mặc định 7 ngày gần nhất.';

            return;
        }

        if ($validPreset !== null) {
            $this->applyPresetDates($validPreset);

            return;
        }

        $this->applyPresetDates(7);
        $this->rangeError = 'Khoảng thời gian nhanh trên URL không hợp lệ. Đã hiển thị mặc định 7 ngày gần nhất.';
    }

    public function loadAnalytics(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->readyToLoad = true;
    }

    public function updatedFromDate(): void
    {
        $this->syncAppliedRangeIfValid();
    }

    public function updatedToDate(): void
    {
        $this->syncAppliedRangeIfValid();
    }

    public function updatedActivePreset(): void
    {
        if (in_array($this->activePreset, self::ALLOWED_PRESETS, true)) {
            $this->applyPresetDates($this->activePreset);

            return;
        }

        $this->activePreset = null;
        $this->syncAppliedRangeIfValid();
    }

    public function preset(int $days): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($days, self::ALLOWED_PRESETS, true), 422);

        $this->applyPresetDates($days);
        $this->readyToLoad = true;
    }

    public function resetRange(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->applyPresetDates(7);
        $this->readyToLoad = true;
    }

    public function applyRange(bool $keepPreset = false): void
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

        if (! $keepPreset) {
            $this->activePreset = null;
        }

        $this->readyToLoad = true;
    }

    public static function formatCompactTick(int $value): string
    {
        if ($value >= 1_000_000) {
            $scaled = $value / 1_000_000;

            return rtrim(rtrim(number_format($scaled, $scaled >= 10 ? 0 : 1, ',', ''), '0'), ',').'M';
        }

        if ($value >= 1_000) {
            $scaled = $value / 1_000;

            return rtrim(rtrim(number_format($scaled, $scaled >= 10 ? 0 : 1, ',', ''), '0'), ',').'k';
        }

        return (string) $value;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $setting = AppSetting::current();
        $enabled = method_exists($setting, 'isInternalAnalyticsEnabled')
            ? $setting->isInternalAnalyticsEnabled()
            : (bool) config('internal-analytics.enabled');

        if (! $this->readyToLoad) {
            return [
                'readyToLoad' => false,
                'report' => null,
                'previous' => null,
                'labels' => InternalAnalyticsService::LABELS,
                'archive' => new Collection,
                'enabled' => $enabled,
                'settingsUrl' => ManageSettings::getUrl(['section' => 'analytics']),
                'dashboardUrl' => OperationsDashboard::getUrl(),
                'loadError' => null,
                'hasChartActivity' => false,
                'hasAnyActivity' => false,
                'chart' => null,
            ];
        }

        $from = $this->parseDate($this->appliedFrom);
        $to = $this->parseDate($this->appliedTo);
        if ($from === null || $to === null || $from->gt($to)) {
            $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
            $from = $today->subDays(6);
            $to = $today;
            $this->appliedFrom = $from->toDateString();
            $this->appliedTo = $to->toDateString();
        }

        $length = (int) $from->diffInDays($to) + 1;
        $analytics = app(InternalAnalyticsService::class);

        $loadError = null;
        try {
            $report = $analytics->report($from, $to);
            $previous = $analytics->report($from->subDays($length), $from->subDay());
            $archive = $analytics->monthlyReport()->filter(function ($rows, $period) use ($from, $to): bool {
                $month = CarbonImmutable::createFromFormat('Y-m', (string) $period)?->startOfMonth();

                return $month !== null && $month->lte($to) && $month->endOfMonth()->gte($from);
            });
        } catch (Throwable $exception) {
            report($exception);
            $loadError = 'Không thể tải dữ liệu thống kê lúc này. Vui lòng thử lại.';
            $report = $this->emptyReport($from, $to);
            $previous = $this->emptyReport($from->subDays($length), $from->subDay());
            $archive = new Collection;
        }

        $chart = $this->buildChartData($report['days']);
        $hasChartActivity = ($report['views'] + $report['clicks'] + $report['links']) > 0;
        $hasAnyActivity = ($report['views'] + $report['clicks'] + $report['links'] + $report['registrations'] + $report['orders'] + $report['paid'] + $report['credited']) > 0;

        return [
            'readyToLoad' => true,
            'report' => $report,
            'previous' => $previous,
            'labels' => InternalAnalyticsService::LABELS,
            'archive' => $archive,
            'enabled' => $enabled,
            'settingsUrl' => ManageSettings::getUrl(['section' => 'analytics']),
            'dashboardUrl' => OperationsDashboard::getUrl(),
            'loadError' => $loadError,
            'hasChartActivity' => $hasChartActivity,
            'hasAnyActivity' => $hasAnyActivity,
            'chart' => $chart,
            'generatedAt' => now('Asia/Ho_Chi_Minh')->format('d/m/Y H:i'),
        ];
    }

    public function export(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $this->readyToLoad = true;
        $data = $this->getViewData();

        return response()->streamDownload(function () use ($data): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['from', 'to', 'metric', 'count'], ',', '"', '');
            foreach (['views', 'clicks', 'registrations', 'links', 'orders', 'paid', 'credited'] as $key) {
                fputcsv($stream, [$this->appliedFrom, $this->appliedTo, $key, $data['report'][$key]], ',', '"', '');
            }
            fputcsv($stream, ['date', 'page_views', 'affiliate_clicks', 'links_created', 'registrations'], ',', '"', '');
            foreach ($data['report']['days'] as $date => $row) {
                fputcsv($stream, [$date, $row['views'], $row['clicks'], $row['links'], $row['registrations']], ',', '"', '');
            }
            fputcsv($stream, ['month', 'metric', 'count'], ',', '"', '');
            foreach ($data['archive'] as $period => $rows) {
                foreach ($rows as $row) {
                    fputcsv($stream, [$period, $row->metric, $row->total], ',', '"', '');
                }
            }
            fclose($stream);
        }, 'analytics-'.$this->appliedFrom.'-'.$this->appliedTo.'.csv', ['Cache-Control' => 'private, no-store']);
    }

    private function applyPresetDates(int $days): void
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $this->fromDate = $today->subDays($days - 1)->toDateString();
        $this->toDate = $today->toDateString();
        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        $this->activePreset = $days;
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

        $minDate = $today->startOfMonth()->subMonthsNoOverflow(24);
        if ($from->diffInDays($to) > 365 || $from->lt($minDate)) {
            return 'Chọn tối đa 366 ngày trong 24 tháng gần nhất. Dữ liệu cũ xem trong báo cáo tháng.';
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

    private function detectMatchingPreset(string $fromDate, string $toDate): ?int
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        if ($toDate !== $today->toDateString()) {
            return null;
        }

        foreach (self::ALLOWED_PRESETS as $days) {
            if ($today->subDays($days - 1)->toDateString() === $fromDate) {
                return $days;
            }
        }

        return null;
    }

    /**
     * @return array{views: int, clicks: int, registrations: int, links: int, orders: int, paid: int, credited: int, sources: array<string, int>, pages: array<string, int>, days: array<string, array{views: int, clicks: int, links: int, registrations: int}>}
     */
    private function emptyReport(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $days[$day->toDateString()] = ['views' => 0, 'clicks' => 0, 'links' => 0, 'registrations' => 0];
        }

        return [
            'views' => 0,
            'clicks' => 0,
            'registrations' => 0,
            'links' => 0,
            'orders' => 0,
            'paid' => 0,
            'credited' => 0,
            'sources' => [],
            'pages' => [],
            'days' => $days,
        ];
    }

    /**
     * @param  array<string, array{views: int, clicks: int, links: int, registrations: int}>  $days
     * @return array{
     *     peak: int,
     *     plotLeft: int,
     *     plotRight: int,
     *     plotTop: int,
     *     plotBottom: int,
     *     ticks: list<array{y: int, label: string}>,
     *     polylines: array{views: string, clicks: string, links: string},
     *     points: list<array{date: string, label: string, x: float, hitX: float, hitW: float, views: int, clicks: int, links: int, registrations: int, yViews: float, yClicks: float, yLinks: float}>
     * }
     */
    private function buildChartData(array $days): array
    {
        $plotLeft = 58;
        $plotRight = 628;
        $plotTop = 18;
        $plotBottom = 186;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;

        $viewsCol = array_column($days, 'views');
        $clicksCol = array_column($days, 'clicks');
        $linksCol = array_column($days, 'links');
        $peak = max(1, ...($viewsCol ?: [0]), ...($clicksCol ?: [0]), ...($linksCol ?: [0]));

        $ticks = [];
        foreach ([0 => $peak, 1 => (int) round($peak * 0.75), 2 => (int) round($peak * 0.5), 3 => (int) round($peak * 0.25), 4 => 0] as $i => $tickVal) {
            $ticks[] = [
                'y' => $plotTop + ($i * 42),
                'label' => self::formatCompactTick($tickVal),
            ];
        }

        $count = count($days);
        $step = $count > 1 ? $plotWidth / ($count - 1) : $plotWidth;
        $points = [];
        $polylines = ['views' => [], 'clicks' => [], 'links' => []];

        $index = 0;
        foreach ($days as $date => $row) {
            $x = $count === 1
                ? round($plotLeft + ($plotWidth / 2), 2)
                : round($plotLeft + ($index * $step), 2);

            $hitX = $count === 1 ? (float) $plotLeft : max((float) $plotLeft, round($x - ($step / 2), 2));
            $hitRight = $count === 1 ? (float) $plotRight : min((float) $plotRight, round($x + ($step / 2), 2));
            $hitW = max(1.0, round($hitRight - $hitX, 2));

            $yViews = round($plotBottom - ($plotHeight * $row['views'] / $peak), 2);
            $yClicks = round($plotBottom - ($plotHeight * $row['clicks'] / $peak), 2);
            $yLinks = round($plotBottom - ($plotHeight * $row['links'] / $peak), 2);

            $polylines['views'][] = $x.','.$yViews;
            $polylines['clicks'][] = $x.','.$yClicks;
            $polylines['links'][] = $x.','.$yLinks;

            $parsedDate = $this->parseDate($date);
            $points[] = [
                'date' => $date,
                'label' => $parsedDate ? $parsedDate->format('d/m/Y') : $date,
                'x' => $x,
                'hitX' => $hitX,
                'hitW' => $hitW,
                'views' => (int) $row['views'],
                'clicks' => (int) $row['clicks'],
                'links' => (int) $row['links'],
                'registrations' => (int) $row['registrations'],
                'yViews' => $yViews,
                'yClicks' => $yClicks,
                'yLinks' => $yLinks,
            ];
            $index++;
        }

        return [
            'peak' => $peak,
            'plotLeft' => $plotLeft,
            'plotRight' => $plotRight,
            'plotTop' => $plotTop,
            'plotBottom' => $plotBottom,
            'ticks' => $ticks,
            'polylines' => [
                'views' => implode(' ', $polylines['views']),
                'clicks' => implode(' ', $polylines['clicks']),
                'links' => implode(' ', $polylines['links']),
            ],
            'points' => $points,
        ];
    }
}

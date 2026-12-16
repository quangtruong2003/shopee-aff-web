<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\InternalAnalyticsService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class Analytics extends Page
{
    protected string $view = 'filament.pages.analytics';

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Thống kê tăng trưởng';

    protected static ?string $title = 'Thống kê tăng trưởng';

    public string $fromDate = '';

    public string $toDate = '';

    #[Locked]
    public string $appliedFrom = '';

    #[Locked]
    public string $appliedTo = '';

    #[Locked]
    public ?int $activePreset = 7;

    #[Locked]
    public bool $readyToLoad = false;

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
        $this->initializePresetRange(7);
    }

    public function loadAnalytics(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->readyToLoad = true;
    }

    public function preset(int $days): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($days, [1, 7, 30, 90], true), 422);
        $this->initializePresetRange($days);
        $this->applyRange(keepPreset: true);
    }

    public function applyRange(bool $keepPreset = false): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['fromDate' => ['required', 'date_format:Y-m-d'], 'toDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:fromDate', 'before_or_equal:'.now('Asia/Ho_Chi_Minh')->toDateString()]]);
        $from = CarbonImmutable::parse($this->fromDate, 'Asia/Ho_Chi_Minh');
        $to = CarbonImmutable::parse($this->toDate, 'Asia/Ho_Chi_Minh');
        if ($from->diffInDays($to) > 365 || $from->lt(CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfMonth()->subMonthsNoOverflow(24))) {
            throw ValidationException::withMessages(['fromDate' => 'Chọn tối đa 366 ngày trong 24 tháng gần nhất. Dữ liệu cũ xem trong báo cáo tháng.']);
        }
        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        if (! $keepPreset) {
            $this->activePreset = null;
        }
        $this->readyToLoad = true;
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
                'archive' => collect(),
                'enabled' => $enabled,
                'settingsUrl' => ManageSettings::getUrl(['section' => 'analytics']),
            ];
        }

        $from = CarbonImmutable::parse($this->appliedFrom, 'Asia/Ho_Chi_Minh');
        $to = CarbonImmutable::parse($this->appliedTo, 'Asia/Ho_Chi_Minh');
        $length = (int) $from->diffInDays($to) + 1;
        $analytics = app(InternalAnalyticsService::class);

        return [
            'readyToLoad' => true,
            'report' => $analytics->report($from, $to),
            'previous' => $analytics->report($from->subDays($length), $from->subDay()),
            'labels' => InternalAnalyticsService::LABELS,
            'archive' => $analytics->monthlyReport(),
            'enabled' => $enabled,
            'settingsUrl' => ManageSettings::getUrl(['section' => 'analytics']),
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

    private function initializePresetRange(int $days): void
    {
        $today = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();
        $this->fromDate = $today->subDays($days - 1)->toDateString();
        $this->toDate = $today->toDateString();
        $this->appliedFrom = $this->fromDate;
        $this->appliedTo = $this->toDate;
        $this->activePreset = $days;
    }
}

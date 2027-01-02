<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Services\AdminOverviewService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Throwable;

class OperationsDashboard extends Dashboard
{
    protected static ?string $slug = 'dashboard';

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => self::loadingRegion(),
        );
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminLoadingRegion::overview();
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Tổng quan';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Tổng quan vận hành';

    protected string $view = 'filament.pages.operations-dashboard';

    /** @var list<string> */
    private const ALLOWED_DAYS = ['7', '14', '30', '90'];

    #[Url(except: '30', history: true)]
    public string $days = '30';

    public function mount(): void
    {
        if (! in_array($this->days, self::ALLOWED_DAYS, true)) {
            $this->days = '30';
        }
    }

    public function updatedDays(): void
    {
        if (! in_array($this->days, self::ALLOWED_DAYS, true)) {
            $this->days = '30';
        }
    }

    public function setDays(string $days): void
    {
        $this->days = in_array($days, self::ALLOWED_DAYS, true) ? $days : '30';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeader(): ?View
    {
        return null;
    }

    protected function getViewData(): array
    {
        $days = in_array($this->days, self::ALLOWED_DAYS, true) ? (int) $this->days : 30;
        $now = now()->timezone('Asia/Ho_Chi_Minh');
        $service = app(AdminOverviewService::class);
        $errors = [];

        $work = null;
        try {
            $work = $service->workData();
        } catch (Throwable $exception) {
            report($exception);
            $errors['work'] = 'Không tải được hàng chờ việc cần xử lý.';
        }

        $period = null;
        try {
            $period = $service->periodData($days);
        } catch (Throwable $exception) {
            report($exception);
            $errors['chart'] = 'Không tải được số liệu tiền hoàn theo kỳ.';
        }

        $session = null;
        try {
            $session = $service->sessionStatus();
        } catch (Throwable $exception) {
            report($exception);
            $errors['session'] = 'Không tải được trạng thái phiên Shopee.';
        }

        $serviceRows = null;
        try {
            $serviceRows = $service->serviceStatusRows();
        } catch (Throwable $exception) {
            report($exception);
            $errors['services'] = 'Không tải được trạng thái dịch vụ.';
        }

        $balances = null;
        try {
            $balances = $service->balanceData();
        } catch (Throwable $exception) {
            report($exception);
            $errors['balances'] = 'Không tải được số dư ví thành viên.';
        }

        $quickLinks = [];
        try {
            $quickLinks = $service->quickAccessData();
        } catch (Throwable $exception) {
            report($exception);
        }

        return [
            'range' => (string) $days,
            'updatedAt' => $now->format('H:i'),
            'updatedDate' => $now->format('d/m/Y'),
            'work' => $work,
            'workIsEmpty' => $this->workIsEmpty($work),
            'period' => $period,
            'session' => $session,
            'serviceRows' => $serviceRows,
            'balances' => $balances,
            'quickLinks' => $quickLinks,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $work
     */
    private function workIsEmpty(?array $work): bool
    {
        if (! is_array($work) || ($work['errors'] ?? []) !== []) {
            return false;
        }

        $withdrawals = is_array($work['withdrawals'] ?? null) ? $work['withdrawals'] : null;
        $orders = is_array($work['orders'] ?? null) ? $work['orders'] : null;
        $privacy = is_array($work['privacy'] ?? null) ? $work['privacy'] : null;
        $monetization = is_array($work['monetization'] ?? null) ? $work['monetization'] : null;

        $count = 0;

        if (($withdrawals['accessible'] ?? false) === true) {
            $count += (int) ($withdrawals['pending'] ?? 0);
        }

        if (($orders['accessible'] ?? false) === true) {
            $count += (int) ($orders['ready'] ?? 0);
            $count += (int) ($orders['review'] ?? 0);
            $count += (int) ($orders['clawback'] ?? 0);
        }

        if (($privacy['accessible'] ?? false) === true) {
            $count += (int) ($privacy['open'] ?? 0);
        }

        if (is_array($monetization['vip'] ?? null) && ($monetization['vip']['accessible'] ?? false) === true) {
            $count += (int) ($monetization['vip']['pending'] ?? 0);
        }

        if (is_array($monetization['referrals'] ?? null) && ($monetization['referrals']['accessible'] ?? false) === true) {
            $count += (int) ($monetization['referrals']['flagged_any'] ?? 0);
        }

        return $count === 0;
    }
}

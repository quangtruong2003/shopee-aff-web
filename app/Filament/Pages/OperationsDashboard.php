<?php

namespace App\Filament\Pages;

use App\Filament\Pages\ExecutiveProfit as ProfitDashboardPage;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\Referral;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use App\Services\ExecutiveProfitService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use Throwable;

class OperationsDashboard extends Dashboard
{
    protected static ?string $slug = 'dashboard';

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
        return 'Theo dõi dòng tiền hoàn, hàng chờ rút tiền, cảnh báo truy thu và trạng thái các dịch vụ tích hợp.';
    }

    protected function getViewData(): array
    {
        $days = in_array($this->days, self::ALLOWED_DAYS, true) ? (int) $this->days : 30;
        $today = now()->startOfDay();
        $start = $today->copy()->subDays($days - 1);
        $end = $today->copy()->addDay();

        $daily = WalletTransaction::query()
            ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('DATE(created_at) as day, SUM(amount_vnd) as total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');
        $series = [];
        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $series[] = ['date' => $day->format('d/m'), 'amount' => (int) ($daily[$day->toDateString()] ?? 0)];
        }

        $settings = AppSetting::current();
        $pendingUrl = WithdrawalResource::getUrl('index', ['filters' => ['status' => ['value' => Withdrawal::STATUS_PENDING]]]);
        $withdrawals = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->oldest()
            ->limit(6)
            ->get(['id', 'transfer_code', 'amount_vnd', 'net_amount_vnd', 'created_at']);

        $badges = app(AdminNavigationBadgeService::class);
        $readyOrdersCount = $badges->readyCashbackOrdersCount();
        $openPrivacyCount = $badges->openPrivacyRequestsCount();
        $flaggedReferralsCount = $badges->flaggedReferralsCount();
        $pendingVipCount = $badges->pendingVipSubscriptionsCount();

        $profitService = app(ExecutiveProfitService::class);
        $pnlResult = method_exists($profitService, 'pnlSummary')
            ? $profitService->pnlSummary($start, $today)
            : $profitService->report($start, $today);
        $pnl = is_array($pnlResult['pnl'] ?? null) ? $pnlResult['pnl'] : $pnlResult;
        $executiveProfitUrl = ProfitDashboardPage::getUrl();
        $vipEnabled = $settings->isVipEnabled();
        $referralEnabled = $settings->isReferralEnabled();
        $showMonetizationStrip = $vipEnabled
            || $referralEnabled
            || $flaggedReferralsCount > 0
            || $pendingVipCount > 0;

        return [
            'range' => (string) $days,
            'series' => $series,
            'maxAmount' => max(1, max(array_column($series, 'amount'))),
            'credited' => array_sum(array_column($series, 'amount')),
            'margin' => (int) ($pnl['net_platform_profit_vnd'] ?? 0),
            'pendingUrl' => $pendingUrl,
            'withdrawals' => $withdrawals,
            'withdrawalUrls' => $withdrawals->mapWithKeys(fn (Withdrawal $withdrawal): array => [
                $withdrawal->id => WithdrawalResource::getUrl('view', ['record' => $withdrawal]),
            ]),
            'clawbacks' => CashbackOrder::query()->where('has_clawback', true)->count(),
            'clawbackUrl' => CashbackOrderResource::getUrl('index', ['filters' => ['has_clawback' => ['value' => '1']]]),
            'readyOrdersCount' => $readyOrdersCount,
            'readyOrdersUrl' => CashbackOrderResource::getUrl('index', ['filters' => ['payout_status' => ['value' => CashbackOrder::PAYOUT_READY]]]),
            'openPrivacyCount' => $openPrivacyCount,
            'privacyUrl' => PrivacyRequestResource::getUrl('index'),
            'linkCount' => ConvertedLink::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'linksUrl' => ConvertedLinkResource::getUrl('index'),
            'importUrl' => ImportShopeeReport::getUrl(),
            'lastImport' => ImportBatch::query()->latest('id')->value('created_at'),
            'telegramReady' => $settings->effectiveTelegramBotToken() !== '',
            'telegramUrl' => ManageSettings::getUrl(['section' => 'telegram']),
            'shopeeApiReady' => $settings->isShopeeDataApiConfigured() || $settings->isShopeeOpenApiConfigured(),
            'shopeeUrl' => ManageSettings::getUrl(['section' => 'shopee']),
            'executiveProfitUrl' => $executiveProfitUrl,
            'executiveNetProfit' => (int) ($pnl['net_platform_profit_vnd'] ?? 0),
            'executiveNetMargin' => (float) ($pnl['net_margin_percent'] ?? 0.0),
            'executiveMarginAlert' => (bool) ($pnl['margin_alert'] ?? false),
            'vipEnabled' => $vipEnabled,
            'referralEnabled' => $referralEnabled,
            'showMonetizationStrip' => $showMonetizationStrip,
            'flaggedReferralsCount' => $flaggedReferralsCount,
            'flaggedReferralsUrl' => $this->resolvePeerResourceUrl(
                ReferralResource::class,
                ['filters' => ['fraud_status' => ['value' => Referral::FRAUD_FLAGGED]]],
                $executiveProfitUrl,
            ),
            'pendingVipCount' => $pendingVipCount,
            'pendingVipUrl' => $this->resolvePeerResourceUrl(
                VipSubscriptionResource::class,
                ['filters' => ['status' => ['value' => VipSubscription::STATUS_PENDING_PAYMENT]]],
                $executiveProfitUrl,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function resolvePeerResourceUrl(string $resourceClass, array $parameters, string $fallbackUrl): string
    {
        if (! class_exists($resourceClass) || ! method_exists($resourceClass, 'getUrl')) {
            return $fallbackUrl;
        }

        try {
            return $resourceClass::getUrl('index', $parameters);
        } catch (Throwable) {
            return $fallbackUrl;
        }
    }
}

<?php

namespace App\Filament\Pages;

use App\Filament\Pages\ExecutiveProfit as ProfitDashboardPage;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\ReferralCommission;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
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
        $badges = app(AdminNavigationBadgeService::class);
        $cashbackCounts = AdminNavigationBadgeService::cashbackOrderTabCounts();
        $privacyCounts = AdminNavigationBadgeService::privacyRequestTabCounts();

        $pendingWithdrawalsCount = $badges->pendingWithdrawalsCount();
        $readyOrdersCount = $badges->readyCashbackOrdersCount();
        $reviewOrdersCount = $cashbackCounts['review'];
        $clawbackOrdersCount = $cashbackCounts['clawback'];
        $openPrivacyCount = $badges->openPrivacyRequestsCount();
        $overduePrivacyCount = $privacyCounts['overdue'];
        $flaggedReferralsCount = $badges->flaggedReferralsCount();
        $pendingVipCount = $badges->pendingVipSubscriptionsCount();
        $holdingCommissionsCount = $badges->holdingReferralCommissionsCount();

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
            || $pendingVipCount > 0
            || $holdingCommissionsCount > 0;

        $queue = [
            [
                'key' => 'withdrawals',
                'label' => 'Lệnh rút chờ duyệt',
                'count' => $pendingWithdrawalsCount,
                'unit' => 'lệnh',
                'detail' => $pendingWithdrawalsCount > 0 ? 'Cần kiểm tra thông tin nhận tiền và chuyển khoản' : 'Không có lệnh rút nào đang chờ',
                'url' => $this->resolvePeerResourceUrl(WithdrawalResource::class, ['tab' => 'pending'], '/admin/withdrawals'),
                'tone' => $pendingWithdrawalsCount > 0 ? 'warning' : 'neutral',
                'risk' => null,
            ],
            [
                'key' => 'privacy',
                'label' => 'Yêu cầu dữ liệu đang mở',
                'count' => $openPrivacyCount,
                'unit' => 'yêu cầu',
                'detail' => $openPrivacyCount > 0 ? 'Cần phản hồi trong mốc nội bộ' : 'Không có yêu cầu nào đang mở',
                'url' => $this->resolvePeerResourceUrl(PrivacyRequestResource::class, ['tab' => 'open'], '/admin/privacy-requests'),
                'tone' => $overduePrivacyCount > 0 ? 'danger' : ($openPrivacyCount > 0 ? 'warning' : 'neutral'),
                'risk' => $overduePrivacyCount > 0 ? "{$overduePrivacyCount} quá hạn phản hồi" : null,
                'riskUrl' => $overduePrivacyCount > 0
                    ? $this->resolvePeerResourceUrl(PrivacyRequestResource::class, ['tab' => 'overdue'], '/admin/privacy-requests')
                    : null,
            ],
            [
                'key' => 'clawback',
                'label' => 'Đơn có truy thu',
                'count' => $clawbackOrdersCount,
                'unit' => 'nhóm',
                'detail' => $clawbackOrdersCount > 0 ? 'Cần đối chiếu phần tiền bị thu hồi' : 'Không có đơn nào bị truy thu',
                'url' => $this->resolvePeerResourceUrl(CashbackOrderResource::class, ['tab' => 'clawback'], '/admin/cashback-orders'),
                'tone' => $clawbackOrdersCount > 0 ? 'danger' : 'neutral',
                'risk' => null,
            ],
            [
                'key' => 'orders_ready',
                'label' => 'Chờ xác nhận hoa hồng',
                'count' => $readyOrdersCount,
                'unit' => 'nhóm',
                'detail' => $readyOrdersCount > 0 ? 'Mở khóa phần sản phẩm đủ điều kiện' : 'Không có nhóm đơn nào chờ chốt kỳ',
                'url' => $this->resolvePeerResourceUrl(CashbackOrderResource::class, ['tab' => 'ready'], '/admin/cashback-orders'),
                'tone' => $readyOrdersCount > 0 ? 'info' : 'neutral',
                'risk' => null,
            ],
            [
                'key' => 'orders_review',
                'label' => 'Cần xác minh người nhận',
                'count' => $reviewOrdersCount,
                'unit' => 'nhóm',
                'detail' => $reviewOrdersCount > 0 ? 'Đơn chưa gắn được thành viên hợp lệ' : 'Không có đơn nào cần xác minh',
                'url' => $this->resolvePeerResourceUrl(CashbackOrderResource::class, ['tab' => 'review'], '/admin/cashback-orders'),
                'tone' => $reviewOrdersCount > 0 ? 'warning' : 'neutral',
                'risk' => null,
            ],
        ];

        $monetizationQueue = [];
        if ($referralEnabled || $flaggedReferralsCount > 0) {
            $monetizationQueue[] = [
                'key' => 'referrals',
                'label' => 'Hồ sơ giới thiệu gắn cờ',
                'count' => $flaggedReferralsCount,
                'unit' => 'hồ sơ',
                'detail' => $flaggedReferralsCount > 0 ? 'Cần kiểm duyệt gian lận trước khi mở khóa hoa hồng' : 'Không có hồ sơ giới thiệu cần kiểm duyệt',
                'url' => $this->resolvePeerResourceUrl(ReferralResource::class, ['filters' => ['needs_review' => ['value' => '1']]], $executiveProfitUrl),
                'tone' => $flaggedReferralsCount > 0 ? 'danger' : 'neutral',
                'risk' => null,
            ];
        }
        if ($vipEnabled || $pendingVipCount > 0) {
            $monetizationQueue[] = [
                'key' => 'vip',
                'label' => 'Đơn VIP VietQR chờ xác nhận',
                'count' => $pendingVipCount,
                'unit' => 'đơn',
                'detail' => $pendingVipCount > 0 ? 'Đối soát chuyển khoản trước khi kích hoạt VIP' : 'Không có đơn VIP VietQR chờ xác nhận',
                'url' => $this->resolvePeerResourceUrl(VipSubscriptionResource::class, ['filters' => [
                    'status' => ['value' => VipSubscription::STATUS_PENDING_PAYMENT],
                    'payment_method' => ['value' => VipSubscription::METHOD_VIETQR],
                ]], $executiveProfitUrl),
                'tone' => $pendingVipCount > 0 ? 'warning' : 'neutral',
                'risk' => null,
            ];
        }
        if ($referralEnabled || $holdingCommissionsCount > 0) {
            $monetizationQueue[] = [
                'key' => 'referral_commissions',
                'label' => 'Hoa hồng giới thiệu tạm giữ',
                'count' => $holdingCommissionsCount,
                'unit' => 'khoản',
                'detail' => $holdingCommissionsCount > 0 ? 'Theo dõi thời hạn tạm giữ trước khi mở khóa' : 'Không có khoản hoa hồng giới thiệu tạm giữ',
                'url' => $this->resolvePeerResourceUrl(ReferralCommissionResource::class, ['filters' => [
                    'status' => ['value' => ReferralCommission::STATUS_HOLDING],
                ]], $executiveProfitUrl),
                'tone' => $holdingCommissionsCount > 0 ? 'info' : 'neutral',
                'risk' => null,
            ];
        }

        return [
            'range' => (string) $days,
            'series' => $series,
            'maxAmount' => max(1, max(array_column($series, 'amount'))),
            'credited' => array_sum(array_column($series, 'amount')),
            'margin' => (int) ($pnl['net_platform_profit_vnd'] ?? 0),
            'queue' => $queue,
            'monetizationQueue' => $monetizationQueue,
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
            'showMonetizationStrip' => $showMonetizationStrip,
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

<?php

namespace App\Services;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\ExecutiveProfit;
use App\Filament\Pages\GmailSmtpSettings;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OperationsDashboard;
use App\Filament\Pages\ShopeeApiData;
use App\Filament\Pages\ShopeeBrowserWorker;
use App\Filament\Pages\ShopeeCommissionCheck;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\User;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

class AdminOverviewService
{
    public function __construct(
        private readonly AdminNavigationBadgeService $badges,
    ) {}

    /**
     * @return array{
     *     withdrawals: ?array<string, mixed>,
     *     orders: ?array<string, mixed>,
     *     privacy: ?array<string, mixed>,
     *     monetization: ?array<string, mixed>,
     *     errors: array<string, string>
     * }
     */
    public function workData(): array
    {
        $errors = [];
        $withdrawals = $this->runWorkBlock('withdrawals', fn (): array => $this->withdrawalsWork(), $errors);
        $orders = $this->runWorkBlock('orders', fn (): array => $this->ordersWork(), $errors);
        $privacy = $this->runWorkBlock('privacy', fn (): array => $this->privacyWork(), $errors);
        $monetization = $this->runWorkBlock('monetization', fn (): array => $this->monetizationWork(), $errors);

        return [
            'withdrawals' => $withdrawals,
            'orders' => $orders,
            'privacy' => $privacy,
            'monetization' => $monetization,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function withdrawalsWork(): array
    {
        if (! $this->canViewAny(WithdrawalResource::class)) {
            return [
                'accessible' => false,
                'pending' => 0,
                'gross' => 0,
                'fee' => 0,
                'net' => 0,
                'oldest' => [],
                'pendingUrl' => null,
                'allUrl' => null,
            ];
        }

        $summary = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->selectRaw('COUNT(*) AS total_count, COALESCE(SUM(amount_vnd), 0) AS gross_total, COALESCE(SUM(fee_vnd), 0) AS fee_total, COALESCE(SUM(net_amount_vnd), 0) AS net_total')
            ->first();

        $oldestAt = now();
        $oldest = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(6)
            ->get(['id', 'user_id', 'transfer_code', 'amount_vnd', 'fee_vnd', 'net_amount_vnd', 'created_at'])
            ->map(static function (Withdrawal $withdrawal) use ($oldestAt): array {
                $createdAt = $withdrawal->created_at;
                $waitLabel = $createdAt instanceof CarbonInterface
                    ? $createdAt->locale('vi')->diffForHumans($oldestAt, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2])
                    : '—';

                return [
                    'id' => (int) $withdrawal->id,
                    'transfer_code' => (string) $withdrawal->transfer_code,
                    'member_name' => (string) ($withdrawal->user?->name ?? ''),
                    'amount_vnd' => (int) $withdrawal->amount_vnd,
                    'fee_vnd' => (int) $withdrawal->fee_vnd,
                    'net_amount_vnd' => (int) $withdrawal->net_amount_vnd,
                    'created_label' => $createdAt instanceof CarbonInterface ? $createdAt->format('H:i · d/m') : '—',
                    'wait_label' => $waitLabel,
                    'url' => WithdrawalResource::getUrl('view', ['record' => $withdrawal, 'from' => 'overview']),
                ];
            })
            ->values()
            ->all();

        return [
            'accessible' => true,
            'pending' => (int) ($summary?->getAttribute('total_count') ?? 0),
            'gross' => (int) ($summary?->getAttribute('gross_total') ?? 0),
            'fee' => (int) ($summary?->getAttribute('fee_total') ?? 0),
            'net' => (int) ($summary?->getAttribute('net_total') ?? 0),
            'oldest' => $oldest,
            'pendingUrl' => WithdrawalResource::getUrl('index', ['tab' => 'pending', 'from' => 'overview']),
            'allUrl' => WithdrawalResource::getUrl('index', ['tab' => 'all', 'from' => 'overview']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function ordersWork(): array
    {
        if (! $this->canViewAny(CashbackOrderResource::class)) {
            return [
                'accessible' => false,
                'ready' => 0,
                'ready_products' => 0,
                'ready_amount' => 0,
                'review' => 0,
                'review_products' => 0,
                'clawback' => 0,
                'clawback_products' => 0,
                'clawback_overlap_ready' => 0,
                'urls' => [],
            ];
        }

        $counts = $this->badges->cashbackOrderTabCounts();
        $readyProductsQuery = CashbackOrdersTable::applyGroupPayoutFilter(CashbackOrder::query(), CashbackOrder::PAYOUT_READY);
        $readyProducts = (clone $readyProductsQuery)->count();
        $readyAmount = (int) (clone $readyProductsQuery)->sum('cashback_amount_vnd');
        $reviewProducts = CashbackOrdersTable::applyGroupReviewFilter(CashbackOrder::query())->count();
        $clawbackProducts = CashbackOrdersTable::applyGroupClawbackFilter(CashbackOrder::query())->count();

        $groupKey = CashbackOrder::ownerOrderGroupKeySql();
        $overlap = CashbackOrder::query()
            ->selectRaw($groupKey.' AS owner_key, order_id')
            ->selectRaw(
                'SUM(CASE WHEN payout_status = ? THEN 1 ELSE 0 END) AS ready_items, '
                .'SUM(CASE WHEN has_clawback = 1 THEN 1 ELSE 0 END) AS clawback_items',
                [CashbackOrder::PAYOUT_READY],
            )
            ->groupByRaw($groupKey.', order_id')
            ->get()
            ->filter(static fn ($group): bool => (int) $group->ready_items > 0 && (int) $group->clawback_items > 0)
            ->count();

        return [
            'accessible' => true,
            'ready' => (int) $counts['ready'],
            'ready_products' => (int) $readyProducts,
            'ready_amount' => $readyAmount,
            'review' => (int) $counts['review'],
            'review_products' => (int) $reviewProducts,
            'clawback' => (int) $counts['clawback'],
            'clawback_products' => (int) $clawbackProducts,
            'clawback_overlap_ready' => (int) $overlap,
            'urls' => [
                'ready' => CashbackOrderResource::getUrl('index', ['tab' => 'ready', 'from' => 'overview']),
                'review' => CashbackOrderResource::getUrl('index', ['tab' => 'review', 'from' => 'overview']),
                'clawback' => CashbackOrderResource::getUrl('index', ['tab' => 'clawback', 'from' => 'overview']),
                'all' => CashbackOrderResource::getUrl('index', ['tab' => 'all', 'from' => 'overview']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function privacyWork(): array
    {
        if (! $this->canViewAny(PrivacyRequestResource::class)) {
            return [
                'accessible' => false,
                'open' => 0,
                'overdue' => 0,
                'openUrl' => null,
                'overdueUrl' => null,
            ];
        }

        $counts = $this->badges->privacyRequestTabCounts();

        return [
            'accessible' => true,
            'open' => (int) $counts['open'],
            'overdue' => (int) $counts['overdue'],
            'openUrl' => PrivacyRequestResource::getUrl('index', ['tab' => 'open', 'from' => 'overview']),
            'overdueUrl' => PrivacyRequestResource::getUrl('index', ['tab' => 'overdue', 'from' => 'overview']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function monetizationWork(): array
    {
        $settings = AppSetting::current();
        $vipEnabled = $settings->isVipEnabled();
        $referralEnabled = $settings->isReferralEnabled();

        $vipAccessible = $this->canViewAny(VipSubscriptionResource::class);
        $referralAccessible = $this->canViewAny(ReferralResource::class);

        $vipCount = $vipAccessible ? (int) $this->badges->vipTabCounts()['pending_vietqr'] : 0;
        $vipPendingAmount = $vipAccessible
            ? (int) VipSubscription::query()
                ->where('payment_method', VipSubscription::METHOD_VIETQR)
                ->where('status', VipSubscription::STATUS_PENDING_PAYMENT)
                ->sum('price_vnd')
            : 0;
        $referralCounts = $referralAccessible
            ? $this->badges->referralTabCounts()
            : ['all' => 0, 'fraud_flagged' => 0, 'status_flagged' => 0, 'flagged_any' => 0];

        $vipVisible = $vipAccessible && ($vipEnabled || $vipCount > 0);
        $referralVisible = $referralAccessible && (
            $referralEnabled
            || (int) $referralCounts['flagged_any'] > 0
            || (int) $referralCounts['fraud_flagged'] > 0
            || (int) $referralCounts['status_flagged'] > 0
        );

        return [
            'visible' => $vipVisible || $referralVisible,
            'vipEnabled' => $vipEnabled,
            'referralEnabled' => $referralEnabled,
            'vip' => [
                'accessible' => $vipAccessible,
                'visible' => $vipVisible,
                'pending' => $vipCount,
                'pending_amount' => $vipPendingAmount,
                'url' => $vipVisible
                    ? VipSubscriptionResource::getUrl('index', ['tab' => 'pending_vietqr', 'from' => 'overview'])
                    : null,
            ],
            'referrals' => [
                'accessible' => $referralAccessible,
                'visible' => $referralVisible,
                'fraud_flagged' => (int) $referralCounts['fraud_flagged'],
                'status_flagged' => (int) $referralCounts['status_flagged'],
                'flagged_any' => (int) $referralCounts['flagged_any'],
                'urls' => $referralVisible ? [
                    'fraud_flagged' => ReferralResource::getUrl('index', ['tab' => 'fraud_flagged', 'from' => 'overview']),
                    'status_flagged' => ReferralResource::getUrl('index', ['tab' => 'status_flagged', 'from' => 'overview']),
                    'flagged_any' => ReferralResource::getUrl('index', ['tab' => 'flagged_any', 'from' => 'overview']),
                    'all' => ReferralResource::getUrl('index', ['tab' => 'all', 'from' => 'overview']),
                ] : [],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function periodData(int $days): array
    {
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
            $series[] = [
                'date' => $day->format('d/m'),
                'amount' => (int) ($daily[$day->toDateString()] ?? 0),
            ];
        }

        $profitService = app(ExecutiveProfitService::class);
        $pnlResult = method_exists($profitService, 'pnlSummary')
            ? $profitService->pnlSummary($start, $today)
            : $profitService->report($start, $today);
        $pnl = is_array($pnlResult['pnl'] ?? null) ? $pnlResult['pnl'] : $pnlResult;

        $linkDaily = ConvertedLink::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');

        $linkSeries = [];
        foreach ($series as $index => $day) {
            $dayObj = $start->copy()->addDays($index);
            $linkSeries[] = [
                'date' => $day['date'],
                'amount' => (int) ($linkDaily[$dayObj->toDateString()] ?? 0),
            ];
        }

        $credited = array_sum(array_column($series, 'amount'));
        $maxAmount = max(1, max(array_column($series, 'amount')));
        $linkMax = max(1, max(array_column($linkSeries, 'amount')));
        $linkTotal = array_sum(array_column($linkSeries, 'amount'));
        $profitResource = ExecutiveProfit::class;

        return [
            'range' => (string) $days,
            'series' => $series,
            'linkSeries' => $linkSeries,
            'maxAmount' => $maxAmount,
            'linkMax' => $linkMax,
            'credited' => $credited,
            'linkCount' => $linkTotal,
            'rangeLabel' => $start->format('d/m').' – '.$today->format('d/m/Y'),
            'executiveNetProfit' => (int) ($pnl['net_platform_profit_vnd'] ?? 0),
            'executiveNetMargin' => (float) ($pnl['net_margin_percent'] ?? 0.0),
            'executiveMarginAlert' => (bool) ($pnl['margin_alert'] ?? false),
            'linksUrl' => ConvertedLinkResource::getUrl('index'),
            'importUrl' => ImportShopeeReport::getUrl(),
            'analyticsUrl' => Analytics::getUrl(),
            'executiveProfitUrl' => $profitResource::getUrl(),
            'dashboardUrl' => OperationsDashboard::getUrl(),
        ];
    }

    /**
     * @return array{available: int, held: int, pending_reconciliation: int, ledgerUrl: ?string}
     */
    public function balanceData(): array
    {
        $available = (int) User::query()->where('is_admin', false)->sum('available_balance');
        $held = (int) Withdrawal::query()->where('status', Withdrawal::STATUS_PENDING)->sum('amount_vnd');
        $pending = (int) CashbackOrder::query()
            ->whereIn('payout_status', [CashbackOrder::PAYOUT_PENDING, CashbackOrder::PAYOUT_READY])
            ->selectRaw('COALESCE(SUM(CASE WHEN cashback_amount_vnd > unlocked_amount_vnd THEN cashback_amount_vnd - unlocked_amount_vnd ELSE 0 END), 0) AS total')
            ->value('total');

        $ledgerUrl = null;
        try {
            $ledgerResource = WalletTransactionResource::class;
            if ($this->canViewAny($ledgerResource)) {
                $ledgerUrl = $ledgerResource::getUrl('index');
            }
        } catch (Throwable) {
            $ledgerUrl = null;
        }

        return [
            'available' => $available,
            'held' => $held,
            'pending_reconciliation' => $pending,
            'ledgerUrl' => $ledgerUrl,
        ];
    }

    /**
     * @return list<array{key: string, label: string, value: string, tone: string, url: ?string, action_label: ?string}>
     */
    public function serviceStatusRows(): array
    {
        $session = $this->sessionStatus();
        $integrations = collect($this->integrationsData())->keyBy('key');
        $telemetry = AppSetting::current()->orderSyncTelemetry();
        $lastSyncAt = $this->formatMetaTime($telemetry['last_run_at'] ?? null);
        $lastSyncStatus = (string) ($telemetry['last_status'] ?? '');
        $lastImport = $this->lastImportData();

        $sessionTone = match ($session['state']) {
            'healthy' => 'ok',
            'reauth' => 'attn',
            'temp_error' => 'err',
            default => 'neutral',
        };
        $sessionValue = match ($session['state']) {
            'reauth' => 'Cần đăng nhập',
            'temp_error' => 'Lỗi tạm thời',
            'healthy' => 'Hoạt động',
            'unconfigured' => 'Chưa cấu hình',
            default => 'Chưa kiểm tra',
        };

        $integrationRow = static function (string $key, string $label) use ($integrations): array {
            $item = $integrations->get($key);
            $status = (string) ($item['status'] ?? 'Chưa cấu hình');
            $tone = str_contains($status, 'Lỗi') ? 'err'
                : ($status === 'Đã kiểm tra' ? 'ok'
                    : ($status === 'Đã cấu hình' ? 'neutral' : 'neutral'));

            return [
                'key' => $key,
                'label' => $label,
                'value' => $status,
                'tone' => $tone,
                'url' => $item['url'] ?? null,
                'action_label' => null,
            ];
        };

        if ($lastSyncAt !== null) {
            $syncValue = $lastSyncStatus === 'error' ? 'Chưa tải được' : $lastSyncAt;
            $syncShortValue = $lastSyncStatus === 'error' ? 'Chưa tải được' : $this->formatFriendlyTime($telemetry['last_run_at'] ?? null, true);
            $syncTone = $lastSyncStatus === 'error' ? 'err' : 'neutral';
        } elseif (($lastImport['exists'] ?? false) === true) {
            $syncValue = (string) ($lastImport['at'] ?? '—');
            $syncShortValue = $syncValue;
            $syncTone = 'neutral';
        } else {
            $syncValue = 'Chưa có dữ liệu';
            $syncShortValue = $syncValue;
            $syncTone = 'neutral';
        }

        return [
            [
                'key' => 'shopee-portal',
                'label' => 'Shopee Portal',
                'value' => $sessionValue,
                'tone' => $sessionTone,
                'url' => $session['worker_url'],
                'action_label' => 'Xem kết nối Shopee',
            ],
            $integrationRow('shopee', 'Shopee API'),
            $integrationRow('telegram', 'Telegram'),
            [
                'key' => 'last-sync',
                'label' => 'Đồng bộ gần nhất',
                'value' => $syncValue,
                'short_value' => $syncShortValue,
                'tone' => $syncTone,
                'url' => null,
                'action_label' => null,
            ],
        ];
    }

    /**
     * @return list<array{label: string, url: string, icon: string, attributes: array<string, string>}>
     */
    public function quickAccessData(): array
    {
        $links = [];
        $add = function (string $label, string $resourceOrPage, string $icon = 'heroicon-o-arrow-up-right', array $attributes = []) use (&$links): void {
            try {
                if (! class_exists($resourceOrPage)) {
                    return;
                }
                $canView = method_exists($resourceOrPage, 'canViewAny')
                    ? (bool) $resourceOrPage::canViewAny()
                    : (method_exists($resourceOrPage, 'canAccess') ? (bool) $resourceOrPage::canAccess() : true);
                if (! $canView) {
                    return;
                }
                $url = $resourceOrPage::getUrl();
                if (is_string($url) && $url !== '') {
                    $links[] = ['label' => $label, 'url' => $url, 'icon' => $icon, 'attributes' => $attributes];
                }
            } catch (Throwable) {
                // Skip links the current admin cannot resolve.
            }
        };

        $add('Import & Đồng bộ đơn', ImportShopeeReport::class, 'heroicon-o-arrow-up-tray', ImportShopeeReport::loadingRegion()->navigationAttributes());
        $add('Kiểm tra hoa hồng', ShopeeCommissionCheck::class, 'heroicon-o-magnifying-glass');
        $add('API & Dữ liệu Shopee', ShopeeApiData::class, 'heroicon-o-cloud');
        $add('Thành viên', UserResource::class, 'heroicon-o-users', UsersTable::loadingRegion()->navigationAttributes());
        $add('Báo cáo lợi nhuận', ExecutiveProfit::class, 'heroicon-o-chart-bar');

        return $links;
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionStatus(): array
    {
        $settings = AppSetting::current();
        $meta = $settings->shopeePortalCookieMeta();
        $rawStatus = strtolower(trim((string) ($meta['status'] ?? '')));
        $hasCookie = $settings->hasShopeePortalCookie();
        $rawCheckedAt = $meta['last_checked_at'] ?? $meta['last_success_at'] ?? $meta['updated_at'] ?? null;
        $checkedAt = $this->formatMetaTime($rawCheckedAt);
        $checkedTime = $this->formatFriendlyTime($rawCheckedAt, false);
        $code = $this->safeErrorCode($meta['last_error_code'] ?? null);
        $codeSuffix = $code !== null ? " ({$code})" : '';

        $reauthStatuses = ['needs_login', 'login_required', 'cookie_expired', 'account_mismatch', 'csrf_invalid', 'unauthenticated', 'expired', 'reauth_required', 'verification_required'];
        $tempErrorStatuses = ['error', 'forbidden', 'rate_limited', 'blocked', 'timeout', 'network_error', 'server_error', 'failed'];
        $healthyStatuses = ['ready', 'ok', 'verified', 'active', 'success'];

        if (! $hasCookie && ($rawStatus === 'unconfigured' || $rawStatus === '')) {
            $state = 'unconfigured';
            $label = 'Chưa cấu hình phiên';
            $tone = 'neutral';
            $detail = 'Chưa lưu phiên Shopee để đối soát link và hoa hồng. Mở Shopee Browser Worker khi cần thiết lập.';
        } elseif (in_array($rawStatus, $reauthStatuses, true)) {
            $state = 'reauth';
            $label = 'Cần đăng nhập lại';
            $tone = 'danger';
            $detail = match ($rawStatus) {
                'cookie_expired' => 'Phiên đăng nhập Shopee đã hết hạn.',
                'account_mismatch' => 'Tài khoản Shopee trên phiên không khớp cấu hình hiện tại.',
                'csrf_invalid' => 'Mã xác thực phiên Shopee không còn hợp lệ.',
                default => 'Phiên đăng nhập Shopee cần được làm mới.',
            };
        } elseif (in_array($rawStatus, $tempErrorStatuses, true)) {
            $state = 'temp_error';
            $label = 'Lỗi kiểm tra tạm thời';
            $tone = 'warning';
            $detail = 'Lần kiểm tra gần nhất không hoàn tất'.$codeSuffix.'. Có thể thử lại từ Shopee Browser Worker.';
        } elseif (in_array($rawStatus, $healthyStatuses, true)) {
            $state = 'healthy';
            $label = 'Đang hoạt động';
            $tone = 'success';
            $detail = 'Lần kiểm tra gần nhất thành công, không cần can thiệp.';
        } else {
            $state = 'unknown';
            $label = 'Chưa kiểm tra';
            $tone = 'neutral';
            $detail = $hasCookie
                ? 'Đã lưu phiên Shopee nhưng chưa có kết quả kiểm tra gần nhất.'
                : 'Chưa có kết quả kiểm tra phiên Shopee gần nhất.';
        }

        return [
            'state' => $state,
            'label' => $label,
            'tone' => $tone,
            'checked_at' => $checkedAt,
            'checked_time' => $checkedTime,
            'detail' => $detail,
            'worker_url' => ShopeeBrowserWorker::getUrl(),
        ];
    }

    /**
     * @return list<array{key: string, name: string, status: string, tone: string, note: string, link_label: string, url: string}>
     */
    public function integrationsData(): array
    {
        $settings = AppSetting::current();
        $items = [];

        $telegramConfigured = $settings->effectiveTelegramBotToken() !== '';
        $telegramUsername = $settings->effectiveTelegramBotUsername();
        $telegramNote = ! $telegramConfigured
            ? 'Chưa cấu hình Bot Telegram nhận thông báo.'
            : ($telegramUsername !== null
                ? "Bot @{$telegramUsername} đã cấu hình · chưa có xác nhận kiểm tra gần nhất."
                : 'Đã cấu hình Bot Telegram · chưa có xác nhận kiểm tra gần nhất.');
        $items[] = [
            'key' => 'telegram',
            'name' => 'Bot Telegram',
            'status' => $telegramConfigured ? 'Đã cấu hình' : 'Chưa cấu hình',
            'tone' => $telegramConfigured ? 'success' : 'neutral',
            'note' => $telegramNote,
            'link_label' => 'Cấu hình Telegram',
            'url' => ManageSettings::getUrl(['section' => 'telegram']),
        ];

        $shopeeConfigured = $settings->isShopeeDataApiConfigured() || $settings->isShopeeOpenApiConfigured();
        $telemetry = $settings->orderSyncTelemetry();
        $lastSyncStatus = (string) ($telemetry['last_status'] ?? '');
        $lastSyncAt = $this->formatMetaTime($telemetry['last_run_at'] ?? null);
        $shopeeVerified = $shopeeConfigured && in_array($lastSyncStatus, ['ok', 'empty'], true) && $lastSyncAt !== null;
        $shopeeSyncError = $shopeeConfigured && $lastSyncStatus === 'error';
        $shopeeNote = match (true) {
            ! $shopeeConfigured => 'Chưa cấu hình khóa API dữ liệu Shopee.',
            $shopeeSyncError => 'Lần đồng bộ gần nhất thất bại'.$this->formatErrorCodeSuffix($telemetry['last_error_code'] ?? null).'.',
            $shopeeVerified => "Đồng bộ gần nhất lúc {$lastSyncAt}.",
            default => 'Đã cấu hình khóa API · chưa có lần đồng bộ thành công gần đây.',
        };
        $items[] = [
            'key' => 'shopee',
            'name' => 'API Shopee & AddLiveTag',
            'status' => ! $shopeeConfigured
                ? 'Chưa cấu hình'
                : ($shopeeVerified ? 'Đã kiểm tra' : ($shopeeSyncError ? 'Đã cấu hình · Lỗi đồng bộ' : 'Đã cấu hình')),
            'tone' => $shopeeSyncError ? 'warning' : ($shopeeVerified ? 'success' : 'neutral'),
            'note' => $shopeeNote,
            'link_label' => 'Cấu hình API Shopee',
            'url' => ManageSettings::getUrl(['section' => 'shopee']),
        ];

        try {
            $smtpStatus = app(GmailSmtp::class)->status();
        } catch (Throwable) {
            $smtpStatus = null;
        }
        $smtpConfigured = is_array($smtpStatus) && filled($smtpStatus['email'] ?? null);
        $smtpVerifiedAt = $smtpConfigured ? $this->formatMetaTime($smtpStatus['accepted_at'] ?? null) : null;
        $items[] = [
            'key' => 'gmail',
            'name' => 'Email SMTP',
            'status' => ! $smtpConfigured
                ? 'Chưa cấu hình'
                : ($smtpVerifiedAt !== null ? 'Đã kiểm tra' : 'Đã cấu hình'),
            'tone' => $smtpVerifiedAt !== null ? 'success' : 'neutral',
            'note' => ! $smtpConfigured
                ? 'Chưa cấu hình hộp thư gửi email giao dịch.'
                : ($smtpVerifiedAt !== null
                    ? "Gửi thử thành công lúc {$smtpVerifiedAt}."
                    : 'Đã cấu hình hộp thư · chưa có xác nhận gửi thử.'),
            'link_label' => 'Cấu hình Email SMTP',
            'url' => GmailSmtpSettings::getUrl(),
        ];

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastImportData(): array
    {
        $batch = ImportBatch::query()
            ->latest('id')
            ->first(['id', 'filename', 'total_rows', 'created_at']);

        return [
            'exists' => $batch !== null,
            'label' => $batch !== null && filled($batch->filename) ? (string) $batch->filename : 'Chưa có báo cáo nhập',
            'at' => $batch?->created_at !== null
                ? $batch->created_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
                : null,
            'count' => $batch !== null ? (int) $batch->total_rows : 0,
            'url' => ImportShopeeReport::getUrl(),
        ];
    }

    /**
     * @return list<array{label: string, url: string, icon: string}>
     */
    public function toolsData(): array
    {
        return [
            ['label' => 'Shopee Browser Worker', 'url' => ShopeeBrowserWorker::getUrl(), 'icon' => 'heroicon-o-globe-alt'],
            ['label' => 'Kiểm tra hoa hồng', 'url' => ShopeeCommissionCheck::getUrl(), 'icon' => 'heroicon-o-magnifying-glass'],
            ['label' => 'API & Dữ liệu Shopee', 'url' => ShopeeApiData::getUrl(), 'icon' => 'heroicon-o-cloud'],
            ['label' => 'Nhập báo cáo Shopee', 'url' => ImportShopeeReport::getUrl(), 'icon' => 'heroicon-o-arrow-up-tray'],
            ['label' => 'Cài đặt hệ thống', 'url' => ManageSettings::getUrl(), 'icon' => 'heroicon-o-cog-6-tooth'],
        ];
    }

    private function formatMetaTime(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y');
        } catch (Throwable) {
            return null;
        }
    }

    private function formatFriendlyTime(mixed $value, bool $withRelativeDay): ?string
    {
        if ($value instanceof CarbonInterface) {
            $carbon = $value->timezone('Asia/Ho_Chi_Minh');
        } elseif (is_string($value) && trim($value) !== '') {
            try {
                $carbon = Carbon::parse($value)->timezone('Asia/Ho_Chi_Minh');
            } catch (Throwable) {
                return null;
            }
        } else {
            return null;
        }

        $today = now()->timezone('Asia/Ho_Chi_Minh')->startOfDay();
        if ($carbon->betweenIncluded($today, $today->copy()->endOfDay())) {
            return $withRelativeDay ? $carbon->format('H:i').' hôm nay' : $carbon->format('H:i');
        }

        if ($carbon->betweenIncluded($today->copy()->subDay(), $today->copy()->subSecond())) {
            return $withRelativeDay ? $carbon->format('H:i').' hôm qua' : $carbon->format('H:i · d/m');
        }

        return $carbon->format('H:i · d/m/Y');
    }

    private function safeErrorCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $code = trim($value);

        return preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code) === 1 ? $code : null;
    }

    private function formatErrorCodeSuffix(mixed $value): string
    {
        $code = $this->safeErrorCode($value);

        return $code !== null ? " ({$code})" : '';
    }

    private function canViewAny(string $resourceClass): bool
    {
        if (! class_exists($resourceClass) || ! method_exists($resourceClass, 'canViewAny')) {
            return false;
        }

        try {
            return (bool) $resourceClass::canViewAny();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     * @param  array<string, string>  $errors
     * @return ?array<string, mixed>
     */
    private function runWorkBlock(string $key, callable $callback, array &$errors): ?array
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            report($exception);
            $errors[$key] = 'Không tải được dữ liệu phần này.';

            return null;
        }
    }
}

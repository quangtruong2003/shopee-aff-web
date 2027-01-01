<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\BudgetBucket;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\Referral;
use App\Models\ReferralClick;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExecutiveProfitService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const TOP_REFERRERS_LIMIT = 15;

    /**
     * Builds the full integer-VND executive P&L waterfall, liability monitor,
     * top profitable referrers leaderboard, 8-step conversion funnel, and daily chart series.
     *
     * @return array{
     *     range: array{start: string, end: string, days: int},
     *     pnl: array{
     *         shopee_gmv_vnd: int,
     *         shopee_net_commission_vnd: int,
     *         guest_100pct_commission_vnd: int,
     *         cash_vip_revenue_vnd: int,
     *         withdrawal_fee_revenue_vnd: int,
     *         gross_platform_revenue_vnd: int,
     *         buyer_base_cashback_vnd: int,
     *         buyer_boost_cost_vnd: int,
     *         referral_commission_cost_vnd: int,
     *         promo_mission_bonus_cost_vnd: int,
     *         clawbacks_recovered_vnd: int,
     *         total_incentive_cost_vnd: int,
     *         net_platform_profit_vnd: int,
     *         net_margin_percent: float,
     *         min_margin_target_percent: int,
     *         alert_threshold_percent: int,
     *         margin_alert: bool
     *     },
     *     liability: array{
     *         pending_balance_vnd: int,
     *         available_balance_vnd: int,
     *         pending_withdrawals_vnd: int,
     *         referral_holding_vnd: int,
     *         promo_daily_spent_vnd: int,
     *         promo_daily_cap_vnd: int,
     *         missions_daily_spent_vnd: int,
     *         missions_daily_cap_vnd: int,
     *         vip_active_count: int,
     *         flagged_referrals_count: int,
     *         frozen_referrers_count: int
     *     },
     *     top_referrers: list<array{
     *         id: int,
     *         user_id: int,
     *         name: string,
     *         email: ?string,
     *         referral_code: string,
     *         tier: string,
     *         tier_label: string,
     *         frozen: bool,
     *         clicks: int,
     *         signups: int,
     *         qualified: int,
     *         referred_gmv: int,
     *         referred_net_commission: int,
     *         referred_base_cashback: int,
     *         referred_boost: int,
     *         referral_payout: int,
     *         net_profit_contributed: int,
     *         flagged_count: int
     *     }>,
     *     funnel: array{
     *         page_views: int,
     *         referral_clicks: int,
     *         signups_total: int,
     *         signups_referred: int,
     *         first_link_converted: int,
     *         verified_orders: int,
     *         unlocked_orders: int,
     *         vip_or_first_withdrawal: int,
     *         steps: list<array{
     *             key: string,
     *             label: string,
     *             count: int,
     *             conversion_rate_percent: ?float
     *         }>
     *     },
     *     daily_series: list<array{
     *         date: string,
     *         label: string,
     *         gmv_vnd: int,
     *         revenue_vnd: int,
     *         cost_vnd: int,
     *         net_profit_vnd: int
     *     }>
     * }
     */
    public function report(CarbonInterface $start, CarbonInterface $end): array
    {
        $settings = AppSetting::current();
        [$rangeStartLocal, $rangeEndLocal, $rangeStartStr, $rangeEndStr, $startDateStr, $endDateStr] = $this->normalizeRange($start, $end);
        $orderMorphClass = (new CashbackOrder)->getMorphClass();

        $pnl = $this->buildPnlWaterfall($settings, $rangeStartStr, $rangeEndStr, $orderMorphClass);
        $liability = $this->buildLiabilityMonitor($settings);
        $topReferrers = $this->buildTopReferrers($rangeStartStr, $rangeEndStr);
        $funnel = $this->buildConversionFunnel($rangeStartStr, $rangeEndStr, $startDateStr, $endDateStr);
        $dailySeries = $this->buildDailySeries($rangeStartLocal, $rangeEndLocal, $rangeStartStr, $rangeEndStr, $orderMorphClass);

        return [
            'range' => [
                'start' => $startDateStr,
                'end' => $endDateStr,
                'days' => count($dailySeries),
            ],
            'pnl' => $pnl,
            'liability' => $liability,
            'top_referrers' => $topReferrers,
            'funnel' => $funnel,
            'core_funnel' => $funnel['core_funnel'],
            'referral_funnel' => $funnel['referral_funnel'],
            'daily_series' => $dailySeries,
        ];
    }

    /**
     * Lightweight P&L-only summary (~5 aggregate queries) for OperationsDashboard,
     * avoiding the full 22-query report when only net profit & margin KPIs are needed.
     *
     * @return array{
     *     shopee_gmv_vnd: int,
     *     shopee_net_commission_vnd: int,
     *     guest_100pct_commission_vnd: int,
     *     cash_vip_revenue_vnd: int,
     *     withdrawal_fee_revenue_vnd: int,
     *     gross_platform_revenue_vnd: int,
     *     buyer_base_cashback_vnd: int,
     *     buyer_boost_cost_vnd: int,
     *     referral_commission_cost_vnd: int,
     *     promo_mission_bonus_cost_vnd: int,
     *     clawbacks_recovered_vnd: int,
     *     total_incentive_cost_vnd: int,
     *     net_platform_profit_vnd: int,
     *     net_margin_percent: float,
     *     min_margin_target_percent: int,
     *     alert_threshold_percent: int,
     *     margin_alert: bool
     * }
     */
    public function pnlSummary(CarbonInterface $start, CarbonInterface $end): array
    {
        $settings = AppSetting::current();
        [, , $rangeStartStr, $rangeEndStr] = $this->normalizeRange($start, $end);
        $orderMorphClass = (new CashbackOrder)->getMorphClass();

        return $this->buildPnlWaterfall($settings, $rangeStartStr, $rangeEndStr, $orderMorphClass);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string, 3: string, 4: string, 5: string}
     */
    private function normalizeRange(CarbonInterface $start, CarbonInterface $end): array
    {
        $rangeStartLocal = CarbonImmutable::instance($start)->setTimezone(self::TIMEZONE)->startOfDay();
        $rangeEndLocal = CarbonImmutable::instance($end)->setTimezone(self::TIMEZONE)->endOfDay();

        if ($rangeEndLocal->lt($rangeStartLocal)) {
            [$rangeStartLocal, $rangeEndLocal] = [
                $rangeEndLocal->startOfDay(),
                $rangeStartLocal->endOfDay(),
            ];
        }

        $appTz = (string) config('app.timezone', self::TIMEZONE);
        $rangeStart = $rangeStartLocal->setTimezone($appTz);
        $rangeEnd = $rangeEndLocal->setTimezone($appTz);

        return [
            $rangeStartLocal,
            $rangeEndLocal,
            $rangeStart->toDateTimeString(),
            $rangeEnd->toDateTimeString(),
            $rangeStartLocal->toDateString(),
            $rangeEndLocal->toDateString(),
        ];
    }

    /**
     * Generates CSV-ready rows (header + daily series + summary total) for executive financial export.
     *
     * @return list<list<string|int|float>>
     */
    public function exportCsvRows(CarbonInterface $start, CarbonInterface $end): array
    {
        $report = $this->report($start, $end);

        $rows = [
            [
                'Ngày',
                'GMV Shopee (VND)',
                'Doanh thu gộp (VND)',
                'Tổng chi phí ưu đãi (VND)',
                'Lợi nhuận ròng (VND)',
                'Biên lợi nhuận (%)',
            ],
        ];

        foreach ($report['daily_series'] as $day) {
            $margin = $day['revenue_vnd'] > 0
                ? round(($day['net_profit_vnd'] * 100) / $day['revenue_vnd'], 1)
                : 0.0;

            $rows[] = [
                $day['date'],
                $day['gmv_vnd'],
                $day['revenue_vnd'],
                $day['cost_vnd'],
                $day['net_profit_vnd'],
                $margin,
            ];
        }

        $pnl = $report['pnl'];
        $rows[] = [
            'TỔNG CỘNG',
            $pnl['shopee_gmv_vnd'],
            $pnl['gross_platform_revenue_vnd'],
            $pnl['total_incentive_cost_vnd'],
            $pnl['net_platform_profit_vnd'],
            $pnl['net_margin_percent'],
        ];

        return $rows;
    }

    /**
     * @return array{
     *     shopee_gmv_vnd: int,
     *     shopee_net_commission_vnd: int,
     *     guest_100pct_commission_vnd: int,
     *     cash_vip_revenue_vnd: int,
     *     withdrawal_fee_revenue_vnd: int,
     *     gross_platform_revenue_vnd: int,
     *     buyer_base_cashback_vnd: int,
     *     buyer_boost_cost_vnd: int,
     *     referral_commission_cost_vnd: int,
     *     promo_mission_bonus_cost_vnd: int,
     *     clawbacks_recovered_vnd: int,
     *     total_incentive_cost_vnd: int,
     *     net_platform_profit_vnd: int,
     *     net_margin_percent: float,
     *     min_margin_target_percent: int,
     *     alert_threshold_percent: int,
     *     margin_alert: bool
     * }
     */
    private function buildPnlWaterfall(
        AppSetting $settings,
        string $rangeStartStr,
        string $rangeEndStr,
        string $orderMorphClass,
    ): array {
        $orderStats = CashbackOrder::query()
            ->toBase()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->whereRaw('((ordered_at >= ? AND ordered_at <= ?) OR (ordered_at IS NULL AND created_at >= ? AND created_at <= ?))', [$rangeStartStr, $rangeEndStr, $rangeStartStr, $rangeEndStr])
            ->selectRaw('COALESCE(SUM(order_amount_vnd), 0) as shopee_gmv_vnd')
            ->selectRaw('COALESCE(SUM(net_commission_vnd), 0) as shopee_net_commission_vnd')
            ->selectRaw('COALESCE(SUM(CASE WHEN user_id IS NULL THEN net_commission_vnd ELSE 0 END), 0) as guest_100pct_commission_vnd')
            ->selectRaw('COALESCE(SUM(cashback_amount_vnd), 0) as buyer_base_cashback_vnd')
            ->selectRaw('COALESCE(SUM(boost_amount_vnd), 0) as buyer_boost_cost_vnd')
            ->first();

        $shopeeGmvVnd = (int) ($orderStats->shopee_gmv_vnd ?? 0);
        $shopeeNetCommissionVnd = (int) ($orderStats->shopee_net_commission_vnd ?? 0);
        $guest100pctCommissionVnd = (int) ($orderStats->guest_100pct_commission_vnd ?? 0);
        $buyerBaseCashbackVnd = (int) ($orderStats->buyer_base_cashback_vnd ?? 0);
        $buyerBoostCostVnd = (int) ($orderStats->buyer_boost_cost_vnd ?? 0);

        $cashVipRevenueVnd = (int) VipSubscription::query()
            ->where('payment_method', VipSubscription::METHOD_VIETQR)
            ->whereIn('status', [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED])
            ->whereRaw('COALESCE(approved_at, starts_at, created_at) >= ? AND COALESCE(approved_at, starts_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr])
            ->sum('paid_amount_vnd');

        $withdrawalFeeRevenueVnd = (int) Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PAID)
            ->whereRaw('COALESCE(processed_at, created_at) >= ? AND COALESCE(processed_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr])
            ->sum('fee_vnd');

        $grossPlatformRevenueVnd = $shopeeNetCommissionVnd + $cashVipRevenueVnd + $withdrawalFeeRevenueVnd;

        $referralCommissionCostVnd = (int) ReferralCommission::query()
            ->where('status', '!=', ReferralCommission::STATUS_REVERSED)
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->sum('commission_vnd');

        $walletTotals = WalletTransaction::query()
            ->toBase()
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->whereIn('type', [
                WalletTransaction::TYPE_PROMO_BONUS_CREDIT,
                WalletTransaction::TYPE_PROMO_BONUS_REVERSE,
                WalletTransaction::TYPE_CLAWBACK_DEDUCT,
                WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT,
            ])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type = ? AND (reference_type IS NULL OR reference_type != ?) THEN amount_vnd ELSE 0 END), 0) as promo_credits',
                [WalletTransaction::TYPE_PROMO_BONUS_CREDIT, $orderMorphClass],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type = ? AND (reference_type IS NULL OR reference_type != ?) THEN ABS(amount_vnd) ELSE 0 END), 0) as promo_reversals',
                [WalletTransaction::TYPE_PROMO_BONUS_REVERSE, $orderMorphClass],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type IN (?, ?) THEN ABS(amount_vnd) ELSE 0 END), 0) as clawbacks_recovered',
                [WalletTransaction::TYPE_CLAWBACK_DEDUCT, WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT],
            )
            ->first();

        $promoCredits = (int) ($walletTotals->promo_credits ?? 0);
        $promoReversals = (int) ($walletTotals->promo_reversals ?? 0);
        $promoMissionBonusCostVnd = max(0, $promoCredits - $promoReversals);
        $clawbacksRecoveredVnd = (int) ($walletTotals->clawbacks_recovered ?? 0);

        $totalIncentiveCostVnd = max(
            0,
            $buyerBaseCashbackVnd
            + $buyerBoostCostVnd
            + $referralCommissionCostVnd
            + $promoMissionBonusCostVnd,
        );

        $netPlatformProfitVnd = $grossPlatformRevenueVnd - $totalIncentiveCostVnd;
        $netMarginPercent = $grossPlatformRevenueVnd > 0
            ? round(($netPlatformProfitVnd * 100) / $grossPlatformRevenueVnd, 1)
            : 0.0;

        $minMarginTargetPercent = $settings->effectiveMinPlatformMarginPercent();
        $alertThresholdPercent = $minMarginTargetPercent + $settings->effectiveMarginAlertBufferPercent();
        $marginAlert = $grossPlatformRevenueVnd > 0 && $netMarginPercent < $alertThresholdPercent;

        return [
            'shopee_gmv_vnd' => $shopeeGmvVnd,
            'shopee_net_commission_vnd' => $shopeeNetCommissionVnd,
            'guest_100pct_commission_vnd' => $guest100pctCommissionVnd,
            'cash_vip_revenue_vnd' => $cashVipRevenueVnd,
            'withdrawal_fee_revenue_vnd' => $withdrawalFeeRevenueVnd,
            'gross_platform_revenue_vnd' => $grossPlatformRevenueVnd,
            'buyer_base_cashback_vnd' => $buyerBaseCashbackVnd,
            'buyer_boost_cost_vnd' => $buyerBoostCostVnd,
            'referral_commission_cost_vnd' => $referralCommissionCostVnd,
            'promo_mission_bonus_cost_vnd' => $promoMissionBonusCostVnd,
            'clawbacks_recovered_vnd' => $clawbacksRecoveredVnd,
            'total_incentive_cost_vnd' => $totalIncentiveCostVnd,
            'net_platform_profit_vnd' => $netPlatformProfitVnd,
            'net_margin_percent' => $netMarginPercent,
            'min_margin_target_percent' => $minMarginTargetPercent,
            'alert_threshold_percent' => $alertThresholdPercent,
            'margin_alert' => $marginAlert,
        ];
    }

    /**
     * @return array{
     *     pending_balance_vnd: int,
     *     available_balance_vnd: int,
     *     pending_withdrawals_vnd: int,
     *     referral_holding_vnd: int,
     *     promo_daily_spent_vnd: int,
     *     promo_daily_cap_vnd: int,
     *     missions_daily_spent_vnd: int,
     *     missions_daily_cap_vnd: int,
     *     vip_active_count: int,
     *     flagged_referrals_count: int,
     *     frozen_referrers_count: int
     * }
     */
    private function buildLiabilityMonitor(AppSetting $settings): array
    {
        $userStats = User::query()
            ->toBase()
            ->where('is_admin', false)
            ->selectRaw('COALESCE(SUM(pending_balance), 0) as pending_balance_vnd')
            ->selectRaw('COALESCE(SUM(available_balance), 0) as available_balance_vnd')
            ->selectRaw('COALESCE(SUM(CASE WHEN referral_frozen = 1 THEN 1 ELSE 0 END), 0) as frozen_referrers_count')
            ->first();

        $pendingWithdrawalsVnd = (int) Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->sum('amount_vnd');

        $referralHoldingVnd = (int) ReferralCommission::query()
            ->where('status', ReferralCommission::STATUS_HOLDING)
            ->sum('commission_vnd');

        $todayKey = now(self::TIMEZONE)->toDateString();
        $todayBuckets = BudgetBucket::query()
            ->where('period_key', $todayKey)
            ->whereIn('bucket_key', [BudgetBucket::BUCKET_PROMO_DAILY, BudgetBucket::BUCKET_MISSIONS_DAILY])
            ->pluck('spent_vnd', 'bucket_key');

        $vipActiveCount = VipSubscription::query()->active()->count();

        $flaggedReferralsCount = Referral::query()
            ->where(static function ($query): void {
                $query->where('fraud_status', Referral::FRAUD_FLAGGED)
                    ->orWhere('status', Referral::STATUS_FLAGGED);
            })
            ->count();

        return [
            'pending_balance_vnd' => (int) ($userStats->pending_balance_vnd ?? 0),
            'available_balance_vnd' => (int) ($userStats->available_balance_vnd ?? 0),
            'pending_withdrawals_vnd' => $pendingWithdrawalsVnd,
            'referral_holding_vnd' => $referralHoldingVnd,
            'promo_daily_spent_vnd' => (int) ($todayBuckets->get(BudgetBucket::BUCKET_PROMO_DAILY) ?? 0),
            'promo_daily_cap_vnd' => $settings->effectivePromoDailyBudgetVnd(),
            'missions_daily_spent_vnd' => (int) ($todayBuckets->get(BudgetBucket::BUCKET_MISSIONS_DAILY) ?? 0),
            'missions_daily_cap_vnd' => $settings->effectiveMissionsDailyBudgetVnd(),
            'vip_active_count' => $vipActiveCount,
            'flagged_referrals_count' => $flaggedReferralsCount,
            'frozen_referrers_count' => (int) ($userStats->frozen_referrers_count ?? 0),
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     user_id: int,
     *     name: string,
     *     email: ?string,
     *     referral_code: string,
     *     tier: string,
     *     tier_label: string,
     *     frozen: bool,
     *     clicks: int,
     *     signups: int,
     *     qualified: int,
     *     referred_gmv: int,
     *     referred_net_commission: int,
     *     referred_base_cashback: int,
     *     referred_boost: int,
     *     referral_payout: int,
     *     net_profit_contributed: int,
     *     flagged_count: int
     * }>
     */
    private function buildTopReferrers(string $rangeStartStr, string $rangeEndStr): array
    {
        $clicksByReferrer = ReferralClick::query()
            ->toBase()
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->select('referrer_id')
            ->selectRaw('COUNT(*) as total_clicks')
            ->groupBy('referrer_id')
            ->pluck('total_clicks', 'referrer_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $referralStats = Referral::query()
            ->toBase()
            ->select('referrer_id')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN created_at >= ? AND created_at <= ? THEN 1 ELSE 0 END), 0) as signups',
                [$rangeStartStr, $rangeEndStr],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND COALESCE(qualified_at, created_at) >= ? AND COALESCE(qualified_at, created_at) <= ? THEN 1 ELSE 0 END), 0) as qualified',
                [Referral::STATUS_QUALIFIED, $rangeStartStr, $rangeEndStr],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN fraud_status = ? OR status = ? THEN 1 ELSE 0 END), 0) as flagged_count',
                [Referral::FRAUD_FLAGGED, Referral::STATUS_FLAGGED],
            )
            ->groupBy('referrer_id')
            ->get()
            ->keyBy('referrer_id');

        $orderStatsByReferrer = DB::table('cashback_orders')
            ->join('referrals', 'referrals.referred_user_id', '=', 'cashback_orders.user_id')
            ->where('referrals.status', '!=', Referral::STATUS_REJECTED_FRAUD)
            ->where('cashback_orders.payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->whereRaw(
                '((cashback_orders.ordered_at >= ? AND cashback_orders.ordered_at <= ?) OR (cashback_orders.ordered_at IS NULL AND cashback_orders.created_at >= ? AND cashback_orders.created_at <= ?))',
                [$rangeStartStr, $rangeEndStr, $rangeStartStr, $rangeEndStr],
            )
            ->select('referrals.referrer_id')
            ->selectRaw('COALESCE(SUM(cashback_orders.order_amount_vnd), 0) as referred_gmv')
            ->selectRaw('COALESCE(SUM(cashback_orders.net_commission_vnd), 0) as referred_net_comm')
            ->selectRaw('COALESCE(SUM(cashback_orders.cashback_amount_vnd), 0) as referred_base_cashback')
            ->selectRaw('COALESCE(SUM(cashback_orders.boost_amount_vnd), 0) as referred_boost')
            ->groupBy('referrals.referrer_id')
            ->get()
            ->keyBy('referrer_id');

        $payoutByReferrer = ReferralCommission::query()
            ->toBase()
            ->where('status', '!=', ReferralCommission::STATUS_REVERSED)
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->select('referrer_id')
            ->selectRaw('COALESCE(SUM(commission_vnd), 0) as referral_payout')
            ->groupBy('referrer_id')
            ->pluck('referral_payout', 'referrer_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $activeReferrerIds = array_unique(array_merge(
            array_map('intval', array_keys($clicksByReferrer)),
            $referralStats
                ->filter(static fn (object $row): bool => (int) $row->signups > 0 || (int) $row->qualified > 0 || (int) $row->flagged_count > 0)
                ->keys()
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
            $orderStatsByReferrer->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
            array_map('intval', array_keys($payoutByReferrer)),
        ));

        if ($activeReferrerIds === []) {
            return [];
        }

        $users = User::query()
            ->whereIn('id', $activeReferrerIds)
            ->get(['id', 'name', 'email', 'referral_code', 'referral_tier', 'referral_frozen'])
            ->keyBy('id');

        $rows = [];
        foreach ($activeReferrerIds as $referrerId) {
            /** @var User|null $user */
            $user = $users->get($referrerId);
            if ($user === null) {
                continue;
            }

            $refStat = $referralStats->get($referrerId);
            $orderStat = $orderStatsByReferrer->get($referrerId);

            $clicks = (int) ($clicksByReferrer[$referrerId] ?? 0);
            $signups = (int) ($refStat->signups ?? 0);
            $qualified = (int) ($refStat->qualified ?? 0);
            $flaggedCount = (int) ($refStat->flagged_count ?? 0);

            $referredGmv = (int) ($orderStat->referred_gmv ?? 0);
            $referredNetComm = (int) ($orderStat->referred_net_comm ?? 0);
            $referredBaseCashback = (int) ($orderStat->referred_base_cashback ?? 0);
            $referredBoost = (int) ($orderStat->referred_boost ?? 0);
            $referralPayout = (int) ($payoutByReferrer[$referrerId] ?? 0);

            $netProfitContributed = $referredNetComm - $referredBaseCashback - $referredBoost - $referralPayout;
            $tier = (string) ($user->referral_tier ?: ReferralCommission::TIER_BRONZE);

            $rows[] = [
                'id' => (int) $user->id,
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => $user->email,
                'referral_code' => (string) ($user->referral_code ?? ''),
                'tier' => $tier,
                'tier_label' => ReferralCommission::tierLabelFor($tier),
                'frozen' => (bool) $user->referral_frozen,
                'clicks' => $clicks,
                'signups' => $signups,
                'qualified' => $qualified,
                'referred_gmv' => $referredGmv,
                'referred_net_commission' => $referredNetComm,
                'referred_base_cashback' => $referredBaseCashback,
                'referred_boost' => $referredBoost,
                'referral_payout' => $referralPayout,
                'net_profit_contributed' => $netProfitContributed,
                'flagged_count' => $flaggedCount,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$b['net_profit_contributed'], $b['referred_gmv'], $b['qualified'], $a['user_id']]
                <=> [$a['net_profit_contributed'], $a['referred_gmv'], $a['qualified'], $b['user_id']];
        });

        return array_slice($rows, 0, self::TOP_REFERRERS_LIMIT);
    }

    /**
     * @return array{
     *     page_views: int,
     *     referral_clicks: int,
     *     signups_total: int,
     *     signups_referred: int,
     *     first_link_converted: int,
     *     verified_orders: int,
     *     unlocked_orders: int,
     *     vip_or_first_withdrawal: int,
     *     steps: list<array{
     *         key: string,
     *         label: string,
     *         count: int,
     *         conversion_rate_percent: ?float
     *     }>
     * }
     */
    private function buildConversionFunnel(
        string $rangeStartStr,
        string $rangeEndStr,
        string $startDateStr,
        string $endDateStr,
    ): array {
        $pageViews = Schema::hasTable('analytics_daily')
            ? (int) DB::table('analytics_daily')
                ->where('metric', 'page_view')
                ->whereBetween('period', [$startDateStr, $endDateStr])
                ->sum('count')
            : 0;

        $referralClicks = ReferralClick::query()
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->count();

        $signupsTotal = User::query()
            ->where('is_admin', false)
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->count();

        $signupsReferred = Referral::query()
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->count();

        $referralsQualified = Referral::query()
            ->where('status', Referral::STATUS_QUALIFIED)
            ->whereRaw('COALESCE(qualified_at, created_at) >= ? AND COALESCE(qualified_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr])
            ->count();

        $firstLinkConverted = (int) ConvertedLink::query()
            ->whereNotNull('user_id')
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->distinct()
            ->count('user_id');

        $orderFunnel = CashbackOrder::query()
            ->toBase()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->whereRaw('((ordered_at >= ? AND ordered_at <= ?) OR (ordered_at IS NULL AND created_at >= ? AND created_at <= ?))', [$rangeStartStr, $rangeEndStr, $rangeStartStr, $rangeEndStr])
            ->selectRaw('COUNT(*) as verified_orders')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN payout_status = ? AND has_clawback = 0 THEN 1 ELSE 0 END), 0) as unlocked_orders',
                [CashbackOrder::PAYOUT_UNLOCKED],
            )
            ->selectRaw('COUNT(DISTINCT CASE WHEN user_id IS NOT NULL THEN user_id END) as verified_order_buyers')
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN user_id IS NOT NULL AND payout_status = ? AND has_clawback = 0 THEN user_id END) as unlocked_order_buyers',
                [CashbackOrder::PAYOUT_UNLOCKED],
            )
            ->first();

        $verifiedOrders = (int) ($orderFunnel->verified_orders ?? 0);
        $unlockedOrders = (int) ($orderFunnel->unlocked_orders ?? 0);
        $verifiedOrderBuyers = (int) ($orderFunnel->verified_order_buyers ?? 0);
        $unlockedOrderBuyers = (int) ($orderFunnel->unlocked_order_buyers ?? 0);

        $vipUsers = VipSubscription::query()
            ->toBase()
            ->select('user_id')
            ->whereIn('status', [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED])
            ->whereRaw('COALESCE(approved_at, starts_at, created_at) >= ? AND COALESCE(approved_at, starts_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr]);

        $withdrawalUsers = Withdrawal::query()
            ->toBase()
            ->select('user_id')
            ->whereIn('status', [Withdrawal::STATUS_PENDING, Withdrawal::STATUS_PAID])
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr]);

        $vipOrFirstWithdrawal = (int) DB::query()
            ->fromSub($vipUsers->union($withdrawalUsers), 'vip_or_withdrawal_users')
            ->count();

        $safeRate = static function (int $numerator, int $denominator): float {
            if ($denominator <= 0 || $numerator <= 0) {
                return 0.0;
            }

            return min(100.0, round(($numerator * 100) / $denominator, 1));
        };

        $coreSteps = [
            [
                'key' => 'page_views',
                'label' => 'Lượt xem trang',
                'count' => $pageViews,
                'conversion_rate_percent' => null,
            ],
            [
                'key' => 'signups_total',
                'label' => 'Thành viên đăng ký mới',
                'count' => $signupsTotal,
                'conversion_rate_percent' => $safeRate($signupsTotal, $pageViews),
            ],
            [
                'key' => 'first_link_converted',
                'label' => 'Thành viên đổi link Shopee',
                'count' => $firstLinkConverted,
                'conversion_rate_percent' => $safeRate($firstLinkConverted, $signupsTotal),
            ],
            [
                'key' => 'verified_order_buyers',
                'label' => 'Thành viên phát sinh đơn hàng',
                'count' => $verifiedOrderBuyers,
                'conversion_rate_percent' => $safeRate($verifiedOrderBuyers, $firstLinkConverted),
            ],
            [
                'key' => 'unlocked_order_buyers',
                'label' => 'Thành viên đã nhận hoàn tiền',
                'count' => $unlockedOrderBuyers,
                'conversion_rate_percent' => $safeRate($unlockedOrderBuyers, $verifiedOrderBuyers),
            ],
            [
                'key' => 'vip_or_first_withdrawal',
                'label' => 'Thành viên rút tiền / nâng VIP',
                'count' => $vipOrFirstWithdrawal,
                'conversion_rate_percent' => $safeRate($vipOrFirstWithdrawal, $unlockedOrderBuyers),
            ],
        ];

        $referralSteps = [
            [
                'key' => 'referral_clicks',
                'label' => 'Click link giới thiệu',
                'count' => $referralClicks,
                'conversion_rate_percent' => null,
            ],
            [
                'key' => 'referrals_registered',
                'label' => 'Đăng ký qua giới thiệu',
                'count' => $signupsReferred,
                'conversion_rate_percent' => $safeRate($signupsReferred, $referralClicks),
            ],
            [
                'key' => 'referrals_qualified',
                'label' => 'Giới thiệu đủ điều kiện',
                'count' => $referralsQualified,
                'conversion_rate_percent' => $safeRate($referralsQualified, $signupsReferred),
            ],
        ];

        $coreFunnel = [
            'page_views' => $pageViews,
            'signups_total' => $signupsTotal,
            'first_link_converted' => $firstLinkConverted,
            'verified_order_buyers' => $verifiedOrderBuyers,
            'unlocked_order_buyers' => $unlockedOrderBuyers,
            'vip_or_first_withdrawal' => $vipOrFirstWithdrawal,
            'steps' => $coreSteps,
        ];

        $referralFunnel = [
            'referral_clicks' => $referralClicks,
            'referrals_registered' => $signupsReferred,
            'referrals_qualified' => $referralsQualified,
            'steps' => $referralSteps,
        ];

        // Backward-compatible 8-step array using valid per-stream denominators clamped strictly to 0.0%..100.0%.
        $steps = [
            [
                'key' => 'page_views',
                'label' => 'Lượt xem trang',
                'count' => $pageViews,
                'conversion_rate_percent' => null,
            ],
            [
                'key' => 'referral_clicks',
                'label' => 'Click link giới thiệu',
                'count' => $referralClicks,
                'conversion_rate_percent' => $safeRate($referralClicks, $pageViews),
            ],
            [
                'key' => 'signups_total',
                'label' => 'Tổng đăng ký mới',
                'count' => $signupsTotal,
                'conversion_rate_percent' => $safeRate($signupsTotal, $pageViews),
            ],
            [
                'key' => 'signups_referred',
                'label' => 'Đăng ký qua giới thiệu',
                'count' => $signupsReferred,
                'conversion_rate_percent' => $safeRate($signupsReferred, $referralClicks),
            ],
            [
                'key' => 'first_link_converted',
                'label' => 'Thành viên đổi link đầu tiên',
                'count' => $firstLinkConverted,
                'conversion_rate_percent' => $safeRate($firstLinkConverted, $signupsTotal),
            ],
            [
                'key' => 'verified_orders',
                'label' => 'Đơn hàng ghi nhận',
                'count' => $verifiedOrders,
                'conversion_rate_percent' => $safeRate($verifiedOrderBuyers, $firstLinkConverted),
            ],
            [
                'key' => 'unlocked_orders',
                'label' => 'Đơn hàng đã cộng ví',
                'count' => $unlockedOrders,
                'conversion_rate_percent' => $safeRate($unlockedOrders, $verifiedOrders),
            ],
            [
                'key' => 'vip_or_first_withdrawal',
                'label' => 'Nâng VIP / Rút tiền',
                'count' => $vipOrFirstWithdrawal,
                'conversion_rate_percent' => $safeRate($vipOrFirstWithdrawal, $unlockedOrderBuyers),
            ],
        ];

        return [
            'page_views' => $pageViews,
            'referral_clicks' => $referralClicks,
            'signups_total' => $signupsTotal,
            'signups_referred' => $signupsReferred,
            'referrals_registered' => $signupsReferred,
            'referrals_qualified' => $referralsQualified,
            'first_link_converted' => $firstLinkConverted,
            'verified_orders' => $verifiedOrders,
            'unlocked_orders' => $unlockedOrders,
            'verified_order_buyers' => $verifiedOrderBuyers,
            'unlocked_order_buyers' => $unlockedOrderBuyers,
            'vip_or_first_withdrawal' => $vipOrFirstWithdrawal,
            'core_funnel' => $coreFunnel,
            'referral_funnel' => $referralFunnel,
            'steps' => $steps,
        ];
    }

    /**
     * @return list<array{
     *     date: string,
     *     label: string,
     *     gmv_vnd: int,
     *     revenue_vnd: int,
     *     cost_vnd: int,
     *     net_profit_vnd: int
     * }>
     */
    private function buildDailySeries(
        CarbonImmutable $rangeStartLocal,
        CarbonImmutable $rangeEndLocal,
        string $rangeStartStr,
        string $rangeEndStr,
        string $orderMorphClass,
    ): array {
        $days = [];
        for ($cursor = $rangeStartLocal->startOfDay(); $cursor->lte($rangeEndLocal); $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            $days[$date] = [
                'date' => $date,
                'label' => $cursor->format('d/m'),
                'gmv_vnd' => 0,
                'revenue_vnd' => 0,
                'raw_cost_vnd' => 0,
            ];
        }

        $orderDaily = CashbackOrder::query()
            ->toBase()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->whereRaw('((ordered_at >= ? AND ordered_at <= ?) OR (ordered_at IS NULL AND created_at >= ? AND created_at <= ?))', [$rangeStartStr, $rangeEndStr, $rangeStartStr, $rangeEndStr])
            ->selectRaw('DATE(COALESCE(ordered_at, created_at)) as day_key')
            ->selectRaw('COALESCE(SUM(order_amount_vnd), 0) as gmv_vnd')
            ->selectRaw('COALESCE(SUM(net_commission_vnd), 0) as net_comm_vnd')
            ->selectRaw('COALESCE(SUM(cashback_amount_vnd + boost_amount_vnd), 0) as buyer_cost_vnd')
            ->groupByRaw('DATE(COALESCE(ordered_at, created_at))')
            ->get();

        foreach ($orderDaily as $row) {
            $key = (string) $row->day_key;
            if (isset($days[$key])) {
                $days[$key]['gmv_vnd'] += (int) $row->gmv_vnd;
                $days[$key]['revenue_vnd'] += (int) $row->net_comm_vnd;
                $days[$key]['raw_cost_vnd'] += (int) $row->buyer_cost_vnd;
            }
        }

        $vipDaily = VipSubscription::query()
            ->toBase()
            ->where('payment_method', VipSubscription::METHOD_VIETQR)
            ->whereIn('status', [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED])
            ->whereRaw('COALESCE(approved_at, starts_at, created_at) >= ? AND COALESCE(approved_at, starts_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr])
            ->selectRaw('DATE(COALESCE(approved_at, starts_at, created_at)) as day_key')
            ->selectRaw('COALESCE(SUM(paid_amount_vnd), 0) as vip_rev_vnd')
            ->groupByRaw('DATE(COALESCE(approved_at, starts_at, created_at))')
            ->get();

        foreach ($vipDaily as $row) {
            $key = (string) $row->day_key;
            if (isset($days[$key])) {
                $days[$key]['revenue_vnd'] += (int) $row->vip_rev_vnd;
            }
        }

        $withdrawalFeeDaily = Withdrawal::query()
            ->toBase()
            ->where('status', Withdrawal::STATUS_PAID)
            ->whereRaw('COALESCE(processed_at, created_at) >= ? AND COALESCE(processed_at, created_at) <= ?', [$rangeStartStr, $rangeEndStr])
            ->selectRaw('DATE(COALESCE(processed_at, created_at)) as day_key')
            ->selectRaw('COALESCE(SUM(fee_vnd), 0) as fee_rev_vnd')
            ->groupByRaw('DATE(COALESCE(processed_at, created_at))')
            ->get();

        foreach ($withdrawalFeeDaily as $row) {
            $key = (string) $row->day_key;
            if (isset($days[$key])) {
                $days[$key]['revenue_vnd'] += (int) $row->fee_rev_vnd;
            }
        }

        $referralDaily = ReferralCommission::query()
            ->toBase()
            ->where('status', '!=', ReferralCommission::STATUS_REVERSED)
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->selectRaw('DATE(created_at) as day_key')
            ->selectRaw('COALESCE(SUM(commission_vnd), 0) as ref_cost_vnd')
            ->groupByRaw('DATE(created_at)')
            ->get();

        foreach ($referralDaily as $row) {
            $key = (string) $row->day_key;
            if (isset($days[$key])) {
                $days[$key]['raw_cost_vnd'] += (int) $row->ref_cost_vnd;
            }
        }

        $walletDaily = WalletTransaction::query()
            ->toBase()
            ->whereBetween('created_at', [$rangeStartStr, $rangeEndStr])
            ->whereIn('type', [
                WalletTransaction::TYPE_PROMO_BONUS_CREDIT,
                WalletTransaction::TYPE_PROMO_BONUS_REVERSE,
            ])
            ->selectRaw('DATE(created_at) as day_key')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type = ? AND (reference_type IS NULL OR reference_type != ?) THEN amount_vnd ELSE 0 END), 0) as promo_credits',
                [WalletTransaction::TYPE_PROMO_BONUS_CREDIT, $orderMorphClass],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type = ? AND (reference_type IS NULL OR reference_type != ?) THEN ABS(amount_vnd) ELSE 0 END), 0) as promo_reversals',
                [WalletTransaction::TYPE_PROMO_BONUS_REVERSE, $orderMorphClass],
            )
            ->groupByRaw('DATE(created_at)')
            ->get();

        foreach ($walletDaily as $row) {
            $key = (string) $row->day_key;
            if (isset($days[$key])) {
                $days[$key]['raw_cost_vnd'] += (int) $row->promo_credits - (int) $row->promo_reversals;
            }
        }

        $series = [];
        foreach ($days as $day) {
            $costVnd = max(0, (int) $day['raw_cost_vnd']);
            $revenueVnd = (int) $day['revenue_vnd'];

            $series[] = [
                'date' => $day['date'],
                'label' => $day['label'],
                'gmv_vnd' => (int) $day['gmv_vnd'],
                'revenue_vnd' => $revenueVnd,
                'cost_vnd' => $costVnd,
                'net_profit_vnd' => $revenueVnd - $costVnd,
            ];
        }

        return $series;
    }
}

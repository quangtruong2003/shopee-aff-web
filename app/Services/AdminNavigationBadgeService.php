<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\VipSubscription;
use App\Models\Withdrawal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminNavigationBadgeService
{
    public const CACHE_KEY = 'admin.navigation.badges.v2';

    public const CACHE_TTL_SECONDS = 30;

    /**
     * @var array{
     *     ready_cashback_orders: int,
     *     pending_withdrawals: int,
     *     open_privacy_requests: int,
     *     earliest_open_privacy_due_at: ?int,
     *     pending_vip_subscriptions: int,
     *     flagged_referrals: int,
     *     holding_referral_commissions: int,
     *     cashback_tabs: array{all: int, pending: int, ready: int, confirmed: int, review: int, clawback: int, unattributed: int},
     *     withdrawal_tabs: array{all: int, pending: int, paid: int, rejected: int},
     *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int},
     *     vip_tabs: array{all: int, pending_vietqr: int},
     *     referral_tabs: array{all: int, fraud_flagged: int, status_flagged: int, flagged_any: int}
     * }|null
     */
    private ?array $memo = null;

    public static function readyCashbackOrdersCount(): int
    {
        return app(self::class)->counts()['ready_cashback_orders'];
    }

    public static function pendingWithdrawalsCount(): int
    {
        return app(self::class)->counts()['pending_withdrawals'];
    }

    public static function openPrivacyRequestsCount(): int
    {
        return app(self::class)->counts()['open_privacy_requests'];
    }

    public static function pendingVipSubscriptionsCount(): int
    {
        return app(self::class)->counts()['pending_vip_subscriptions'];
    }

    public static function flaggedReferralsCount(): int
    {
        return app(self::class)->counts()['flagged_referrals'];
    }

    public static function holdingReferralCommissionsCount(): int
    {
        return app(self::class)->counts()['holding_referral_commissions'];
    }

    public static function hasOverduePrivacyRequests(): bool
    {
        $earliestDueTimestamp = app(self::class)->counts()['earliest_open_privacy_due_at'];

        return $earliestDueTimestamp !== null && $earliestDueTimestamp < now()->timestamp;
    }

    /**
     * @return array{all: int, pending: int, ready: int, confirmed: int, review: int, clawback: int, unattributed: int}
     */
    public static function cashbackOrderTabCounts(): array
    {
        return app(self::class)->counts()['cashback_tabs'];
    }

    /**
     * @return array{all: int, pending: int, paid: int, rejected: int}
     */
    public static function withdrawalTabCounts(): array
    {
        return app(self::class)->counts()['withdrawal_tabs'];
    }

    /**
     * @return array{all: int, open: int, overdue: int, closed: int}
     */
    public static function privacyRequestTabCounts(): array
    {
        return app(self::class)->counts()['privacy_tabs'];
    }

    /**
     * @return array{all: int, pending_vietqr: int}
     */
    public static function vipTabCounts(): array
    {
        return app(self::class)->counts()['vip_tabs'];
    }

    /**
     * @return array{all: int, fraud_flagged: int, status_flagged: int, flagged_any: int}
     */
    public static function referralTabCounts(): array
    {
        return app(self::class)->counts()['referral_tabs'];
    }

    public static function flush(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->memo = null;
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{
     *     ready_cashback_orders: int,
     *     pending_withdrawals: int,
     *     open_privacy_requests: int,
     *     earliest_open_privacy_due_at: ?int,
     *     pending_vip_subscriptions: int,
     *     flagged_referrals: int,
     *     holding_referral_commissions: int,
     *     cashback_tabs: array{all: int, pending: int, ready: int, confirmed: int, review: int, clawback: int, unattributed: int},
     *     withdrawal_tabs: array{all: int, pending: int, paid: int, rejected: int},
     *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int},
     *     vip_tabs: array{all: int, pending_vietqr: int},
     *     referral_tabs: array{all: int, fraud_flagged: int, status_flagged: int, flagged_any: int}
     * }
     */
    private function counts(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $cached = Cache::get(self::CACHE_KEY);
        if (
            is_array($cached)
            && array_key_exists('ready_cashback_orders', $cached)
            && array_key_exists('pending_vip_subscriptions', $cached)
            && array_key_exists('flagged_referrals', $cached)
            && array_key_exists('holding_referral_commissions', $cached)
            && array_key_exists('cashback_tabs', $cached)
            && array_key_exists('withdrawal_tabs', $cached)
            && array_key_exists('privacy_tabs', $cached)
            && array_key_exists('vip_tabs', $cached)
            && array_key_exists('referral_tabs', $cached)
            && array_key_exists('vip_tabs', $cached)
            && array_key_exists('referral_tabs', $cached)
        ) {
            /**
             * @var array{
             *     ready_cashback_orders: int,
             *     pending_withdrawals: int,
             *     open_privacy_requests: int,
             *     earliest_open_privacy_due_at: ?int,
             *     pending_vip_subscriptions: int,
             *     flagged_referrals: int,
             *     holding_referral_commissions: int,
             *     cashback_tabs: array{all: int, pending: int, ready: int, confirmed: int, review: int, clawback: int, unattributed: int},
             *     withdrawal_tabs: array{all: int, pending: int, paid: int, rejected: int},
             *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int},
             *     vip_tabs: array{all: int, pending_vietqr: int},
             *     referral_tabs: array{all: int, fraud_flagged: int, status_flagged: int, flagged_any: int}
             * } $cached
             */
            $this->memo = $cached;

            return $cached;
        }

        $now = now()->toDateTimeString();

        $privacySummary = PrivacyRequest::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                ."SUM(CASE WHEN status IN ('received', 'reviewing') THEN 1 ELSE 0 END) AS open_count, "
                ."SUM(CASE WHEN status IN ('received', 'reviewing') AND response_due_at IS NOT NULL AND response_due_at < ? THEN 1 ELSE 0 END) AS overdue_count, "
                ."SUM(CASE WHEN status IN ('responded', 'closed') THEN 1 ELSE 0 END) AS closed_count, "
                ."MIN(CASE WHEN status IN ('received', 'reviewing') THEN response_due_at ELSE NULL END) AS earliest_due_at",
                [$now],
            )
            ->first();

        $earliestDueRaw = $privacySummary?->getAttribute('earliest_due_at');
        $earliestDueTimestamp = is_string($earliestDueRaw) && trim($earliestDueRaw) !== ''
            ? Carbon::parse($earliestDueRaw)->timestamp
            : null;

        $groupKey = CashbackOrder::ownerOrderGroupKeySql();
        $cashbackGroups = CashbackOrder::query()
            ->selectRaw($groupKey.' AS owner_key, order_id')
            ->selectRaw(
                'SUM(CASE WHEN payout_status = ? THEN 1 ELSE 0 END) AS pending_items, '
                .'SUM(CASE WHEN payout_status = ? THEN 1 ELSE 0 END) AS ready_items, '
                .'SUM(CASE WHEN payout_status = ? THEN 1 ELSE 0 END) AS confirmed_items, '
                .'SUM(CASE WHEN attribution_review = 1 AND user_id IS NULL THEN 1 ELSE 0 END) AS review_items, '
                .'SUM(CASE WHEN has_clawback = 1 THEN 1 ELSE 0 END) AS clawback_items, '
                .'SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) AS unattributed_items',
                [
                    CashbackOrder::PAYOUT_PENDING,
                    CashbackOrder::PAYOUT_READY,
                    CashbackOrder::PAYOUT_UNLOCKED,
                ],
            )
            ->groupByRaw($groupKey.', order_id');

        // Count the qualifying owner/order groups in SQL instead of hydrating every group.
        $cashbackSummary = DB::query()
            ->fromSub($cashbackGroups->toBase(), 'cashback_owner_groups')
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN pending_items > 0 THEN 1 ELSE 0 END) AS pending_count, '
                .'SUM(CASE WHEN ready_items > 0 THEN 1 ELSE 0 END) AS ready_count, '
                .'SUM(CASE WHEN confirmed_items > 0 THEN 1 ELSE 0 END) AS confirmed_count, '
                .'SUM(CASE WHEN review_items > 0 THEN 1 ELSE 0 END) AS review_count, '
                .'SUM(CASE WHEN clawback_items > 0 THEN 1 ELSE 0 END) AS clawback_count, '
                .'SUM(CASE WHEN unattributed_items > 0 THEN 1 ELSE 0 END) AS unattributed_count',
            )
            ->first();

        $withdrawalSummary = Withdrawal::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS paid_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS rejected_count',
                [
                    Withdrawal::STATUS_PENDING,
                    Withdrawal::STATUS_PAID,
                    Withdrawal::STATUS_REJECTED,
                ],
            )
            ->first();

        $cashbackTabs = [
            'all' => (int) ($cashbackSummary?->total_count ?? 0),
            'pending' => (int) ($cashbackSummary?->pending_count ?? 0),
            'ready' => (int) ($cashbackSummary?->ready_count ?? 0),
            'confirmed' => (int) ($cashbackSummary?->confirmed_count ?? 0),
            'review' => (int) ($cashbackSummary?->review_count ?? 0),
            'clawback' => (int) ($cashbackSummary?->clawback_count ?? 0),
            'unattributed' => (int) ($cashbackSummary?->unattributed_count ?? 0),
        ];

        $withdrawalTabs = [
            'all' => (int) ($withdrawalSummary?->getAttribute('total_count') ?? 0),
            'pending' => (int) ($withdrawalSummary?->getAttribute('pending_count') ?? 0),
            'paid' => (int) ($withdrawalSummary?->getAttribute('paid_count') ?? 0),
            'rejected' => (int) ($withdrawalSummary?->getAttribute('rejected_count') ?? 0),
        ];

        $privacyTabs = [
            'all' => (int) ($privacySummary?->getAttribute('total_count') ?? 0),
            'open' => (int) ($privacySummary?->getAttribute('open_count') ?? 0),
            'overdue' => (int) ($privacySummary?->getAttribute('overdue_count') ?? 0),
            'closed' => (int) ($privacySummary?->getAttribute('closed_count') ?? 0),
        ];

        $vipSummary = VipSubscription::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN payment_method = ? AND status = ? THEN 1 ELSE 0 END) AS pending_vietqr_count',
                [VipSubscription::METHOD_VIETQR, VipSubscription::STATUS_PENDING_PAYMENT],
            )
            ->first();

        $vipTabs = [
            'all' => (int) ($vipSummary?->getAttribute('total_count') ?? 0),
            'pending_vietqr' => (int) ($vipSummary?->getAttribute('pending_vietqr_count') ?? 0),
        ];
        $pendingVipSubscriptions = $vipTabs['pending_vietqr'];

        $referralSummary = Referral::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN fraud_status = ? THEN 1 ELSE 0 END) AS fraud_flagged_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS status_flagged_count, '
                .'SUM(CASE WHEN fraud_status = ? OR status = ? THEN 1 ELSE 0 END) AS flagged_any_count',
                [
                    Referral::FRAUD_FLAGGED,
                    Referral::STATUS_FLAGGED,
                    Referral::FRAUD_FLAGGED,
                    Referral::STATUS_FLAGGED,
                ],
            )
            ->first();

        $referralTabs = [
            'all' => (int) ($referralSummary?->getAttribute('total_count') ?? 0),
            'fraud_flagged' => (int) ($referralSummary?->getAttribute('fraud_flagged_count') ?? 0),
            'status_flagged' => (int) ($referralSummary?->getAttribute('status_flagged_count') ?? 0),
            'flagged_any' => (int) ($referralSummary?->getAttribute('flagged_any_count') ?? 0),
        ];
        $flaggedReferrals = $referralTabs['flagged_any'];

        $holdingReferralCommissions = ReferralCommission::query()
            ->where('status', ReferralCommission::STATUS_HOLDING)
            ->count();

        $counts = [
            'ready_cashback_orders' => $cashbackTabs['ready'],
            'pending_withdrawals' => $withdrawalTabs['pending'],
            'open_privacy_requests' => $privacyTabs['open'],
            'earliest_open_privacy_due_at' => $earliestDueTimestamp,
            'pending_vip_subscriptions' => $pendingVipSubscriptions,
            'flagged_referrals' => $flaggedReferrals,
            'holding_referral_commissions' => $holdingReferralCommissions,
            'cashback_tabs' => $cashbackTabs,
            'withdrawal_tabs' => $withdrawalTabs,
            'privacy_tabs' => $privacyTabs,
            'vip_tabs' => $vipTabs,
            'referral_tabs' => $referralTabs,
        ];

        Cache::put(self::CACHE_KEY, $counts, self::CACHE_TTL_SECONDS);
        $this->memo = $counts;

        return $counts;
    }
}

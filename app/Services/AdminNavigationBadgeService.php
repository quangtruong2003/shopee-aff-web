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

class AdminNavigationBadgeService
{
    public const CACHE_KEY = 'admin.navigation.badges.v1';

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
     *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int}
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
     *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int}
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
             *     privacy_tabs: array{all: int, open: int, overdue: int, closed: int}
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
                ."SUM(CASE WHEN status IN ('received', 'reviewing') AND ((response_due_at IS NOT NULL AND response_due_at < ?) OR (completion_due_at IS NOT NULL AND completion_due_at < ?)) THEN 1 ELSE 0 END) AS overdue_count, "
                ."SUM(CASE WHEN status IN ('responded', 'closed') THEN 1 ELSE 0 END) AS closed_count, "
                ."MIN(CASE WHEN status IN ('received', 'reviewing') THEN CASE WHEN response_due_at IS NULL THEN completion_due_at WHEN completion_due_at IS NULL THEN response_due_at WHEN response_due_at < completion_due_at THEN response_due_at ELSE completion_due_at END ELSE NULL END) AS earliest_due_at",
                [$now, $now],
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
            ->groupByRaw($groupKey.', order_id')
            ->get();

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
            'all' => $cashbackGroups->count(),
            'pending' => $cashbackGroups->filter(fn ($group): bool => (int) $group->pending_items > 0)->count(),
            'ready' => $cashbackGroups->filter(fn ($group): bool => (int) $group->ready_items > 0)->count(),
            'confirmed' => $cashbackGroups->filter(fn ($group): bool => (int) $group->confirmed_items > 0)->count(),
            'review' => $cashbackGroups->filter(fn ($group): bool => (int) $group->review_items > 0)->count(),
            'clawback' => $cashbackGroups->filter(fn ($group): bool => (int) $group->clawback_items > 0)->count(),
            'unattributed' => $cashbackGroups->filter(fn ($group): bool => (int) $group->unattributed_items > 0)->count(),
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

        $pendingVipSubscriptions = VipSubscription::query()
            ->where('payment_method', VipSubscription::METHOD_VIETQR)
            ->where('status', VipSubscription::STATUS_PENDING_PAYMENT)
            ->count();

        $flaggedReferrals = Referral::query()
            ->where(static function ($query): void {
                $query->where('fraud_status', Referral::FRAUD_FLAGGED)
                    ->orWhere('status', Referral::STATUS_FLAGGED);
            })
            ->count();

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
        ];

        Cache::put(self::CACHE_KEY, $counts, self::CACHE_TTL_SECONDS);
        $this->memo = $counts;

        return $counts;
    }
}

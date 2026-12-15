<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\PrivacyRequest;
use App\Models\Withdrawal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class AdminNavigationBadgeService
{
    public const CACHE_KEY = 'admin.navigation.badges.v1';

    public const CACHE_TTL_SECONDS = 30;

    /**
     * @var array{ready_cashback_orders: int, pending_withdrawals: int, open_privacy_requests: int, earliest_open_privacy_due_at: ?int}|null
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

    public static function hasOverduePrivacyRequests(): bool
    {
        $earliestDueTimestamp = app(self::class)->counts()['earliest_open_privacy_due_at'];

        return $earliestDueTimestamp !== null && $earliestDueTimestamp < now()->timestamp;
    }

    public static function flush(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->memo = null;
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{ready_cashback_orders: int, pending_withdrawals: int, open_privacy_requests: int, earliest_open_privacy_due_at: ?int}
     */
    private function counts(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && array_key_exists('ready_cashback_orders', $cached)) {
            /** @var array{ready_cashback_orders: int, pending_withdrawals: int, open_privacy_requests: int, earliest_open_privacy_due_at: ?int} $cached */
            $this->memo = $cached;

            return $cached;
        }

        $privacySummary = PrivacyRequest::query()
            ->whereIn('status', ['received', 'reviewing'])
            ->selectRaw('COUNT(*) as open_count, MIN(response_due_at) as earliest_due_at')
            ->first();

        $earliestDueRaw = $privacySummary?->getAttribute('earliest_due_at');
        $earliestDueTimestamp = is_string($earliestDueRaw) && trim($earliestDueRaw) !== ''
            ? Carbon::parse($earliestDueRaw)->timestamp
            : null;

        $counts = [
            'ready_cashback_orders' => CashbackOrder::query()
                ->where('payout_status', CashbackOrder::PAYOUT_READY)
                ->count(),
            'pending_withdrawals' => Withdrawal::query()
                ->where('status', Withdrawal::STATUS_PENDING)
                ->count(),
            'open_privacy_requests' => (int) ($privacySummary?->getAttribute('open_count') ?? 0),
            'earliest_open_privacy_due_at' => $earliestDueTimestamp,
        ];

        Cache::put(self::CACHE_KEY, $counts, self::CACHE_TTL_SECONDS);
        $this->memo = $counts;

        return $counts;
    }
}

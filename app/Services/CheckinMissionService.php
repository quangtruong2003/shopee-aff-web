<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\BudgetBucket;
use App\Models\CashbackOrder;
use App\Models\Mission;
use App\Models\MissionClaim;
use App\Models\Referral;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\UserCheckin;
use App\Models\VipSubscription;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CheckinMissionService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const FALLBACK_CHECKIN_BOOST_PERCENT = 3;

    private const CHECKIN_BOOST_TTL_HOURS = 24;

    private const DEFAULT_TICKET_MAX_BONUS_VND = 50_000;

    public function __construct(
        private readonly WalletService $walletService,
        private readonly BudgetGuardService $budgetGuard,
    ) {}

    public function isAccountEligible(User $user): bool
    {
        // There is no standalone email-verification flow; only social-linked accounts are gated in.
        return $user->google_id !== null
            || $user->telegram_id !== null;
    }

    /**
     * Computes live daily check-in streak state, 7-day reward schedule, and remaining daily budget.
     *
     * @return array{
     *     enabled: bool,
     *     today_date: string,
     *     current_streak: int,
     *     checked_in_today: bool,
     *     next_streak_day: int,
     *     schedule: list<array{
     *         day: int,
     *         label: string,
     *         reward_vnd: int,
     *         boost_percent: int,
     *         has_boost_badge: bool,
     *         is_completed: bool,
     *         is_today: bool
     *     }>,
     *     today_budget_remaining_vnd: int,
     *     eligible_account: bool,
     *     is_locked: bool,
     *     can_checkin: bool,
     *     today_checkin: ?UserCheckin,
     *     recent_checkins: list<UserCheckin>
     * }
     */
    public function getCheckinState(User $user): array
    {
        $settings = AppSetting::current();
        $now = now(self::TIMEZONE);
        $today = $now->toDateString();
        $yesterday = $now->copy()->subDay()->toDateString();

        /** @var Collection<int, UserCheckin> $recentCheckins */
        $recentCheckins = UserCheckin::query()
            ->where('user_id', $user->id)
            ->orderByDesc('checkin_date')
            ->orderByDesc('id')
            ->limit(14)
            ->get();

        /** @var UserCheckin|null $todayCheckin */
        $todayCheckin = $recentCheckins->first(
            static fn (UserCheckin $checkin): bool => $checkin->checkin_date?->toDateString() === $today,
        );

        /** @var UserCheckin|null $yesterdayCheckin */
        $yesterdayCheckin = $recentCheckins->first(
            static fn (UserCheckin $checkin): bool => $checkin->checkin_date?->toDateString() === $yesterday,
        );

        $checkedInToday = $todayCheckin !== null;

        if ($todayCheckin !== null) {
            $currentStreak = (int) $todayCheckin->streak_day;
            $nextStreakDay = ($currentStreak % 7) + 1;
        } elseif ($yesterdayCheckin !== null) {
            $currentStreak = (int) $yesterdayCheckin->streak_day;
            $nextStreakDay = ($currentStreak % 7) + 1;
        } else {
            $currentStreak = 0;
            $nextStreakDay = 1;
        }

        $rewards = $settings->effectiveCheckinStreakRewards();
        $day3Boost = $settings->effectiveCheckinDay3BoostPercent();
        $day7Boost = $settings->effectiveCheckinDay7BoostPercent();

        $schedule = [];
        for ($day = 1; $day <= 7; $day++) {
            $boostPercent = match ($day) {
                3 => $day3Boost,
                7 => $day7Boost,
                default => 0,
            };

            $isCompleted = $checkedInToday
                ? $day <= $currentStreak
                : ($yesterdayCheckin !== null && (int) $yesterdayCheckin->streak_day < 7 && $day <= (int) $yesterdayCheckin->streak_day);

            $isToday = $checkedInToday
                ? $day === $currentStreak
                : $day === $nextStreakDay;

            $schedule[] = [
                'day' => $day,
                'label' => "Ngày {$day}",
                'reward_vnd' => (int) ($rewards[$day - 1] ?? 0),
                'boost_percent' => $boostPercent,
                'has_boost_badge' => $boostPercent > 0,
                'is_completed' => $isCompleted,
                'is_today' => $isToday,
            ];
        }

        $todayBudgetRemainingVnd = $this->effectiveMissionsBudgetRemainingToday($settings);
        $eligibleAccount = $this->isAccountEligible($user);
        $isLocked = (bool) $user->withdrawal_locked || $user->isReferralFrozen();
        $enabled = $settings->isMissionsEnabled();

        return [
            'enabled' => $enabled,
            'today_date' => $today,
            'current_streak' => $currentStreak,
            'checked_in_today' => $checkedInToday,
            'next_streak_day' => $nextStreakDay,
            'schedule' => $schedule,
            'today_budget_remaining_vnd' => $todayBudgetRemainingVnd,
            'eligible_account' => $eligibleAccount,
            'is_locked' => $isLocked,
            'can_checkin' => $enabled && ! $checkedInToday && $eligibleAccount && ! $isLocked,
            'today_checkin' => $todayCheckin,
            'recent_checkins' => $recentCheckins->take(7)->values()->all(),
        ];
    }

    /**
     * Performs an atomic daily check-in with row locking, budget guardrails, and boost ticket fallback.
     *
     * @return array{
     *     ok: bool,
     *     checkin: UserCheckin,
     *     checkin_date: string,
     *     streak_day: int,
     *     scheduled_reward_vnd: int,
     *     reward_vnd: int,
     *     budget_fallback_used: bool,
     *     milestone_boost_percent: int,
     *     boost_ticket_awarded: bool,
     *     boost_tickets: list<UserBoostTicket>,
     *     message: string
     * }
     */
    public function performCheckin(User $user, string $source = 'web', ?string $ipHash = null): array
    {
        $normalizedSource = in_array($source, ['web', 'telegram'], true) ? $source : 'web';
        $normalizedIpHash = $ipHash !== null && trim($ipHash) !== '' ? substr(trim($ipHash), 0, 64) : null;

        try {
            return DB::transaction(function () use ($user, $normalizedSource, $normalizedIpHash): array {
                /** @var User $lockedUser */
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $settings = AppSetting::current();

                if (! $settings->isMissionsEnabled()) {
                    throw new RuntimeException('Tính năng điểm danh và nhiệm vụ hiện đang tạm dừng.');
                }

                if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                    throw new RuntimeException('Tài khoản đang bị tạm khóa nên chưa thể điểm danh nhận thưởng.');
                }

                if (! $this->isAccountEligible($lockedUser)) {
                    throw new RuntimeException('Vui lòng liên kết Google hoặc Telegram trước khi điểm danh nhận thưởng.');
                }

                $now = now(self::TIMEZONE);
                $today = $now->toDateString();
                $yesterday = $now->copy()->subDay()->toDateString();

                $alreadyCheckedIn = UserCheckin::query()
                    ->where('user_id', $lockedUser->id)
                    ->whereDate('checkin_date', $today)
                    ->exists();

                if ($alreadyCheckedIn) {
                    throw new RuntimeException('Bạn đã điểm danh hôm nay rồi. Hãy quay lại vào ngày mai để tiếp tục giữ chuỗi nhé!');
                }

                /** @var UserCheckin|null $yesterdayCheckin */
                $yesterdayCheckin = UserCheckin::query()
                    ->where('user_id', $lockedUser->id)
                    ->whereDate('checkin_date', $yesterday)
                    ->first();

                $streakDay = $yesterdayCheckin !== null
                    ? (((int) $yesterdayCheckin->streak_day % 7) + 1)
                    : 1;

                $rewards = $settings->effectiveCheckinStreakRewards();
                $scheduledRewardVnd = max(0, (int) ($rewards[$streakDay - 1] ?? 0));
                $actualRewardVnd = 0;
                $budgetFallbackUsed = false;

                if ($scheduledRewardVnd > 0) {
                    if ($this->budgetGuard->consumePromoBudget($scheduledRewardVnd, $settings, includeMissionsDaily: true)) {
                        $actualRewardVnd = $scheduledRewardVnd;
                    } else {
                        $actualRewardVnd = 0;
                        $budgetFallbackUsed = true;
                    }
                }

                $milestoneBoostPercent = match ($streakDay) {
                    3 => $settings->effectiveCheckinDay3BoostPercent(),
                    7 => $settings->effectiveCheckinDay7BoostPercent(),
                    default => 0,
                };

                $boostTicketAwarded = $budgetFallbackUsed || $milestoneBoostPercent > 0;

                /** @var UserCheckin $checkin */
                $checkin = UserCheckin::query()->create([
                    'user_id' => $lockedUser->id,
                    'checkin_date' => $today,
                    'streak_day' => $streakDay,
                    'reward_vnd' => $actualRewardVnd,
                    'boost_ticket_awarded' => $boostTicketAwarded,
                    'source' => $normalizedSource,
                    'ip_hash' => $normalizedIpHash,
                    'created_at' => now(),
                ]);

                if ($actualRewardVnd > 0) {
                    $this->walletService->creditPromoBonus(
                        $lockedUser,
                        $actualRewardVnd,
                        $checkin,
                        "Thưởng điểm danh ngày {$streakDay} ({$today})",
                    );
                }

                $boostTickets = [];
                $maxBonusVnd = $this->resolveTicketMaxBonusVnd($settings);

                if ($budgetFallbackUsed) {
                    $boostTickets[] = UserBoostTicket::query()->create([
                        'user_id' => $lockedUser->id,
                        'source' => UserBoostTicket::SOURCE_CHECKIN,
                        'source_id' => $checkin->id,
                        'boost_percent' => self::FALLBACK_CHECKIN_BOOST_PERCENT,
                        'max_bonus_vnd' => $maxBonusVnd,
                        'status' => UserBoostTicket::STATUS_ACTIVE,
                        'expires_at' => now()->addHours(self::CHECKIN_BOOST_TTL_HOURS),
                    ]);
                }

                if ($milestoneBoostPercent > 0) {
                    $boostTickets[] = UserBoostTicket::query()->create([
                        'user_id' => $lockedUser->id,
                        'source' => UserBoostTicket::SOURCE_CHECKIN,
                        'source_id' => $checkin->id,
                        'boost_percent' => $milestoneBoostPercent,
                        'max_bonus_vnd' => $maxBonusVnd,
                        'status' => UserBoostTicket::STATUS_ACTIVE,
                        'expires_at' => now()->addHours(self::CHECKIN_BOOST_TTL_HOURS),
                    ]);
                }

                $message = $this->buildCheckinResultMessage(
                    $streakDay,
                    $actualRewardVnd,
                    $budgetFallbackUsed,
                    $milestoneBoostPercent,
                );

                return [
                    'ok' => true,
                    'checkin' => $checkin,
                    'checkin_date' => $today,
                    'streak_day' => $streakDay,
                    'scheduled_reward_vnd' => $scheduledRewardVnd,
                    'reward_vnd' => $actualRewardVnd,
                    'budget_fallback_used' => $budgetFallbackUsed,
                    'milestone_boost_percent' => $milestoneBoostPercent,
                    'boost_ticket_awarded' => $boostTicketAwarded,
                    'boost_tickets' => $boostTickets,
                    'message' => $message,
                ];
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Bạn đã điểm danh hôm nay rồi. Hãy quay lại vào ngày mai để tiếp tục giữ chuỗi nhé!');
        }
    }

    /**
     * Evaluates live progress and claim eligibility for every active mission.
     *
     * @return list<array{
     *     mission: Mission,
     *     period_key: string,
     *     current_count: int,
     *     target_count: int,
     *     current_comm_vnd: int,
     *     min_net_commission_vnd: int,
     *     progress_percent: int,
     *     is_completed: bool,
     *     is_claimed: bool,
     *     can_claim: bool,
     *     claim: ?MissionClaim
     * }>
     */
    public function listMissionsWithProgress(User $user): array
    {
        $settings = AppSetting::current();
        $missionsEnabled = $settings->isMissionsEnabled();
        $isLocked = (bool) $user->withdrawal_locked || $user->isReferralFrozen();
        $eligibleAccount = $this->isAccountEligible($user);

        /** @var Collection<int, Mission> $missions */
        $missions = Mission::query()->active()->get();
        if ($missions->isEmpty()) {
            return [];
        }

        $claimsByKey = MissionClaim::query()
            ->where('user_id', $user->id)
            ->whereIn('mission_id', $missions->pluck('id')->all())
            ->get()
            ->keyBy(static fn (MissionClaim $claim): string => "{$claim->mission_id}:{$claim->period_key}");

        $metricsCache = [];
        $items = [];

        foreach ($missions as $mission) {
            $periodKey = $this->periodKeyFor($mission);
            $progress = $this->evaluateMissionProgress($user, $mission, $metricsCache);
            $claimKey = "{$mission->id}:{$periodKey}";
            /** @var MissionClaim|null $claim */
            $claim = $claimsByKey->get($claimKey);
            $isClaimed = $claim !== null;

            $items[] = [
                'mission' => $mission,
                'period_key' => $periodKey,
                'current_count' => $progress['current_count'],
                'target_count' => $progress['target_count'],
                'current_comm_vnd' => $progress['current_comm_vnd'],
                'min_net_commission_vnd' => $progress['min_net_commission_vnd'],
                'progress_percent' => $progress['progress_percent'],
                'is_completed' => $progress['is_completed'],
                'is_claimed' => $isClaimed,
                'can_claim' => $missionsEnabled && $eligibleAccount && ! $isLocked && $progress['is_completed'] && ! $isClaimed,
                'claim' => $claim,
            ];
        }

        return $items;
    }

    /**
     * Atomically validates completion, enforces budget caps, dispatches reward, and records MissionClaim.
     */
    public function claimMission(User $user, Mission $mission): MissionClaim
    {
        try {
            return DB::transaction(function () use ($user, $mission): MissionClaim {
                /** @var User $lockedUser */
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $settings = AppSetting::current();

                if (! $settings->isMissionsEnabled()) {
                    throw new RuntimeException('Tính năng nhiệm vụ hiện đang tạm dừng.');
                }

                if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                    throw new RuntimeException('Tài khoản đang bị tạm khóa nên chưa thể nhận thưởng nhiệm vụ.');
                }

                if (! $this->isAccountEligible($lockedUser)) {
                    throw new RuntimeException('Vui lòng liên kết Google hoặc Telegram trước khi nhận thưởng nhiệm vụ.');
                }

                /** @var Mission|null $freshMission */
                $freshMission = Mission::query()->whereKey($mission->id)->first();
                if ($freshMission === null || ! $freshMission->is_active) {
                    throw new RuntimeException('Nhiệm vụ này hiện không còn hoạt động.');
                }

                $periodKey = $this->periodKeyFor($freshMission);

                $alreadyClaimed = MissionClaim::query()
                    ->where('mission_id', $freshMission->id)
                    ->where('user_id', $lockedUser->id)
                    ->where('period_key', $periodKey)
                    ->exists();

                if ($alreadyClaimed) {
                    throw new RuntimeException('Bạn đã nhận thưởng nhiệm vụ này trong kỳ hiện tại rồi.');
                }

                $metricsCache = [];
                $progress = $this->evaluateMissionProgress($lockedUser, $freshMission, $metricsCache);
                if (! $progress['is_completed']) {
                    throw new RuntimeException('Bạn chưa hoàn thành đủ điều kiện để nhận thưởng nhiệm vụ này.');
                }

                $rewardValue = max(0, (int) $freshMission->reward_value);
                $idempotencyKey = "mission:{$freshMission->id}:user:{$lockedUser->id}:{$periodKey}";

                if ($freshMission->reward_type === Mission::REWARD_WALLET_BONUS && $rewardValue > 0) {
                    if (! $this->budgetGuard->consumePromoBudget($rewardValue, $settings, includeMissionsDaily: true)) {
                        throw new RuntimeException('Ngân sách thưởng nhiệm vụ hôm nay đã tạm hết. Vui lòng quay lại nhận thưởng vào ngày mai nhé!');
                    }
                }

                /** @var MissionClaim $claim */
                $claim = MissionClaim::query()->create([
                    'mission_id' => $freshMission->id,
                    'user_id' => $lockedUser->id,
                    'period_key' => $periodKey,
                    'idempotency_key' => $idempotencyKey,
                    'reward_type' => $freshMission->reward_type,
                    'reward_value' => $rewardValue,
                    'status' => MissionClaim::STATUS_CLAIMED,
                    'claimed_at' => now(),
                ]);

                match ($freshMission->reward_type) {
                    Mission::REWARD_WALLET_BONUS => $this->dispatchWalletBonusReward($lockedUser, $freshMission, $claim, $rewardValue),
                    Mission::REWARD_BOOST_TICKET => $this->dispatchBoostTicketReward($lockedUser, $freshMission, $claim, $rewardValue, $settings),
                    Mission::REWARD_VIP_TRIAL_DAYS => $this->dispatchVipTrialReward($lockedUser, $rewardValue, $idempotencyKey),
                    default => throw new RuntimeException('Loại phần thưởng nhiệm vụ không được hỗ trợ.'),
                };

                return $claim->load('mission');
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Bạn đã nhận thưởng nhiệm vụ này trong kỳ hiện tại rồi.');
        }
    }

    private function dispatchWalletBonusReward(User $user, Mission $mission, MissionClaim $claim, int $rewardVnd): void
    {
        if ($rewardVnd <= 0) {
            return;
        }

        $this->walletService->creditPromoBonus(
            $user,
            $rewardVnd,
            $claim,
            "Thưởng hoàn thành nhiệm vụ: {$mission->title}",
        );
    }

    private function dispatchBoostTicketReward(
        User $user,
        Mission $mission,
        MissionClaim $claim,
        int $rewardPercent,
        AppSetting $settings,
    ): void {
        $boostPercent = max(1, min(30, $rewardPercent));
        $ttlHours = max(1, (int) ($mission->boost_ticket_ttl_hours ?: self::CHECKIN_BOOST_TTL_HOURS));

        UserBoostTicket::query()->create([
            'user_id' => $user->id,
            'source' => UserBoostTicket::SOURCE_MISSION,
            'source_id' => $claim->id,
            'boost_percent' => $boostPercent,
            'max_bonus_vnd' => $this->resolveTicketMaxBonusVnd($settings),
            'status' => UserBoostTicket::STATUS_ACTIVE,
            'expires_at' => now()->addHours($ttlHours),
        ]);
    }

    private function dispatchVipTrialReward(User $user, int $days, string $idempotencyKey): void
    {
        $grantDays = max(1, $days);

        app(VipService::class)->grantTrialDays(
            $user,
            $grantDays,
            VipSubscription::METHOD_MISSION_REWARD,
            $idempotencyKey,
        );
    }

    /**
     * @param  array<string, array{count: int, comm_vnd: int}>  $metricsCache
     * @return array{
     *     current_count: int,
     *     target_count: int,
     *     current_comm_vnd: int,
     *     min_net_commission_vnd: int,
     *     progress_percent: int,
     *     is_completed: bool
     * }
     */
    private function evaluateMissionProgress(User $user, Mission $mission, array &$metricsCache): array
    {
        $targetCount = max(1, (int) $mission->target_count);
        $minCommVnd = max(0, (int) $mission->min_net_commission_vnd);

        $metrics = match ($mission->mission_type) {
            Mission::TYPE_LINK_TELEGRAM => [
                'count' => $user->telegram_id !== null ? 1 : 0,
                'comm_vnd' => 0,
            ],
            Mission::TYPE_PROFILE_BANK_SETUP => [
                'count' => $user->hasBankInfo() ? 1 : 0,
                'comm_vnd' => 0,
            ],
            Mission::TYPE_FIRST_UNLOCKED_ORDER => $metricsCache['unlocked_orders_all'] ??= $this->queryUnlockedOrderMetrics($user),
            Mission::TYPE_MONTHLY_ORDERS => $metricsCache['unlocked_orders_month'] ??= $this->queryMonthlyUnlockedOrderMetrics($user),
            Mission::TYPE_FIRST_QUALIFIED_REFERRAL => $this->resolveQualifiedReferralMetrics($user, $minCommVnd, $metricsCache),
            default => ['count' => 0, 'comm_vnd' => 0],
        };

        $currentCount = max(0, (int) $metrics['count']);
        $currentCommVnd = max(0, (int) $metrics['comm_vnd']);

        $countRatio = min(1.0, $currentCount / $targetCount);
        if ($minCommVnd > 0) {
            $commRatio = min(1.0, $currentCommVnd / $minCommVnd);
            $progressPercent = (int) floor(min($countRatio, $commRatio) * 100);
            $isCompleted = $currentCount >= $targetCount && $currentCommVnd >= $minCommVnd;
        } else {
            $progressPercent = (int) floor($countRatio * 100);
            $isCompleted = $currentCount >= $targetCount;
        }

        return [
            'current_count' => $currentCount,
            'target_count' => $targetCount,
            'current_comm_vnd' => $currentCommVnd,
            'min_net_commission_vnd' => $minCommVnd,
            'progress_percent' => $progressPercent,
            'is_completed' => $isCompleted,
        ];
    }

    /**
     * @return array{count: int, comm_vnd: int}
     */
    private function queryUnlockedOrderMetrics(User $user): array
    {
        $row = CashbackOrder::query()
            ->where('user_id', $user->id)
            ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
            ->where('has_clawback', false)
            ->selectRaw('COUNT(DISTINCT order_id) as total_count, COALESCE(SUM(net_commission_vnd), 0) as total_comm_vnd')
            ->first();

        return [
            'count' => (int) ($row->total_count ?? 0),
            'comm_vnd' => (int) ($row->total_comm_vnd ?? 0),
        ];
    }

    /**
     * @return array{count: int, comm_vnd: int}
     */
    private function queryMonthlyUnlockedOrderMetrics(User $user): array
    {
        $nowLocal = now(self::TIMEZONE);
        $appTz = (string) config('app.timezone', self::TIMEZONE);
        $monthStart = $nowLocal->copy()->startOfMonth()->setTimezone($appTz)->toDateTimeString();
        $monthEnd = $nowLocal->copy()->endOfMonth()->setTimezone($appTz)->toDateTimeString();

        $row = CashbackOrder::query()
            ->where('user_id', $user->id)
            ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
            ->where('has_clawback', false)
            ->whereRaw('COALESCE(unlocked_at, ordered_at, created_at) >= ? AND COALESCE(unlocked_at, ordered_at, created_at) <= ?', [$monthStart, $monthEnd])
            ->selectRaw('COUNT(DISTINCT order_id) as total_count, COALESCE(SUM(net_commission_vnd), 0) as total_comm_vnd')
            ->first();

        return [
            'count' => (int) ($row->total_count ?? 0),
            'comm_vnd' => (int) ($row->total_comm_vnd ?? 0),
        ];
    }

    /**
     * @param  array<string, array{count: int, comm_vnd: int}>  $metricsCache
     * @return array{count: int, comm_vnd: int}
     */
    private function resolveQualifiedReferralMetrics(User $user, int $minCommVnd, array &$metricsCache): array
    {
        if (! isset($metricsCache['qualified_referrals'])) {
            $count = Referral::query()
                ->where('referrer_id', $user->id)
                ->where('status', Referral::STATUS_QUALIFIED)
                ->where('fraud_status', Referral::FRAUD_CLEAN)
                ->count();

            $metricsCache['qualified_referrals'] = [
                'count' => $count,
                'comm_vnd' => 0,
            ];
        }

        if ($minCommVnd > 0 && ! isset($metricsCache['qualified_referrals_comm'])) {
            $commVnd = (int) CashbackOrder::query()
                ->join('referrals', 'referrals.referred_user_id', '=', 'cashback_orders.user_id')
                ->where('referrals.referrer_id', $user->id)
                ->where('referrals.status', Referral::STATUS_QUALIFIED)
                ->where('referrals.fraud_status', Referral::FRAUD_CLEAN)
                ->where('cashback_orders.payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                ->where('cashback_orders.has_clawback', false)
                ->sum('cashback_orders.net_commission_vnd');

            $metricsCache['qualified_referrals_comm'] = [
                'count' => $metricsCache['qualified_referrals']['count'],
                'comm_vnd' => $commVnd,
            ];

            return $metricsCache['qualified_referrals_comm'];
        }

        return $metricsCache['qualified_referrals_comm'] ?? $metricsCache['qualified_referrals'];
    }

    private function periodKeyFor(Mission $mission): string
    {
        if ($mission->period === Mission::PERIOD_MONTHLY) {
            return now(self::TIMEZONE)->format('Y-m');
        }

        return Mission::PERIOD_ONCE;
    }

    private function effectiveMissionsBudgetRemainingToday(AppSetting $settings): int
    {
        $missionsDaily = $this->budgetGuard->remainingToday(
            BudgetBucket::BUCKET_MISSIONS_DAILY,
            $settings->effectiveMissionsDailyBudgetVnd(),
        );
        $promoDaily = $this->budgetGuard->remainingToday(
            BudgetBucket::BUCKET_PROMO_DAILY,
            $settings->effectivePromoDailyBudgetVnd(),
        );
        $promoMonthly = $this->budgetGuard->remainingToday(
            BudgetBucket::BUCKET_PROMO_MONTHLY,
            $settings->effectivePromoMonthlyBudgetVnd(),
        );

        return min($missionsDaily, $promoDaily, $promoMonthly);
    }

    private function resolveTicketMaxBonusVnd(AppSetting $settings): int
    {
        $configuredCap = $settings->effectiveMaxOrderBonusVnd();

        return $configuredCap > 0
            ? min(self::DEFAULT_TICKET_MAX_BONUS_VND, $configuredCap)
            : self::DEFAULT_TICKET_MAX_BONUS_VND;
    }

    private function buildCheckinResultMessage(
        int $streakDay,
        int $actualRewardVnd,
        bool $budgetFallbackUsed,
        int $milestoneBoostPercent,
    ): string {
        $parts = ["Điểm danh thành công ngày {$streakDay}/7!"];

        if ($actualRewardVnd > 0) {
            $parts[] = 'Bạn nhận được +'.number_format($actualRewardVnd, 0, ',', '.').'đ vào ví Khả dụng.';
        } elseif ($budgetFallbackUsed) {
            $parts[] = 'Quỹ thưởng tiền mặt hôm nay đã đầy — bạn được tặng Vé tăng +'.self::FALLBACK_CHECKIN_BOOST_PERCENT.'% hoàn tiền (hiệu lực 24 giờ) thay thế.';
        }

        if ($milestoneBoostPercent > 0) {
            $parts[] = "Quà mốc ngày {$streakDay}: tặng thêm Vé tăng +{$milestoneBoostPercent}% hoàn tiền (hiệu lực 24 giờ).";
        }

        return implode(' ', $parts);
    }
}

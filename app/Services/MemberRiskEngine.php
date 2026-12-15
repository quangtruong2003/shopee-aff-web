<?php

namespace App\Services;

use App\Models\MemberRiskEvent;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Deterministic financial & behavioral risk scoring engine (T06 / US54).
 *
 * Strictly advisory:
 * - Only evaluates financial & behavioral signals (rapid withdrawal retries,
 *   bank-change + immediate high-share payout attempts, merge conflict bursts,
 *   repeated OTP/security-code failures, negative balance).
 * - Never penalizes VPN/IP changes or multi-device logins.
 * - Never auto-confiscates funds or mutates wallet balances.
 */
class MemberRiskEngine
{
    public const SIGNAL_RAPID_WITHDRAWAL_RETRIES = 'rapid_withdrawal_retries';

    public const SIGNAL_BANK_CHANGE_MAX_PAYOUT = 'bank_change_max_payout_attempt';

    public const SIGNAL_MERGE_CONFLICT_BURST = 'merge_conflict_burst';

    public const SIGNAL_REPEATED_OTP_FAILURES = 'repeated_otp_failures';

    public const SIGNAL_NEGATIVE_BALANCE = 'negative_balance';

    /**
     * @var array<string, string>
     */
    public const SIGNAL_LABELS = [
        self::SIGNAL_RAPID_WITHDRAWAL_RETRIES => 'Tạo lệnh rút tiền lặp nhanh bất thường',
        self::SIGNAL_BANK_CHANGE_MAX_PAYOUT => 'Đổi ngân hàng và rút gần toàn bộ số dư ngay sau đó',
        self::SIGNAL_MERGE_CONFLICT_BURST => 'Xung đột / thử hợp nhất tài khoản liên tiếp',
        self::SIGNAL_REPEATED_OTP_FAILURES => 'Nhập sai mã OTP / mã bảo mật nhiều lần',
        self::SIGNAL_NEGATIVE_BALANCE => 'Số dư ví khả dụng âm cần đối soát',
    ];

    /**
     * Non-financial network/device attributes that must NEVER trigger risk events.
     *
     * @var list<string>
     */
    public const IGNORED_NON_FINANCIAL_SIGNALS = [
        'vpn_ip',
        'ip_change',
        'ip_mismatch',
        'multi_device_login',
        'new_device_login',
        'user_agent_change',
    ];

    /**
     * @var array<string, int>
     */
    private const TIER_WEIGHTS = [
        MemberRiskEvent::TIER_LOW => 1,
        MemberRiskEvent::TIER_MEDIUM => 2,
        MemberRiskEvent::TIER_HIGH => 3,
        MemberRiskEvent::TIER_CRITICAL => 4,
    ];

    /**
     * @var list<string>
     */
    private const FORBIDDEN_CONTEXT_KEYS = [
        'bank_account_number',
        'bank_account_name',
        'password',
        'app_password',
        'confirmation_password',
        'otp',
        'token',
        'init_data',
        'secret',
    ];

    public function isIgnoredSignal(string $signalCode): bool
    {
        $normalized = strtolower(trim($signalCode));

        return in_array($normalized, self::IGNORED_NON_FINANCIAL_SIGNALS, true)
            || ! array_key_exists($normalized, self::SIGNAL_LABELS);
    }

    /**
     * Records a deterministic financial/behavioral risk signal.
     * Never creates events for VPN/IP-only or multi-device login signals, and never mutates balances.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordSignal(User $user, string $signalCode, string $tier, array $context = []): ?MemberRiskEvent
    {
        $normalizedCode = strtolower(trim($signalCode));
        if ($this->isIgnoredSignal($normalizedCode)) {
            return null;
        }

        if (! isset(self::TIER_WEIGHTS[$tier])) {
            throw new InvalidArgumentException("Unsupported risk tier: {$tier}");
        }

        $safeContext = $this->sanitizeContext($context);

        return DB::transaction(function () use ($user, $normalizedCode, $tier, $safeContext): MemberRiskEvent {
            $recentOpen = MemberRiskEvent::query()
                ->where('user_id', $user->id)
                ->where('signal_code', $normalizedCode)
                ->where('status', MemberRiskEvent::STATUS_OPEN)
                ->where('created_at', '>=', now()->subHour())
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($recentOpen instanceof MemberRiskEvent) {
                $nextTier = (self::TIER_WEIGHTS[$tier] > (self::TIER_WEIGHTS[$recentOpen->tier] ?? 0))
                    ? $tier
                    : $recentOpen->tier;

                $recentOpen->forceFill([
                    'tier' => $nextTier,
                    'context_json' => [...($recentOpen->context_json ?? []), ...$safeContext],
                ])->save();

                return $recentOpen->fresh();
            }

            $event = new MemberRiskEvent;
            $event->forceFill([
                'user_id' => $user->id,
                'tier' => $tier,
                'signal_code' => $normalizedCode,
                'context_json' => $safeContext,
                'status' => MemberRiskEvent::STATUS_OPEN,
                'created_at' => now(),
            ])->save();

            return $event;
        });
    }

    /**
     * Non-blocking wrapper for post-commit domain hooks (withdrawals, merges, OTP failures).
     * Never throws or mutates financial balances.
     */
    public function evaluateSafely(User $user, string $trigger = 'runtime'): void
    {
        try {
            if (! Schema::hasTable('member_risk_events')) {
                return;
            }

            $fresh = $user->fresh();
            if (! $fresh instanceof User) {
                return;
            }

            $this->evaluateUser($fresh);
        } catch (Throwable $e) {
            Log::warning('MemberRiskEngine advisory evaluation skipped.', [
                'trigger' => $trigger,
                'user_id' => $user->id,
                'exception_class' => $e::class,
            ]);
        }
    }

    /**
     * Evaluates deterministic financial & behavioral signals for a member.
     * Strictly read-only on user balances and wallet tables; only logs risk events.
     *
     * @return list<MemberRiskEvent>
     */
    public function evaluateUser(User $user): array
    {
        $events = [];
        $since24h = now()->subHours(24);

        // 1. Rapid withdrawal retries within 24 hours.
        if (Schema::hasTable('withdrawals')) {
            $recentWithdrawals = Withdrawal::query()
                ->where('user_id', $user->id)
                ->where('created_at', '>=', $since24h)
                ->orderByDesc('id')
                ->get(['id', 'amount_vnd', 'status', 'created_at']);

            if ($recentWithdrawals->count() >= 3) {
                $tier = $recentWithdrawals->count() >= 5
                    ? MemberRiskEvent::TIER_HIGH
                    : MemberRiskEvent::TIER_MEDIUM;

                $recorded = $this->recordSignal($user, self::SIGNAL_RAPID_WITHDRAWAL_RETRIES, $tier, [
                    'count_24h' => $recentWithdrawals->count(),
                    'total_amount_vnd' => (int) $recentWithdrawals->sum('amount_vnd'),
                ]);
                if ($recorded !== null) {
                    $events[] = $recorded;
                }
            }

            // 2. Bank change followed quickly by a max-balance (>= 80%) withdrawal attempt.
            if ($user->bank_changed_at !== null && $user->bank_changed_at->gte(now()->subHours(48))) {
                $postChangeWithdrawal = $recentWithdrawals
                    ->first(fn (Withdrawal $w): bool => $w->created_at !== null && $w->created_at->gte($user->bank_changed_at));

                if ($postChangeWithdrawal instanceof Withdrawal) {
                    $balanceBefore = max(0, (int) $user->available_balance) + (int) $postChangeWithdrawal->amount_vnd;
                    $share = $balanceBefore > 0 ? ((int) $postChangeWithdrawal->amount_vnd / $balanceBefore) : 0.0;

                    if ($share >= 0.8 && (int) $postChangeWithdrawal->amount_vnd >= 50000) {
                        $recorded = $this->recordSignal($user, self::SIGNAL_BANK_CHANGE_MAX_PAYOUT, MemberRiskEvent::TIER_HIGH, [
                            'withdrawal_id' => $postChangeWithdrawal->id,
                            'amount_vnd' => (int) $postChangeWithdrawal->amount_vnd,
                            'balance_share_percent' => (int) round($share * 100),
                            'hours_since_bank_change' => max(0, (int) $user->bank_changed_at->diffInHours($postChangeWithdrawal->created_at)),
                        ]);
                        if ($recorded !== null) {
                            $events[] = $recorded;
                        }
                    }
                }
            }
        }

        // 3. Merge conflict / abuse burst within 24 hours.
        if (Schema::hasTable('account_merge_requests')) {
            $mergeConflicts = DB::table('account_merge_requests')
                ->where(function ($query) use ($user): void {
                    $query->where('target_user_id', $user->id)
                        ->orWhere('source_user_id', $user->id);
                })
                ->whereIn('status', ['review', 'review_closed', 'cancelled', 'expired'])
                ->where('created_at', '>=', $since24h)
                ->count();

            if ($mergeConflicts >= 2) {
                $tier = $mergeConflicts >= 4 ? MemberRiskEvent::TIER_HIGH : MemberRiskEvent::TIER_MEDIUM;
                $recorded = $this->recordSignal($user, self::SIGNAL_MERGE_CONFLICT_BURST, $tier, [
                    'conflict_count_24h' => $mergeConflicts,
                ]);
                if ($recorded !== null) {
                    $events[] = $recorded;
                }
            }
        }

        // 4. Repeated OTP / security code verification failures within 24 hours.
        $otpFailureTotal = 0;
        if (Schema::hasTable('withdrawal_otp_challenges')) {
            $otpFailureTotal += (int) DB::table('withdrawal_otp_challenges')
                ->where('user_id', $user->id)
                ->where('created_at', '>=', $since24h)
                ->whereNull('consumed_at')
                ->sum('attempts');
        }
        if (Schema::hasTable('mini_app_security_codes')) {
            $otpFailureTotal += (int) DB::table('mini_app_security_codes')
                ->where('user_id', $user->id)
                ->where('created_at', '>=', $since24h)
                ->whereNull('consumed_at')
                ->sum('attempts');
        }

        if ($otpFailureTotal >= 5) {
            $tier = $otpFailureTotal >= 10 ? MemberRiskEvent::TIER_HIGH : MemberRiskEvent::TIER_MEDIUM;
            $recorded = $this->recordSignal($user, self::SIGNAL_REPEATED_OTP_FAILURES, $tier, [
                'failed_attempts_24h' => $otpFailureTotal,
            ]);
            if ($recorded !== null) {
                $events[] = $recorded;
            }
        }

        // 5. Negative available balance requiring operator reconciliation.
        if ((int) $user->available_balance < 0) {
            $recorded = $this->recordSignal($user, self::SIGNAL_NEGATIVE_BALANCE, MemberRiskEvent::TIER_HIGH, [
                'available_balance' => (int) $user->available_balance,
            ]);
            if ($recorded !== null) {
                $events[] = $recorded;
            }
        }

        return $events;
    }

    public function review(MemberRiskEvent $event, User $admin, string $status, string $note): MemberRiskEvent
    {
        abort_unless($admin->is_admin, 403);

        if (! in_array($status, [MemberRiskEvent::STATUS_REVIEWED, MemberRiskEvent::STATUS_DISMISSED], true)) {
            throw new InvalidArgumentException("Invalid risk review status: {$status}");
        }

        $trimmedNote = trim($note);
        if (mb_strlen($trimmedNote) < 5 || mb_strlen($trimmedNote) > 500) {
            throw new InvalidArgumentException('Ghi chú xử lý phải từ 5 đến 500 ký tự.');
        }

        return DB::transaction(function () use ($event, $admin, $status, $trimmedNote): MemberRiskEvent {
            /** @var MemberRiskEvent $locked */
            $locked = MemberRiskEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => $status,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $trimmedNote,
            ])->save();

            if (Schema::hasTable('telegram_operations_audit')) {
                DB::table('telegram_operations_audit')->insert([
                    'actor_id' => $admin->id,
                    'action' => 'risk_event_'.$status,
                    'subject' => 'risk:'.$locked->id.':u'.$locked->user_id,
                    'reason' => $trimmedNote,
                    'created_at' => now(),
                ]);
            }

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, scalar|null>
     */
    private function sanitizeContext(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (in_array($normalizedKey, self::FORBIDDEN_CONTEXT_KEYS, true)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $clean[(string) $key] = is_string($value) ? mb_substr($value, 0, 200) : $value;
            }
        }

        return $clean;
    }
}

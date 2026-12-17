<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReferralFraudService
{
    private const MAX_CHAIN_DEPTH = 15;

    /**
     * Computes a deterministic 64-char HMAC-SHA256 hash using config('app.key').
     */
    public function hmacHash(?string $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));
        if ($normalized === '') {
            return null;
        }

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    /**
     * Evaluates signup fraud rules for a candidate referrer -> referee binding.
     *
     * Hard blocks (`blocked`) prevent binding altogether.
     * Soft signals (`flagged`) allow binding in `flagged` status for admin review.
     *
     * @return array{
     *     status: string,
     *     fraud_status: string,
     *     blocked: bool,
     *     flagged: bool,
     *     score: int,
     *     fraud_score: int,
     *     risk_flags: list<string>,
     *     block_reason: ?string
     * }
     */
    public function evaluateSignupFraud(
        User $referrer,
        User $referee,
        ?string $ipHash,
        ?string $deviceHash,
        ?AppSetting $settings = null,
    ): array {
        $cfg = $settings ?? AppSetting::current();

        // 1. Hard blocks (never bind)
        if ((int) $referrer->id === (int) $referee->id) {
            return $this->blockedResult('self_referral');
        }

        $referrerCanonicalEmail = User::canonicalizeEmail($referrer->email);
        $refereeCanonicalEmail = User::canonicalizeEmail($referee->email);
        if (
            $referrerCanonicalEmail !== null
            && $refereeCanonicalEmail !== null
            && hash_equals($referrerCanonicalEmail, $refereeCanonicalEmail)
        ) {
            return $this->blockedResult('same_canonical_email');
        }

        $referrerGoogleId = trim((string) ($referrer->google_id ?? ''));
        $refereeGoogleId = trim((string) ($referee->google_id ?? ''));
        if ($referrerGoogleId !== '' && $refereeGoogleId !== '' && hash_equals($referrerGoogleId, $refereeGoogleId)) {
            return $this->blockedResult('same_google_id');
        }

        if (
            $referrer->telegram_id !== null
            && $referee->telegram_id !== null
            && (int) $referrer->telegram_id === (int) $referee->telegram_id
        ) {
            return $this->blockedResult('same_telegram_id');
        }

        if ($this->hasCircularReferralLoop($referrer, $referee)) {
            return $this->blockedResult('circular_referral_loop');
        }

        if ($referrer->isReferralFrozen()) {
            return $this->blockedResult('referrer_frozen');
        }

        if ((bool) $referrer->withdrawal_locked) {
            return $this->blockedResult('referrer_withdrawal_locked');
        }

        // 2. Soft flags (bind as flagged for admin review)
        $riskFlags = [];
        $score = 0;

        if ($ipHash !== null && $ipHash !== '') {
            if ($referrer->signup_ip_hash !== null && hash_equals((string) $referrer->signup_ip_hash, $ipHash)) {
                $riskFlags[] = 'same_signup_ip';
                $score += 40;
            }

            $ipDailyLimit = $cfg->effectiveReferralAutoFlagIpDailyLimit();
            $recentIpCount = Referral::query()
                ->where('signup_ip_hash', $ipHash)
                ->where('created_at', '>=', now()->subDay())
                ->count();

            if ($recentIpCount >= $ipDailyLimit) {
                $riskFlags[] = 'ip_velocity_exceeded';
                $score += 35;
            }
        }

        if ($deviceHash !== null && $deviceHash !== '') {
            if ($referrer->signup_device_hash !== null && hash_equals((string) $referrer->signup_device_hash, $deviceHash)) {
                $riskFlags[] = 'same_signup_device';
                $score += 45;
            }

            $recentDeviceCount = Referral::query()
                ->where('signup_device_hash', $deviceHash)
                ->where('created_at', '>=', now()->subDay())
                ->count();

            if ($recentDeviceCount >= 2) {
                $riskFlags[] = 'device_reused_24h';
                $score += 35;
            }
        }

        if ($cfg->shouldReferralBlockSameBankAccount()) {
            $refereeBankHash = $referee->bank_account_hash;
            if (is_string($refereeBankHash) && $refereeBankHash !== '') {
                $matchesReferrerBank = is_string($referrer->bank_account_hash)
                    && $referrer->bank_account_hash !== ''
                    && hash_equals($referrer->bank_account_hash, $refereeBankHash);

                $matchesSiblingBank = ! $matchesReferrerBank && User::query()
                    ->where('referred_by_user_id', $referrer->id)
                    ->where('id', '!=', $referee->id)
                    ->where('bank_account_hash', $refereeBankHash)
                    ->exists();

                if ($matchesReferrerBank || $matchesSiblingBank) {
                    $riskFlags[] = 'same_bank_account';
                    $score += 60;
                }
            }
        }

        $riskFlags = array_values(array_unique($riskFlags));
        $score = min(100, $score);
        $isFlagged = $riskFlags !== [];
        $fraudStatus = $isFlagged ? Referral::FRAUD_FLAGGED : Referral::FRAUD_CLEAN;

        return [
            'status' => $fraudStatus,
            'fraud_status' => $fraudStatus,
            'blocked' => false,
            'flagged' => $isFlagged,
            'score' => $score,
            'fraud_score' => $score,
            'risk_flags' => $riskFlags,
            'block_reason' => null,
        ];
    }

    /**
     * Detects whether `$user`'s bank_account_hash collides with their referrer, sibling referees,
     * or any referee they referred. When `referral_block_same_bank_account` is enabled and a
     * collision is found, flags affected Referral rows atomically and returns true.
     */
    public function checkBankCollisionForUser(User $user): bool
    {
        $settings = AppSetting::current();
        if (! $settings->shouldReferralBlockSameBankAccount()) {
            return false;
        }

        $freshUser = User::query()->whereKey($user->id)->first() ?? $user;
        $hash = $freshUser->bank_account_hash;
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        $affectedReferralIds = $this->findBankCollidingReferralIds($freshUser, $hash);
        if ($affectedReferralIds === []) {
            return false;
        }

        sort($affectedReferralIds, SORT_NUMERIC);

        DB::transaction(function () use ($affectedReferralIds): void {
            foreach ($affectedReferralIds as $referralId) {
                /** @var Referral|null $locked */
                $locked = Referral::query()->whereKey($referralId)->lockForUpdate()->first();
                if ($locked === null) {
                    continue;
                }

                if (
                    $locked->status === Referral::STATUS_REJECTED_FRAUD
                    || $locked->fraud_status === Referral::FRAUD_BLOCKED
                ) {
                    continue;
                }

                $flags = is_array($locked->risk_flags_json) ? $locked->risk_flags_json : [];
                $alreadyHasBankFlag = in_array('same_bank_account', $flags, true);
                if (! $alreadyHasBankFlag) {
                    $flags[] = 'same_bank_account';
                }

                $locked->status = Referral::STATUS_FLAGGED;
                $locked->fraud_status = Referral::FRAUD_FLAGGED;
                $locked->risk_flags_json = array_values(array_unique($flags));
                $locked->fraud_score = min(
                    100,
                    $alreadyHasBankFlag
                        ? max((int) $locked->fraud_score, 60)
                        : ((int) $locked->fraud_score + 60),
                );
                $locked->save();
            }
        });

        return true;
    }

    /**
     * Read-only anti-fraud risk assessment displayed to admins reviewing a withdrawal.
     *
     * @return array{score: int, level: string, badges: array<int, string>}
     */
    public function withdrawalRiskSummary(User $user): array
    {
        $score = 0;
        $badges = [];

        if ($user->isReferralFrozen()) {
            $score += 50;
            $badges[] = 'Tài khoản đang bị đóng băng chương trình giới thiệu';
        }

        $hash = $user->bank_account_hash;
        if (is_string($hash) && $hash !== '' && $this->findBankCollidingReferralIds($user, $hash) !== []) {
            $score += 45;
            $badges[] = 'Trùng tài khoản ngân hàng với người giới thiệu hoặc bạn được mời';
        }

        if ($this->hasHighReferralBalanceShare($user)) {
            $score += 20;
            $badges[] = 'Trên 80% số dư khả dụng đến từ hoa hồng giới thiệu';
        }

        if ($user->created_at !== null && $user->created_at->gt(now()->subDays(7))) {
            $score += 15;
            $badges[] = 'Tài khoản mới tạo dưới 7 ngày';
        }

        $flaggedMadeCount = Referral::query()
            ->where('referrer_id', $user->id)
            ->where(function (Builder $query): void {
                $query->where('fraud_status', Referral::FRAUD_FLAGGED)
                    ->orWhere('status', Referral::STATUS_FLAGGED);
            })
            ->count();

        if ($flaggedMadeCount > 0) {
            $score += 25;
            $badges[] = "Có {$flaggedMadeCount} lượt giới thiệu đang nghi ngờ gian lận";
        } else {
            $incomingFlagged = Referral::query()
                ->where('referred_user_id', $user->id)
                ->where(function (Builder $query): void {
                    $query->where('fraud_status', Referral::FRAUD_FLAGGED)
                        ->orWhere('status', Referral::STATUS_FLAGGED);
                })
                ->exists();

            if ($incomingFlagged) {
                $score += 20;
                $badges[] = 'Lượt giới thiệu đăng ký đang bị gắn cờ kiểm duyệt';
            }
        }

        $score = min(100, $score);
        $level = match (true) {
            $score >= 50 => 'high',
            $score >= 25 => 'medium',
            default => 'low',
        };

        return [
            'score' => $score,
            'level' => $level,
            'badges' => $badges,
        ];
    }

    /**
     * Walks up `$referrer->referred_by_user_id` up to MAX_CHAIN_DEPTH levels to reject
     * any cycle or back-edge involving `$referee`.
     */
    private function hasCircularReferralLoop(User $referrer, User $referee): bool
    {
        $visited = [(int) $referrer->id => true];
        $cursorId = $referrer->referred_by_user_id !== null ? (int) $referrer->referred_by_user_id : null;

        for ($depth = 0; $depth < self::MAX_CHAIN_DEPTH && $cursorId !== null; $depth++) {
            if ($cursorId === (int) $referee->id || isset($visited[$cursorId])) {
                return true;
            }

            $visited[$cursorId] = true;
            $next = User::query()->whereKey($cursorId)->value('referred_by_user_id');
            $cursorId = $next !== null ? (int) $next : null;
        }

        return false;
    }

    /**
     * Returns deduplicated IDs of all Referral rows affected by a bank_account_hash collision
     * involving `$user` (either as referee against referrer/siblings, or as referrer against referees).
     *
     * @return list<int>
     */
    private function findBankCollidingReferralIds(User $user, string $hash): array
    {
        $affectedIds = [];

        // Case 1: $user is a referee — check referrer and sibling referees under the same referrer.
        $incomingReferral = Referral::query()
            ->where('referred_user_id', $user->id)
            ->first();

        if ($incomingReferral !== null) {
            $referrerMatches = User::query()
                ->whereKey($incomingReferral->referrer_id)
                ->where('bank_account_hash', $hash)
                ->exists();

            if ($referrerMatches) {
                $affectedIds[] = (int) $incomingReferral->id;
            }

            $siblingReferralIds = Referral::query()
                ->where('referrer_id', $incomingReferral->referrer_id)
                ->where('referred_user_id', '!=', $user->id)
                ->whereHas('referredUser', static function (Builder $query) use ($hash): void {
                    $query->where('bank_account_hash', $hash);
                })
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($siblingReferralIds !== []) {
                $affectedIds[] = (int) $incomingReferral->id;
                $affectedIds = array_merge($affectedIds, $siblingReferralIds);
            }
        }

        // Case 2: $user is a referrer — check all referees under $user.
        $childReferralIds = Referral::query()
            ->where('referrer_id', $user->id)
            ->whereHas('referredUser', static function (Builder $query) use ($hash): void {
                $query->where('bank_account_hash', $hash);
            })
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($childReferralIds !== []) {
            $affectedIds = array_merge($affectedIds, $childReferralIds);
        }

        return array_values(array_unique($affectedIds));
    }

    /**
     * Checks if strictly more than 80% of credited/available funds came from referral commissions.
     */
    private function hasHighReferralBalanceShare(User $user): bool
    {
        $totalAvailableCredits = (int) WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where('amount_vnd', '>', 0)
            ->where('type', '!=', WalletTransaction::TYPE_WITHDRAWAL_REFUND)
            ->sum('amount_vnd');

        if ($totalAvailableCredits > 0) {
            $referralCredits = (int) WalletTransaction::query()
                ->where('user_id', $user->id)
                ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
                ->where('type', WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE)
                ->where('amount_vnd', '>', 0)
                ->sum('amount_vnd');

            return ($referralCredits * 100) > ($totalAvailableCredits * 80);
        }

        $availableBalance = (int) $user->available_balance;
        if ($availableBalance <= 0) {
            return false;
        }

        $availableReferralCommissions = (int) ReferralCommission::query()
            ->where('referrer_id', $user->id)
            ->where('status', ReferralCommission::STATUS_AVAILABLE)
            ->sum('commission_vnd');

        return ($availableReferralCommissions * 100) > ($availableBalance * 80);
    }

    /**
     * @return array{
     *     status: string,
     *     fraud_status: string,
     *     blocked: bool,
     *     flagged: bool,
     *     score: int,
     *     fraud_score: int,
     *     risk_flags: list<string>,
     *     block_reason: ?string
     * }
     */
    private function blockedResult(string $reason): array
    {
        return [
            'status' => Referral::FRAUD_BLOCKED,
            'fraud_status' => Referral::FRAUD_BLOCKED,
            'blocked' => true,
            'flagged' => false,
            'score' => 100,
            'fraud_score' => 100,
            'risk_flags' => [$reason],
            'block_reason' => $reason,
        ];
    }
}

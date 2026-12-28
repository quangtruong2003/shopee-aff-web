<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\Referral;
use App\Models\ReferralClick;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReferralService
{
    public const ATTR_COOKIE = 'ref_attribution';

    public const DEVICE_COOKIE = 'sp_dev_id';

    public const SESSION_KEY = 'referral.attribution';

    private const DEVICE_COOKIE_TTL_MINUTES = 259200;

    private const BOT_USER_AGENT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|facebot|whatsapp|telegrambot|twitterbot|linkedinbot|discordbot|pinterest|bingpreview|google-inspectiontool|lighthouse|headlesschrome|curl\/|wget\/|python-requests|go-http-client|scrapy|ahrefs|semrush|mj12bot|dotbot|petalbot|bytespider|yandex|baiduspider|duckduckbot/i';

    public function __construct(
        private ReferralFraudService $fraudService,
        private WalletService $walletService,
        private MarginGuardrailService $guardrailService,
        private BudgetGuardService $budgetGuard,
        private AdminAuditLogService $auditLog,
    ) {}

    /**
     * Captures a referral click, persists ReferralClick, and returns cookie attribution payload
     * respecting `referral_attribution_mode` (first_touch never overwrites an unexpired cookie).
     *
     * @return array{referrer_id: int, code: string, click_id: int, landed_at: int, expires_at: int}|null
     */
    public function captureClick(string $code, Request $request, string $landingPath = '/'): ?array
    {
        $settings = AppSetting::current();
        if (! $settings->isReferralEnabled()) {
            return null;
        }

        if ($this->isBotOrPrefetch($request)) {
            return null;
        }

        $normalizedCode = $this->normalizeCode($code);
        if ($normalizedCode === null) {
            return null;
        }

        $referrer = User::query()->where('referral_code', $normalizedCode)->first();
        if ($referrer === null || $referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
            return null;
        }

        if ($request->user() !== null && (int) $request->user()->id === (int) $referrer->id) {
            return null;
        }

        $existingPayload = $this->currentAttributionPayload($request);
        $now = now();

        $cleanLanding = '/'.ltrim(trim($landingPath), '/');
        $refererHost = $this->extractRefererHost($request);
        $utmSourceRaw = trim((string) $request->query('utm_source', ''));

        $click = ReferralClick::query()->create([
            'referrer_id' => $referrer->id,
            'referral_code' => $referrer->referral_code,
            'landing_path' => mb_substr($cleanLanding, 0, 255),
            'ip_hash' => $this->fraudService->hmacHash($request->ip()),
            'ua_hash' => $this->fraudService->hmacHash($request->userAgent()),
            'device_hash' => $this->resolveDeviceHash($request),
            'referer_host' => $refererHost,
            'utm_source' => $utmSourceRaw !== '' ? mb_substr($utmSourceRaw, 0, 64) : null,
            'created_at' => $now,
        ]);

        // In first_touch mode, never overwrite an existing valid unexpired attribution cookie.
        if (
            $existingPayload !== null
            && $settings->effectiveReferralAttributionMode() === 'first_touch'
        ) {
            return $existingPayload;
        }

        $ttlDays = $settings->effectiveReferralCookieTtlDays();
        $expiresAt = $now->copy()->addDays($ttlDays);

        return [
            'referrer_id' => (int) $referrer->id,
            'code' => (string) $referrer->referral_code,
            'click_id' => (int) $click->id,
            'landed_at' => $now->timestamp,
            'expires_at' => $expiresAt->timestamp,
        ];
    }

    /**
     * Reads and validates an active, unexpired referral attribution payload from cookie or session.
     *
     * @return array{referrer_id: int, code: string, click_id: int, landed_at: int, expires_at: int}|null
     */
    public function currentAttributionPayload(?Request $request = null): ?array
    {
        $req = $request ?? request();
        if (! $req instanceof Request) {
            return null;
        }

        $candidates = [];

        $rawCookie = $req->cookie(self::ATTR_COOKIE);
        if (is_string($rawCookie) && trim($rawCookie) !== '') {
            $decoded = json_decode($rawCookie, true);
            if (is_array($decoded)) {
                $candidates[] = $decoded;
            }
        } elseif (is_array($rawCookie)) {
            $candidates[] = $rawCookie;
        }

        if ($req->hasSession()) {
            $sessionPayload = $req->session()->get(self::SESSION_KEY);
            if (is_array($sessionPayload)) {
                $candidates[] = $sessionPayload;
            }
        }

        $nowTs = now()->timestamp;

        foreach ($candidates as $candidate) {
            $referrerId = is_numeric($candidate['referrer_id'] ?? null) ? (int) $candidate['referrer_id'] : 0;
            $code = $this->normalizeCode((string) ($candidate['code'] ?? ''));
            $clickId = is_numeric($candidate['click_id'] ?? null) ? (int) $candidate['click_id'] : 0;
            $landedAt = is_numeric($candidate['landed_at'] ?? null) ? (int) $candidate['landed_at'] : 0;
            $expiresAt = is_numeric($candidate['expires_at'] ?? null) ? (int) $candidate['expires_at'] : 0;

            if ($referrerId > 0 && $code !== null && $expiresAt > $nowTs) {
                return [
                    'referrer_id' => $referrerId,
                    'code' => $code,
                    'click_id' => $clickId,
                    'landed_at' => $landedAt,
                    'expires_at' => $expiresAt,
                ];
            }
        }

        return null;
    }

    /**
     * Returns the current active attribution referral code from cookie/session, if unexpired.
     */
    public function currentAttributionCode(?Request $request = null): ?string
    {
        return $this->currentAttributionPayload($request)['code'] ?? null;
    }

    /**
     * Ensures the browser carries a server-issued signed HttpOnly random device cookie (`sp_dev_id`)
     * for accurate per-browser anti-fraud detection without colliding across shared UA headers.
     */
    public function ensureDeviceCookie(Request $request): string
    {
        $existing = $this->readDeviceToken($request);
        if ($existing !== null) {
            return $existing;
        }

        $token = bin2hex(random_bytes(16));
        $request->attributes->set(self::DEVICE_COOKIE, $token);

        Cookie::queue(cookie(
            name: self::DEVICE_COOKIE,
            value: $token,
            minutes: self::DEVICE_COOKIE_TTL_MINUTES,
            path: '/',
            domain: config('session.domain'),
            secure: (bool) (config('session.secure') ?? $request->isSecure()),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        ));

        return $token;
    }

    public function isBotOrPrefetchRequest(Request $request): bool
    {
        return $this->isBotOrPrefetch($request);
    }

    /**
     * Atomically binds a newly registered user to a referrer from an explicit code or cookie/session.
     * Persists signup IP/device hashes via forceFill() even if no referral is attached.
     */
    public function bindOnSignup(
        User $newUser,
        ?string $explicitCode = null,
        ?Request $request = null,
        string $source = 'web',
    ): ?Referral {
        $ipHash = $request !== null ? $this->fraudService->hmacHash($request->ip()) : null;
        $deviceHash = $request !== null ? $this->resolveDeviceHash($request) : null;

        $this->persistSignupFingerprints($newUser, $ipHash, $deviceHash);

        $settings = AppSetting::current();
        if (! $settings->isReferralEnabled()) {
            return null;
        }

        $attribution = $request !== null ? $this->currentAttributionPayload($request) : null;
        $candidateCode = $this->normalizeCode($explicitCode);
        $clickId = null;

        if ($candidateCode !== null) {
            if ($attribution !== null && $attribution['code'] === $candidateCode && $attribution['click_id'] > 0) {
                $clickId = $attribution['click_id'];
            }
        } elseif ($attribution !== null) {
            $candidateCode = $attribution['code'];
            $clickId = $attribution['click_id'] > 0 ? $attribution['click_id'] : null;
        }

        if ($candidateCode === null) {
            return null;
        }

        $referrer = User::query()->where('referral_code', $candidateCode)->first();
        if ($referrer === null) {
            return null;
        }

        $result = $this->bindLocked(
            $newUser,
            $referrer,
            $candidateCode,
            $clickId,
            $ipHash,
            $deviceHash,
            $source,
            $settings,
        );

        if ($result['referral'] !== null) {
            $newUser->refresh();

            if ($request !== null) {
                if ($request->hasSession()) {
                    $request->session()->forget(self::SESSION_KEY);
                }

                if ($request->cookies->has(self::ATTR_COOKIE)) {
                    Cookie::queue(Cookie::forget(self::ATTR_COOKIE));
                }
            }
        }

        return $result['referral'];
    }

    /**
     * Allows a newly created account without orders to bind a referral code within the post-signup window.
     *
     * @throws RuntimeException
     */
    public function bindPostSignup(User $user, string $code, Request $request): Referral
    {
        $settings = AppSetting::current();
        if (! $settings->isReferralEnabled()) {
            throw new RuntimeException('Chương trình giới thiệu hiện đang tạm dừng.');
        }

        $windowHours = $settings->effectiveReferralPostSignupBindHours();
        if ($windowHours <= 0) {
            throw new RuntimeException('Hệ thống hiện không hỗ trợ nhập mã giới thiệu sau khi đăng ký.');
        }

        if ($user->created_at === null || $user->created_at->lt(now()->subHours($windowHours))) {
            throw new RuntimeException("Chỉ có thể nhập mã giới thiệu trong vòng {$windowHours} giờ kể từ khi tạo tài khoản.");
        }

        if ($user->referred_by_user_id !== null || Referral::query()->where('referred_user_id', $user->id)->exists()) {
            throw new RuntimeException('Tài khoản của bạn đã được gắn mã giới thiệu trước đó.');
        }

        if (CashbackOrder::query()->where('user_id', $user->id)->exists()) {
            throw new RuntimeException('Không thể nhập mã giới thiệu sau khi tài khoản đã phát sinh đơn hàng.');
        }

        $normalizedCode = $this->normalizeCode($code);
        if ($normalizedCode === null) {
            throw new RuntimeException('Mã giới thiệu không hợp lệ. Vui lòng kiểm tra lại.');
        }

        $referrer = User::query()->where('referral_code', $normalizedCode)->first();
        if ($referrer === null) {
            throw new RuntimeException('Mã giới thiệu không tồn tại. Vui lòng kiểm tra lại.');
        }

        if ((int) $referrer->id === (int) $user->id) {
            throw new RuntimeException('Bạn không thể tự nhập mã giới thiệu của chính mình.');
        }

        if ($referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
            throw new RuntimeException('Mã giới thiệu này hiện không khả dụng.');
        }

        $ipHash = $this->fraudService->hmacHash($request->ip());
        $deviceHash = $this->resolveDeviceHash($request);
        $this->persistSignupFingerprints($user, $ipHash, $deviceHash);

        $result = $this->bindLocked(
            $user,
            $referrer,
            $normalizedCode,
            null,
            $ipHash,
            $deviceHash,
            'manual',
            $settings,
            requireZeroOrders: true,
        );

        if ($result['referral'] instanceof Referral) {
            $user->refresh();

            return $result['referral'];
        }

        throw new RuntimeException($this->blockReasonMessage($result['error']));
    }

    /**
     * Resolves a buyer's active referrer tier and order commission rate.
     *
     * @return array{referral: ?Referral, referrer: ?User, tier_key: string, rate_percent: int}
     */
    public function resolveReferrerOrderRate(User $buyer, ?AppSetting $settings = null): array
    {
        $default = [
            'referral' => null,
            'referrer' => null,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 0,
        ];

        $cfg = $settings ?? AppSetting::current();
        if (! $cfg->isReferralEnabled()) {
            return $default;
        }

        $referral = Referral::query()
            ->where('referred_user_id', $buyer->id)
            ->first();

        if (! $this->isReferralEligibleForRewards($referral)) {
            return $default;
        }

        $referrer = User::query()->whereKey($referral->referrer_id)->first();
        if ($referrer === null || $referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
            return $default;
        }

        $tierConfig = $cfg->effectiveReferralTierConfig();
        $tierKey = (string) ($referrer->referral_tier ?: ReferralCommission::TIER_BRONZE);
        if (! isset($tierConfig[$tierKey])) {
            $tierKey = ReferralCommission::TIER_BRONZE;
        }

        $ratePercent = max(0, (int) ($tierConfig[$tierKey]['order_rate'] ?? 0));

        return [
            'referral' => $referral,
            'referrer' => $referrer,
            'tier_key' => $tierKey,
            'rate_percent' => $ratePercent,
        ];
    }

    /**
     * Idempotently syncs a pending referral commission for a CashbackOrder (create, delta-adjust,
     * or reverse on cancellation) inside a row-locked transaction.
     *
     * @param  array<string, mixed>|null  $guardrailResult
     */
    public function syncOrderCommission(CashbackOrder $order, ?array $guardrailResult = null): ?ReferralCommission
    {
        return DB::transaction(function () use ($order, $guardrailResult): ?ReferralCommission {
            /** @var CashbackOrder|null $lockedOrder */
            $lockedOrder = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($lockedOrder === null || $lockedOrder->user_id === null) {
                return null;
            }

            $idempotencyKey = "ref_order:{$lockedOrder->id}";

            /** @var ReferralCommission|null $existing */
            $existing = ReferralCommission::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            // Order cancelled -> reverse any active pending/holding/available commission idempotently.
            if ($lockedOrder->payout_status === CashbackOrder::PAYOUT_CANCELLED) {
                if ($existing === null || $existing->status === ReferralCommission::STATUS_REVERSED) {
                    return $existing;
                }

                return $this->reverseExistingCommissionLocked(
                    $existing,
                    "Hoàn tác hoa hồng giới thiệu do đơn #{$lockedOrder->order_id} bị hủy",
                    'Đơn hàng đã bị hủy',
                    null,
                );
            }

            // Clawback is handled exclusively by onOrderClawedBack().
            if ($lockedOrder->payout_status === CashbackOrder::PAYOUT_CLAWBACK || (bool) $lockedOrder->has_clawback) {
                return $existing;
            }

            // Reversed commissions are terminal; pending/holding/available rows may still be delta-adjusted.
            if ($existing !== null && $existing->status === ReferralCommission::STATUS_REVERSED) {
                return $existing;
            }

            $settings = AppSetting::current();
            if (! $settings->isReferralEnabled()) {
                return $existing;
            }

            $buyer = User::query()->whereKey($lockedOrder->user_id)->first();
            if ($buyer === null) {
                return $existing;
            }

            $resolved = $this->resolveReferrerOrderRate($buyer, $settings);
            $referral = $resolved['referral'];
            $referrer = $resolved['referrer'];
            $tierKey = $resolved['tier_key'];
            $ratePercent = $resolved['rate_percent'];

            if ($referral === null || $referrer === null) {
                return $existing;
            }

            $netCommissionVnd = max(0, (int) $lockedOrder->net_commission_vnd);
            $effectiveRate = $existing !== null ? (int) $existing->rate_percent : $ratePercent;

            if ($guardrailResult !== null && array_key_exists('referral_commission_vnd', $guardrailResult)) {
                $targetCommissionVnd = max(0, (int) $guardrailResult['referral_commission_vnd']);
                $rawCommissionVnd = max(
                    0,
                    (int) ($guardrailResult['raw_referral_commission_vnd']
                        ?? ($netCommissionVnd > 0 ? intdiv($netCommissionVnd * $effectiveRate, 100) : 0)),
                );
                $guardrailApplied = (bool) ($guardrailResult['margin_guardrail_applied']
                    ?? ($targetCommissionVnd < $rawCommissionVnd));
            } else {
                $calc = $this->guardrailService->calculateOrderPayouts(
                    netCommissionVnd: $netCommissionVnd,
                    baseCashbackRatePercent: (int) $lockedOrder->cashback_rate_percent,
                    requestedBuyerBoostPercent: 0,
                    requestedBuyerFixedBonusVnd: max(0, (int) $lockedOrder->boost_amount_vnd),
                    requestedReferrerRatePercent: $effectiveRate,
                    settings: $settings,
                );

                $targetCommissionVnd = (int) $calc['referral_commission_vnd'];
                $rawCommissionVnd = (int) $calc['raw_referral_commission_vnd'];
                $guardrailApplied = (bool) $calc['margin_guardrail_applied'];
            }

            if ($existing === null) {
                if ($targetCommissionVnd <= 0) {
                    return null;
                }

                /** @var User $lockedReferrer */
                $lockedReferrer = User::query()->whereKey($referrer->id)->lockForUpdate()->firstOrFail();

                $commission = ReferralCommission::query()->create([
                    'idempotency_key' => $idempotencyKey,
                    'referral_id' => $referral->id,
                    'referrer_id' => $lockedReferrer->id,
                    'referred_user_id' => $buyer->id,
                    'source_type' => ReferralCommission::SOURCE_ORDER,
                    'source_id' => $lockedOrder->id,
                    'tier_key' => $tierKey,
                    'rate_percent' => $effectiveRate,
                    'base_amount_vnd' => $netCommissionVnd,
                    'raw_commission_vnd' => $rawCommissionVnd,
                    'commission_vnd' => $targetCommissionVnd,
                    'margin_guardrail_applied' => $guardrailApplied,
                    'status' => ReferralCommission::STATUS_PENDING,
                ]);

                $this->walletService->addReferralPending(
                    $lockedReferrer,
                    $targetCommissionVnd,
                    $commission,
                    "Hoa hồng giới thiệu đơn #{$lockedOrder->order_id}",
                );

                return $commission;
            }

            $oldAmount = (int) $existing->commission_vnd;
            $delta = $targetCommissionVnd - $oldAmount;

            if (
                $delta === 0
                && (int) $existing->base_amount_vnd === $netCommissionVnd
                && (int) $existing->raw_commission_vnd === $rawCommissionVnd
                && (bool) $existing->margin_guardrail_applied === $guardrailApplied
            ) {
                return $existing;
            }

            /** @var User $lockedReferrer */
            $lockedReferrer = User::query()->whereKey($existing->referrer_id)->lockForUpdate()->firstOrFail();

            if ($targetCommissionVnd <= 0) {
                if ($oldAmount > 0) {
                    $this->adjustExistingCommissionBalanceLocked(
                        $lockedReferrer,
                        $existing,
                        -$oldAmount,
                        "Điều chỉnh hoa hồng giới thiệu về 0đ cho đơn #{$lockedOrder->order_id}",
                    );
                }

                $existing->base_amount_vnd = $netCommissionVnd;
                $existing->raw_commission_vnd = $rawCommissionVnd;
                $existing->commission_vnd = 0;
                $existing->margin_guardrail_applied = $guardrailApplied;
                $existing->status = ReferralCommission::STATUS_REVERSED;
                $existing->reversed_at = now();
                $existing->reversal_reason = 'Hoa hồng đơn hàng cập nhật về 0đ';
                $existing->save();

                return $existing->fresh();
            }

            $existing->base_amount_vnd = $netCommissionVnd;
            $existing->raw_commission_vnd = $rawCommissionVnd;
            $existing->commission_vnd = $targetCommissionVnd;
            $existing->margin_guardrail_applied = $guardrailApplied;
            $existing->save();

            if ($delta !== 0) {
                $this->adjustExistingCommissionBalanceLocked(
                    $lockedReferrer,
                    $existing,
                    $delta,
                    "Cập nhật hoa hồng giới thiệu đơn #{$lockedOrder->order_id}",
                );
            }

            return $existing->fresh();
        });
    }

    /**
     * Moves order's pending referral commission into holding with maturity timestamp,
     * evaluates the double-sided activation bonus, and recalculates referrer tier.
     */
    public function onOrderUnlocked(CashbackOrder $order): void
    {
        $referrerIdToRecalculate = DB::transaction(function () use ($order): ?int {
            /** @var CashbackOrder|null $lockedOrder */
            $lockedOrder = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($lockedOrder === null || $lockedOrder->user_id === null) {
                return null;
            }

            if ($lockedOrder->payout_status !== CashbackOrder::PAYOUT_UNLOCKED || (bool) $lockedOrder->has_clawback) {
                return null;
            }

            $settings = AppSetting::current();
            $holdDays = $settings->effectiveReferralHoldDays();
            $idempotencyKey = "ref_order:{$lockedOrder->id}";

            /** @var ReferralCommission|null $commission */
            $commission = ReferralCommission::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($commission === null && $settings->isReferralEnabled()) {
                $commission = $this->syncOrderCommission($lockedOrder);
                if ($commission !== null) {
                    $commission = ReferralCommission::query()
                        ->whereKey($commission->id)
                        ->lockForUpdate()
                        ->first();
                }
            }

            if ($commission !== null && $commission->status === ReferralCommission::STATUS_PENDING) {
                $commission->status = ReferralCommission::STATUS_HOLDING;
                $commission->hold_until = now()->addDays($holdDays);
                $commission->save();
            }

            /** @var Referral|null $referral */
            $referral = Referral::query()
                ->where('referred_user_id', $lockedOrder->user_id)
                ->lockForUpdate()
                ->first();

            if (! $this->isReferralEligibleForRewards($referral)) {
                return $commission?->referrer_id;
            }

            $referrerId = (int) $referral->referrer_id;
            $refereeId = (int) $referral->referred_user_id;

            // Lock both users in deterministic ascending ID order to avoid deadlocks.
            [$lockedReferrer, $lockedReferee] = $this->lockUsersOrdered($referrerId, $refereeId);
            if ($lockedReferrer === null || $lockedReferee === null) {
                return null;
            }

            if ($lockedReferrer->isReferralFrozen() || (bool) $lockedReferrer->withdrawal_locked) {
                return $lockedReferrer->id;
            }

            $cumulativeUnlockedNetComm = (int) CashbackOrder::query()
                ->where('user_id', $lockedReferee->id)
                ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                ->where('has_clawback', false)
                ->sum('net_commission_vnd');

            $qualifyingMinVnd = $settings->effectiveReferralQualifyingCommMinVnd();
            if ($cumulativeUnlockedNetComm >= $qualifyingMinVnd) {
                $dirty = false;

                if ($referral->status === Referral::STATUS_REGISTERED) {
                    $referral->status = Referral::STATUS_QUALIFIED;
                    $referral->qualified_at ??= now();
                    $dirty = true;
                }

                if ($settings->isReferralActivationBonusEnabled() && $referral->activation_bonus_paid_at === null) {
                    $disbursedOrZero = $this->disburseActivationBonusesLocked(
                        $referral,
                        $lockedReferrer,
                        $lockedReferee,
                        $cumulativeUnlockedNetComm,
                        $holdDays,
                        $settings,
                    );

                    if ($disbursedOrZero) {
                        $referral->activation_bonus_paid_at = now();
                        $dirty = true;
                    }
                }

                if ($dirty) {
                    $referral->save();
                }
            }

            return $lockedReferrer->id;
        });

        if ($referrerIdToRecalculate !== null) {
            $referrer = User::query()->whereKey($referrerIdToRecalculate)->first();
            if ($referrer !== null) {
                $this->recalculateTier($referrer);
            }
        }
    }

    /**
     * Atomically and idempotently reverses a referral commission when its source order is clawed back,
     * and reverts referral qualification / activation bonuses if remaining unlocked net commission drops
     * below the qualifying threshold.
     */
    public function onOrderClawedBack(CashbackOrder $order): void
    {
        $referrerId = DB::transaction(function () use ($order): ?int {
            /** @var ReferralCommission|null $commission */
            $commission = ReferralCommission::query()
                ->where('idempotency_key', "ref_order:{$order->id}")
                ->lockForUpdate()
                ->first();

            /** @var Referral|null $referral */
            $referral = null;
            if ($commission !== null) {
                $referral = Referral::query()
                    ->whereKey($commission->referral_id)
                    ->lockForUpdate()
                    ->first();
            } elseif ($order->user_id !== null) {
                $referral = Referral::query()
                    ->where('referred_user_id', $order->user_id)
                    ->lockForUpdate()
                    ->first();
            }

            $referrerId = $commission !== null
                ? (int) $commission->referrer_id
                : ($referral !== null ? (int) $referral->referrer_id : null);

            $lockedReferee = null;
            if ($referral !== null) {
                [, $lockedReferee] = $this->lockUsersOrdered(
                    (int) $referral->referrer_id,
                    (int) $referral->referred_user_id,
                );
            }

            if ($commission !== null && $commission->status !== ReferralCommission::STATUS_REVERSED) {
                $this->reverseExistingCommissionLocked(
                    $commission,
                    "Thu hồi hoa hồng giới thiệu đơn #{$order->order_id} (clawback)",
                    'Đơn hàng bị thu hồi hoa hồng (clawback)',
                    null,
                );
            }

            if ($referral !== null) {
                $settings = AppSetting::current();
                $qualifyingMinVnd = $settings->effectiveReferralQualifyingCommMinVnd();
                $remainingUnlockedNetComm = (int) CashbackOrder::query()
                    ->where('user_id', $referral->referred_user_id)
                    ->where('id', '!=', $order->id)
                    ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->where('has_clawback', false)
                    ->sum('net_commission_vnd');

                if ($remainingUnlockedNetComm < $qualifyingMinVnd) {
                    $dirty = false;

                    if ($referral->status === Referral::STATUS_QUALIFIED) {
                        $referral->status = Referral::STATUS_REGISTERED;
                        $dirty = true;
                    }

                    if ($referral->qualified_at !== null) {
                        $referral->qualified_at = null;
                        $dirty = true;
                    }

                    if ($referral->activation_bonus_paid_at !== null) {
                        $referral->activation_bonus_paid_at = null;
                        $dirty = true;
                    }

                    if ($dirty) {
                        $referral->save();
                    }

                    /** @var ReferralCommission|null $activationCommission */
                    $activationCommission = ReferralCommission::query()
                        ->where('idempotency_key', "ref_activation:{$referral->id}")
                        ->lockForUpdate()
                        ->first();

                    if ($activationCommission !== null && $activationCommission->status !== ReferralCommission::STATUS_REVERSED) {
                        $this->reverseExistingCommissionLocked(
                            $activationCommission,
                            "Thu hồi thưởng kích hoạt giới thiệu do đơn #{$order->order_id} bị clawback",
                            'Đơn đủ điều kiện bị thu hồi hoa hồng (clawback)',
                            null,
                        );
                    }

                    if ($lockedReferee !== null) {
                        $creditedWelcomeVnd = (int) WalletTransaction::query()
                            ->where('user_id', $lockedReferee->id)
                            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
                            ->where('reference_type', $referral->getMorphClass())
                            ->where('reference_id', $referral->id)
                            ->sum('amount_vnd');

                        $reversedWelcomeVnd = abs((int) WalletTransaction::query()
                            ->where('user_id', $lockedReferee->id)
                            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)
                            ->where('reference_type', $referral->getMorphClass())
                            ->where('reference_id', $referral->id)
                            ->sum('amount_vnd'));

                        $remainingWelcomeToReverse = max(0, $creditedWelcomeVnd - $reversedWelcomeVnd);
                        if ($remainingWelcomeToReverse > 0) {
                            $this->walletService->reversePromoBonus(
                                user: $lockedReferee,
                                amountVnd: $remainingWelcomeToReverse,
                                reference: $referral,
                                note: "Thu hồi thưởng chào mừng giới thiệu do đơn #{$order->order_id} bị clawback",
                            );
                        }
                    }
                }
            }

            return $referrerId;
        });

        if ($referrerId !== null) {
            $referrer = User::query()->whereKey($referrerId)->first();
            if ($referrer !== null) {
                $this->recalculateTier($referrer);
            }
        }
    }

    /**
     * Records a holding referral commission strictly for cash (VietQR) VIP upgrades.
     * Wallet-converted, admin-granted, and mission-reward VIP subscriptions earn 0%.
     */
    public function recordCashVipCommission(VipSubscription $subscription): ?ReferralCommission
    {
        if (
            $subscription->payment_method !== VipSubscription::METHOD_VIETQR
            || (int) $subscription->paid_amount_vnd <= 0
        ) {
            return null;
        }

        $settings = AppSetting::current();
        if (! $settings->isReferralEnabled()) {
            return null;
        }

        return DB::transaction(function () use ($subscription, $settings): ?ReferralCommission {
            $idempotencyKey = "ref_vip:{$subscription->id}";

            /** @var ReferralCommission|null $existing */
            $existing = ReferralCommission::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            /** @var VipSubscription|null $lockedSub */
            $lockedSub = VipSubscription::query()->whereKey($subscription->id)->lockForUpdate()->first();
            if (
                $lockedSub === null
                || $lockedSub->payment_method !== VipSubscription::METHOD_VIETQR
                || (int) $lockedSub->paid_amount_vnd <= 0
            ) {
                return null;
            }

            $referral = Referral::query()
                ->where('referred_user_id', $lockedSub->user_id)
                ->first();

            if (! $this->isReferralEligibleForRewards($referral)) {
                return null;
            }

            /** @var User|null $referrer */
            $referrer = User::query()->whereKey($referral->referrer_id)->lockForUpdate()->first();
            if ($referrer === null || $referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
                return null;
            }

            $tierConfig = $settings->effectiveReferralTierConfig();
            $tierKey = (string) ($referrer->referral_tier ?: ReferralCommission::TIER_BRONZE);
            if (! isset($tierConfig[$tierKey])) {
                $tierKey = ReferralCommission::TIER_BRONZE;
            }

            $vipRatePercent = max(0, (int) ($tierConfig[$tierKey]['vip_rate'] ?? 0));
            if ($vipRatePercent <= 0) {
                return null;
            }

            $paidVnd = (int) $lockedSub->paid_amount_vnd;
            $commissionVnd = intdiv($paidVnd * $vipRatePercent, 100);
            if ($commissionVnd <= 0) {
                return null;
            }

            $holdDays = $settings->effectiveReferralHoldDays();

            $commission = ReferralCommission::query()->create([
                'idempotency_key' => $idempotencyKey,
                'referral_id' => $referral->id,
                'referrer_id' => $referrer->id,
                'referred_user_id' => $lockedSub->user_id,
                'source_type' => ReferralCommission::SOURCE_VIP_CASH,
                'source_id' => $lockedSub->id,
                'tier_key' => $tierKey,
                'rate_percent' => $vipRatePercent,
                'base_amount_vnd' => $paidVnd,
                'raw_commission_vnd' => $commissionVnd,
                'commission_vnd' => $commissionVnd,
                'margin_guardrail_applied' => false,
                'status' => ReferralCommission::STATUS_HOLDING,
                'hold_until' => now()->addDays($holdDays),
            ]);

            $this->walletService->addReferralPending(
                $referrer,
                $commissionVnd,
                $commission,
                "Hoa hồng giới thiệu nâng cấp gói VIP #{$lockedSub->id}",
            );

            return $commission;
        });
    }

    /**
     * Releases all matured `holding` commissions whose referrer, referral, bank account,
     * and underlying source record pass re-verification.
     */
    public function releaseMaturedCommissions(): int
    {
        $now = now();
        $candidateIds = ReferralCommission::query()
            ->where('status', ReferralCommission::STATUS_HOLDING)
            ->where(function ($query) use ($now): void {
                $query->whereNull('hold_until')->orWhere('hold_until', '<=', $now);
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $releasedCount = 0;

        foreach ($candidateIds as $commissionId) {
            $released = DB::transaction(function () use ($commissionId): bool {
                /** @var ReferralCommission|null $locked */
                $locked = ReferralCommission::query()->whereKey($commissionId)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== ReferralCommission::STATUS_HOLDING) {
                    return false;
                }

                if ($locked->hold_until !== null && $locked->hold_until->gt(now())) {
                    return false;
                }

                if ((int) $locked->commission_vnd <= 0) {
                    return false;
                }

                /** @var User|null $referrer */
                $referrer = User::query()->whereKey($locked->referrer_id)->lockForUpdate()->first();
                if ($referrer === null || $referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
                    return false;
                }

                /** @var Referral|null $referral */
                $referral = Referral::query()->whereKey($locked->referral_id)->lockForUpdate()->first();
                if (
                    $referral === null
                    || $referral->fraud_status !== Referral::FRAUD_CLEAN
                    || ! in_array($referral->status, [Referral::STATUS_REGISTERED, Referral::STATUS_QUALIFIED], true)
                ) {
                    return false;
                }

                // Re-check bank collision at release time (flags colliding referrals if detected).
                if ($this->fraudService->checkBankCollisionForUser($referrer)) {
                    $referral->refresh();
                    if ($referral->fraud_status !== Referral::FRAUD_CLEAN) {
                        return false;
                    }
                }

                $referee = User::query()->whereKey($locked->referred_user_id)->first();
                if ($referee !== null && $this->fraudService->checkBankCollisionForUser($referee)) {
                    $referral->refresh();
                    if ($referral->fraud_status !== Referral::FRAUD_CLEAN) {
                        return false;
                    }
                }

                // Verify source integrity.
                if ($locked->source_type === ReferralCommission::SOURCE_ORDER) {
                    $order = CashbackOrder::query()->whereKey($locked->source_id)->first();
                    if (
                        $order === null
                        || $order->payout_status !== CashbackOrder::PAYOUT_UNLOCKED
                        || (bool) $order->has_clawback
                    ) {
                        return false;
                    }
                } elseif ($locked->source_type === ReferralCommission::SOURCE_VIP_CASH) {
                    $subscription = VipSubscription::query()->whereKey($locked->source_id)->first();
                    if (
                        $subscription === null
                        || $subscription->payment_method !== VipSubscription::METHOD_VIETQR
                        || ! in_array($subscription->status, [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED], true)
                    ) {
                        return false;
                    }
                }

                $operationId = $this->walletService->unlockReferralToAvailable(
                    $referrer,
                    (int) $locked->commission_vnd,
                    $locked,
                    "Mở khóa hoa hồng giới thiệu ({$locked->sourceTypeLabel()}) sang ví Khả dụng",
                );

                $locked->status = ReferralCommission::STATUS_AVAILABLE;
                $locked->available_at = now();
                $locked->operation_id = $operationId;
                $locked->save();

                return true;
            });

            if ($released) {
                $releasedCount++;
            }
        }

        return $releasedCount;
    }

    /**
     * Admin manual reversal of a referral commission with immutable audit logging.
     *
     * @throws RuntimeException
     */
    public function reverseCommissionByAdmin(
        ReferralCommission $commission,
        User $admin,
        string $reason,
    ): ReferralCommission {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new RuntimeException('Vui lòng nhập lý do thu hồi hoa hồng giới thiệu.');
        }

        return DB::transaction(function () use ($commission, $admin, $cleanReason): ReferralCommission {
            /** @var ReferralCommission $locked */
            $locked = ReferralCommission::query()->whereKey($commission->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ReferralCommission::STATUS_REVERSED) {
                throw new RuntimeException('Khoản hoa hồng này đã được thu hồi trước đó.');
            }

            $oldValues = [
                'status' => $locked->status,
                'commission_vnd' => (int) $locked->commission_vnd,
                'referrer_id' => (int) $locked->referrer_id,
            ];

            $updated = $this->reverseExistingCommissionLocked(
                $locked,
                "Admin thu hồi hoa hồng giới thiệu: {$cleanReason}",
                $cleanReason,
                $admin,
            );

            $this->auditLog->record(
                'referral.commission_reversed',
                $admin,
                $updated,
                $oldValues,
                [
                    'status' => $updated->status,
                    'reversed_by' => $admin->id,
                    'reversed_at' => $updated->reversed_at?->toIso8601String(),
                ],
                $cleanReason,
            );

            return $updated;
        });
    }

    /**
     * Freezes or unfreezes a referrer account via forceFill() with immutable audit logging.
     *
     * @throws RuntimeException
     */
    public function setReferrerFrozen(User $user, bool $frozen, User $admin, string $reason): void
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new RuntimeException('Vui lòng nhập lý do đóng băng hoặc mở khóa tài khoản giới thiệu.');
        }

        DB::transaction(function () use ($user, $frozen, $admin, $cleanReason): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $oldValues = [
                'referral_frozen' => (bool) $locked->referral_frozen,
                'referral_frozen_reason' => $locked->referral_frozen_reason,
                'referral_frozen_at' => $locked->referral_frozen_at?->toIso8601String(),
            ];

            $locked->forceFill([
                'referral_frozen' => $frozen,
                'referral_frozen_reason' => $frozen ? mb_substr($cleanReason, 0, 255) : null,
                'referral_frozen_at' => $frozen ? now() : null,
            ])->save();

            $this->auditLog->record(
                $frozen ? 'referral.referrer_frozen' : 'referral.referrer_unfrozen',
                $admin,
                $locked,
                $oldValues,
                [
                    'referral_frozen' => (bool) $locked->referral_frozen,
                    'referral_frozen_reason' => $locked->referral_frozen_reason,
                    'referral_frozen_at' => $locked->referral_frozen_at?->toIso8601String(),
                ],
                $cleanReason,
            );
        });

        $user->refresh();
    }

    /**
     * Approves a flagged referral as clean and logs an immutable admin audit entry.
     */
    public function approveFlaggedReferral(Referral $referral, User $admin, ?string $note = null): Referral
    {
        $approved = DB::transaction(function () use ($referral, $admin, $note): Referral {
            /** @var Referral $locked */
            $locked = Referral::query()->whereKey($referral->id)->lockForUpdate()->firstOrFail();

            $oldValues = [
                'status' => $locked->status,
                'fraud_status' => $locked->fraud_status,
                'review_note' => $locked->review_note,
            ];

            $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
            $restoredStatus = $locked->qualified_at !== null
                ? Referral::STATUS_QUALIFIED
                : Referral::STATUS_REGISTERED;

            $locked->status = $restoredStatus;
            $locked->fraud_status = Referral::FRAUD_CLEAN;
            $locked->reviewed_by = $admin->id;
            $locked->reviewed_at = now();
            $locked->review_note = $cleanNote;
            $locked->save();

            $this->auditLog->record(
                'referral.approved',
                $admin,
                $locked,
                $oldValues,
                [
                    'status' => $locked->status,
                    'fraud_status' => $locked->fraud_status,
                    'reviewed_by' => $admin->id,
                ],
                $cleanNote ?? 'Duyệt lượt giới thiệu hợp lệ',
            );

            // Replay missed rewards inside the same transaction: if any replay fails, the
            // referral stays flagged instead of committing a clean approval without its commissions.
            $unlockedOrders = CashbackOrder::query()
                ->where('user_id', $locked->referred_user_id)
                ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                ->where('has_clawback', false)
                ->orderBy('id')
                ->get();

            foreach ($unlockedOrders as $order) {
                $this->onOrderUnlocked($order);
            }

            $paidVipSubscriptions = VipSubscription::query()
                ->where('user_id', $locked->referred_user_id)
                ->where('payment_method', VipSubscription::METHOD_VIETQR)
                ->whereIn('status', [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED])
                ->where('paid_amount_vnd', '>', 0)
                ->whereNotNull('approved_at')
                ->whereNotNull('starts_at')
                ->orderBy('id')
                ->get();

            foreach ($paidVipSubscriptions as $subscription) {
                $this->recordCashVipCommission($subscription);
            }

            return $locked->fresh();
        });

        if ($approved->fraud_status === Referral::FRAUD_CLEAN) {
            $referrer = User::query()->whereKey($approved->referrer_id)->first();
            if ($referrer !== null) {
                $this->recalculateTier($referrer);
            }
        }

        return $approved;
    }

    /**
     * Rejects a referral as fraud, reverses all non-reversed commissions tied to it,
     * and writes an immutable admin audit log entry.
     *
     * @throws RuntimeException
     */
    public function rejectFraudReferral(Referral $referral, User $admin, string $reason): Referral
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new RuntimeException('Vui lòng nhập lý do từ chối lượt giới thiệu gian lận.');
        }

        $rejected = DB::transaction(function () use ($referral, $admin, $cleanReason): Referral {
            /** @var Referral $locked */
            $locked = Referral::query()->whereKey($referral->id)->lockForUpdate()->firstOrFail();

            $oldValues = [
                'status' => $locked->status,
                'fraud_status' => $locked->fraud_status,
                'review_note' => $locked->review_note,
            ];

            $locked->status = Referral::STATUS_REJECTED_FRAUD;
            $locked->fraud_status = Referral::FRAUD_BLOCKED;
            $locked->reviewed_by = $admin->id;
            $locked->reviewed_at = now();
            $locked->review_note = mb_substr($cleanReason, 0, 500);
            $locked->save();

            /** @var Collection<int, ReferralCommission> $commissions */
            $commissions = ReferralCommission::query()
                ->where('referral_id', $locked->id)
                ->where('status', '!=', ReferralCommission::STATUS_REVERSED)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reversedCount = 0;
            foreach ($commissions as $commission) {
                $this->reverseExistingCommissionLocked(
                    $commission,
                    "Thu hồi hoa hồng do từ chối gian lận lượt giới thiệu: {$cleanReason}",
                    "Từ chối gian lận lượt giới thiệu: {$cleanReason}",
                    $admin,
                );
                $reversedCount++;
            }

            $welcomeReversedVnd = 0;
            /** @var User|null $referee */
            $referee = User::query()->whereKey($locked->referred_user_id)->lockForUpdate()->first();
            if ($referee !== null) {
                $creditedWelcomeVnd = (int) WalletTransaction::query()
                    ->where('user_id', $referee->id)
                    ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
                    ->where('reference_type', $locked->getMorphClass())
                    ->where('reference_id', $locked->id)
                    ->sum('amount_vnd');
                $reversedWelcomeVnd = abs((int) WalletTransaction::query()
                    ->where('user_id', $referee->id)
                    ->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)
                    ->where('reference_type', $locked->getMorphClass())
                    ->where('reference_id', $locked->id)
                    ->sum('amount_vnd'));
                $remainingWelcomeVnd = max(0, $creditedWelcomeVnd - $reversedWelcomeVnd);

                if ($remainingWelcomeVnd > 0) {
                    $this->walletService->reversePromoBonus(
                        user: $referee,
                        amountVnd: $remainingWelcomeVnd,
                        reference: $locked,
                        note: "Thu hồi thưởng chào mừng do từ chối gian lận lượt giới thiệu: {$cleanReason}",
                    );
                    $welcomeReversedVnd = $remainingWelcomeVnd;
                }
            }

            if ($locked->activation_bonus_paid_at !== null) {
                $locked->activation_bonus_paid_at = null;
                $locked->save();
            }

            $this->auditLog->record(
                'referral.rejected_fraud',
                $admin,
                $locked,
                $oldValues,
                [
                    'status' => $locked->status,
                    'fraud_status' => $locked->fraud_status,
                    'reviewed_by' => $admin->id,
                    'reversed_commissions_count' => $reversedCount,
                    'welcome_bonus_reversed_vnd' => $welcomeReversedVnd,
                ],
                $cleanReason,
            );

            return $locked->fresh();
        });

        $referrer = User::query()->whereKey($rejected->referrer_id)->first();
        if ($referrer !== null) {
            $this->recalculateTier($referrer);
        }

        return $rejected;
    }

    /**
     * Admin manual override of a user's affiliate tier with immutable audit logging.
     *
     * @throws RuntimeException
     */
    public function overrideUserTier(User $user, string $tierKey, User $admin, string $reason): void
    {
        $normalizedTier = strtolower(trim($tierKey));
        if (! in_array($normalizedTier, AppSetting::REFERRAL_TIER_ORDER, true)) {
            throw new RuntimeException('Hạng cộng tác viên không hợp lệ.');
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new RuntimeException('Vui lòng nhập lý do thay đổi hạng cộng tác viên.');
        }

        DB::transaction(function () use ($user, $normalizedTier, $admin, $cleanReason): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $oldValues = [
                'referral_tier' => (string) ($locked->referral_tier ?: ReferralCommission::TIER_BRONZE),
            ];

            $locked->forceFill([
                'referral_tier' => $normalizedTier,
            ])->save();

            $this->auditLog->record(
                'referral.tier_overridden',
                $admin,
                $locked,
                $oldValues,
                [
                    'referral_tier' => $normalizedTier,
                ],
                $cleanReason,
            );
        });

        $user->refresh();
    }

    /**
     * Recalculates and persists a referrer's affiliate tier from qualified clean referrals
     * and cumulative unlocked referred net commissions.
     */
    public function recalculateTier(User $referrer): string
    {
        $tierConfig = AppSetting::current()->effectiveReferralTierConfig();

        $qualifiedCount = Referral::query()
            ->where('referrer_id', $referrer->id)
            ->where('status', Referral::STATUS_QUALIFIED)
            ->where('fraud_status', Referral::FRAUD_CLEAN)
            ->count();

        $referredNetCommVnd = $this->sumUnlockedReferredNetCommissionVnd((int) $referrer->id);

        $resolvedTier = ReferralCommission::TIER_BRONZE;
        foreach (AppSetting::REFERRAL_TIER_ORDER as $tierKey) {
            $thresholds = $tierConfig[$tierKey] ?? null;
            if (! is_array($thresholds)) {
                continue;
            }

            if (
                $qualifiedCount >= (int) $thresholds['min_referees']
                && $referredNetCommVnd >= (int) $thresholds['min_comm_vnd']
            ) {
                $resolvedTier = $tierKey;
            }
        }

        DB::transaction(function () use ($referrer, $resolvedTier): void {
            /** @var User|null $locked */
            $locked = User::query()->whereKey($referrer->id)->lockForUpdate()->first();
            if ($locked !== null && $locked->referral_tier !== $resolvedTier) {
                $locked->forceFill(['referral_tier' => $resolvedTier])->save();
            }
        });

        $referrer->refresh();

        return $resolvedTier;
    }

    /**
     * Builds full Vietnamese affiliate dashboard metrics, links, tier progress, and recent logs.
     *
     * @return array<string, mixed>
     */
    public function dashboardStatsFor(User $user): array
    {
        $settings = AppSetting::current();
        $tierConfig = $settings->effectiveReferralTierConfig();

        $currentTierKey = (string) ($user->referral_tier ?: ReferralCommission::TIER_BRONZE);
        if (! isset($tierConfig[$currentTierKey])) {
            $currentTierKey = ReferralCommission::TIER_BRONZE;
        }
        $currentTier = $tierConfig[$currentTierKey];

        $clicksCount = ReferralClick::query()
            ->where('referrer_id', $user->id)
            ->count();

        $signupsCount = Referral::query()
            ->where('referrer_id', $user->id)
            ->where('status', '!=', Referral::STATUS_REJECTED_FRAUD)
            ->count();

        $qualifiedCount = Referral::query()
            ->where('referrer_id', $user->id)
            ->where('status', Referral::STATUS_QUALIFIED)
            ->where('fraud_status', Referral::FRAUD_CLEAN)
            ->count();

        $flaggedCount = Referral::query()
            ->where('referrer_id', $user->id)
            ->where('fraud_status', Referral::FRAUD_FLAGGED)
            ->count();

        $referredNetCommVnd = $this->sumUnlockedReferredNetCommissionVnd((int) $user->id);

        /** @var array<string, int> $commissionSums */
        $commissionSums = ReferralCommission::query()
            ->where('referrer_id', $user->id)
            ->selectRaw('status, COALESCE(SUM(commission_vnd), 0) as total_vnd')
            ->groupBy('status')
            ->pluck('total_vnd', 'status')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $pendingVnd = (int) ($commissionSums[ReferralCommission::STATUS_PENDING] ?? 0);
        $holdingVnd = (int) ($commissionSums[ReferralCommission::STATUS_HOLDING] ?? 0);
        $availableVnd = (int) ($commissionSums[ReferralCommission::STATUS_AVAILABLE] ?? 0);
        $reversedVnd = (int) ($commissionSums[ReferralCommission::STATUS_REVERSED] ?? 0);

        $tierIndex = array_search($currentTierKey, AppSetting::REFERRAL_TIER_ORDER, true);
        $nextTierKey = ($tierIndex !== false && isset(AppSetting::REFERRAL_TIER_ORDER[$tierIndex + 1]))
            ? AppSetting::REFERRAL_TIER_ORDER[$tierIndex + 1]
            : null;

        $nextTierPayload = null;
        if ($nextTierKey !== null && isset($tierConfig[$nextTierKey])) {
            $nextCfg = $tierConfig[$nextTierKey];
            $minReferees = (int) $nextCfg['min_referees'];
            $minCommVnd = (int) $nextCfg['min_comm_vnd'];

            $refProgress = $minReferees > 0
                ? min(100, (int) floor(($qualifiedCount * 100) / $minReferees))
                : 100;
            $commProgress = $minCommVnd > 0
                ? min(100, (int) floor(($referredNetCommVnd * 100) / $minCommVnd))
                : 100;

            $nextTierPayload = [
                'key' => $nextTierKey,
                'label' => ReferralCommission::tierLabelFor($nextTierKey),
                'order_rate' => (int) $nextCfg['order_rate'],
                'vip_rate' => (int) $nextCfg['vip_rate'],
                'min_referees' => $minReferees,
                'min_comm_vnd' => $minCommVnd,
                'remaining_referees' => max(0, $minReferees - $qualifiedCount),
                'remaining_comm_vnd' => max(0, $minCommVnd - $referredNetCommVnd),
                'referees_progress_percent' => $refProgress,
                'comm_progress_percent' => $commProgress,
                'progress_percent' => min($refProgress, $commProgress),
            ];
        }

        $tiersList = [];
        foreach (AppSetting::REFERRAL_TIER_ORDER as $key) {
            $entry = $tierConfig[$key];
            $tiersList[] = [
                'key' => $key,
                'label' => ReferralCommission::tierLabelFor($key),
                'min_referees' => (int) $entry['min_referees'],
                'min_comm_vnd' => (int) $entry['min_comm_vnd'],
                'order_rate' => (int) $entry['order_rate'],
                'vip_rate' => (int) $entry['vip_rate'],
                'is_current' => $key === $currentTierKey,
            ];
        }

        $code = (string) $user->referral_code;
        $shortLink = url('/r/'.$code);
        $botUsername = $settings->effectiveTelegramBotUsername();
        $telegramDeepLink = ($botUsername !== null && $botUsername !== '')
            ? "https://t.me/{$botUsername}?start=ref_{$code}"
            : null;

        $postSignupHours = $settings->effectiveReferralPostSignupBindHours();
        $canBindPostSignup = $settings->isReferralEnabled()
            && $postSignupHours > 0
            && $user->referred_by_user_id === null
            && $user->created_at !== null
            && $user->created_at->gte(now()->subHours($postSignupHours))
            && ! CashbackOrder::query()->where('user_id', $user->id)->exists();

        $recentReferrals = Referral::query()
            ->where('referrer_id', $user->id)
            ->with(['referredUser:id,name,created_at'])
            ->latest('id')
            ->limit(15)
            ->get();

        $recentCommissions = ReferralCommission::query()
            ->where('referrer_id', $user->id)
            ->with(['referredUser:id,name'])
            ->latest('id')
            ->limit(20)
            ->get();

        return [
            'enabled' => $settings->isReferralEnabled(),
            'referral_code' => $code,
            'short_link' => $shortLink,
            'telegram_deep_link' => $telegramDeepLink,
            'is_frozen' => $user->isReferralFrozen(),
            'frozen_reason' => $user->referral_frozen_reason,
            'referred_by_user_id' => $user->referred_by_user_id,
            'can_bind_post_signup' => $canBindPostSignup,
            'post_signup_bind_hours' => $postSignupHours,
            'clicks_count' => $clicksCount,
            'signups_count' => $signupsCount,
            'qualified_count' => $qualifiedCount,
            'flagged_count' => $flaggedCount,
            'referred_net_commission_vnd' => $referredNetCommVnd,
            'pending_vnd' => $pendingVnd,
            'holding_vnd' => $holdingVnd,
            'available_vnd' => $availableVnd,
            'reversed_vnd' => $reversedVnd,
            'total_earned_vnd' => $pendingVnd + $holdingVnd + $availableVnd,
            'hold_days' => $settings->effectiveReferralHoldDays(),
            'activation_bonus_enabled' => $settings->isReferralActivationBonusEnabled(),
            'qualifying_comm_min_vnd' => $settings->effectiveReferralQualifyingCommMinVnd(),
            'referrer_fixed_bonus_vnd' => $settings->effectiveReferralReferrerFixedBonusVnd(),
            'referee_welcome_bonus_vnd' => $settings->effectiveReferralRefereeWelcomeBonusVnd(),
            'current_tier' => [
                'key' => $currentTierKey,
                'label' => ReferralCommission::tierLabelFor($currentTierKey),
                'order_rate' => (int) $currentTier['order_rate'],
                'vip_rate' => (int) $currentTier['vip_rate'],
                'min_referees' => (int) $currentTier['min_referees'],
                'min_comm_vnd' => (int) $currentTier['min_comm_vnd'],
            ],
            'next_tier' => $nextTierPayload,
            'tiers' => $tiersList,
            'recent_referrals' => $recentReferrals,
            'recent_commissions' => $recentCommissions,
        ];
    }

    /**
     * Shared atomic binding implementation used by bindOnSignup() and bindPostSignup().
     *
     * @return array{referral: ?Referral, error: ?string}
     */
    private function bindLocked(
        User $newUser,
        User $referrer,
        string $codeUsed,
        ?int $clickId,
        ?string $ipHash,
        ?string $deviceHash,
        string $source,
        AppSetting $settings,
        bool $requireZeroOrders = false,
    ): array {
        try {
            return DB::transaction(function () use (
                $newUser,
                $referrer,
                $codeUsed,
                $clickId,
                $ipHash,
                $deviceHash,
                $source,
                $settings,
                $requireZeroOrders
            ): array {
                [$lockedReferrer, $lockedNewUser] = $this->lockUsersOrdered((int) $referrer->id, (int) $newUser->id);
                if ($lockedReferrer === null || $lockedNewUser === null) {
                    return ['referral' => null, 'error' => 'user_not_found'];
                }

                if (
                    $lockedNewUser->referred_by_user_id !== null
                    || Referral::query()->where('referred_user_id', $lockedNewUser->id)->exists()
                ) {
                    return ['referral' => null, 'error' => 'already_bound'];
                }

                if ($requireZeroOrders && CashbackOrder::query()->where('user_id', $lockedNewUser->id)->exists()) {
                    return ['referral' => null, 'error' => 'has_existing_orders'];
                }

                $fingerprintUpdates = [];
                if ($ipHash !== null && $lockedNewUser->signup_ip_hash === null) {
                    $fingerprintUpdates['signup_ip_hash'] = $ipHash;
                }
                if ($deviceHash !== null && $lockedNewUser->signup_device_hash === null) {
                    $fingerprintUpdates['signup_device_hash'] = $deviceHash;
                }
                if ($fingerprintUpdates !== []) {
                    $lockedNewUser->forceFill($fingerprintUpdates)->save();
                }

                $fraud = $this->fraudService->evaluateSignupFraud(
                    $lockedReferrer,
                    $lockedNewUser,
                    $ipHash ?? $lockedNewUser->signup_ip_hash,
                    $deviceHash ?? $lockedNewUser->signup_device_hash,
                    $settings,
                    $source,
                );

                if ($fraud['blocked']) {
                    return ['referral' => null, 'error' => $fraud['block_reason']];
                }

                $verifiedClickId = null;
                if ($clickId !== null && $clickId > 0) {
                    $exists = ReferralClick::query()
                        ->whereKey($clickId)
                        ->where('referrer_id', $lockedReferrer->id)
                        ->exists();
                    if ($exists) {
                        $verifiedClickId = $clickId;
                    }
                }

                $durationDays = $settings->effectiveReferralRewardDurationDays();
                $expiresAt = $durationDays > 0 ? now()->addDays($durationDays) : null;

                $status = $fraud['flagged'] ? Referral::STATUS_FLAGGED : Referral::STATUS_REGISTERED;
                $fraudStatus = $fraud['flagged'] ? Referral::FRAUD_FLAGGED : Referral::FRAUD_CLEAN;
                $cleanSource = mb_substr(trim($source) !== '' ? trim($source) : 'web', 0, 24);

                $lockedNewUser->forceFill([
                    'referred_by_user_id' => $lockedReferrer->id,
                ])->save();

                $referral = Referral::query()->create([
                    'referrer_id' => $lockedReferrer->id,
                    'referred_user_id' => $lockedNewUser->id,
                    'referral_click_id' => $verifiedClickId,
                    'referral_code_used' => mb_substr($codeUsed, 0, 16),
                    'source' => $cleanSource,
                    'status' => $status,
                    'fraud_status' => $fraudStatus,
                    'fraud_score' => (int) $fraud['score'],
                    'risk_flags_json' => $fraud['risk_flags'] !== [] ? $fraud['risk_flags'] : null,
                    'signup_ip_hash' => $ipHash ?? $lockedNewUser->signup_ip_hash,
                    'signup_device_hash' => $deviceHash ?? $lockedNewUser->signup_device_hash,
                    'expires_at' => $expiresAt,
                ]);

                return ['referral' => $referral, 'error' => null];
            });
        } catch (UniqueConstraintViolationException) {
            return ['referral' => null, 'error' => 'already_bound'];
        }
    }

    /**
     * Disburses the double-sided activation bonus (referrer holding commission + referee welcome bonus)
     * strictly under BudgetGuardService caps. Consumes the combined budget atomically BEFORE disbursing
     * either side so partial budget exhaustion never forfeits the second bonus.
     *
     * Returns true ONLY on full success (or when no remaining bonus is owed), and false when promo
     * budget exhaustion prevents atomic disbursement so eligibility is preserved for retry.
     */
    private function disburseActivationBonusesLocked(
        Referral $referral,
        User $lockedReferrer,
        User $lockedReferee,
        int $cumulativeUnlockedNetComm,
        int $holdDays,
        AppSetting $settings,
    ): bool {
        $referrerBonusVnd = $settings->effectiveReferralReferrerFixedBonusVnd();
        $refereeBonusVnd = $settings->effectiveReferralRefereeWelcomeBonusVnd();

        if ($referrerBonusVnd <= 0 && $refereeBonusVnd <= 0) {
            return true;
        }

        $activationKey = "ref_activation:{$referral->id}";
        /** @var ReferralCommission|null $existingActivationCommission */
        $existingActivationCommission = ReferralCommission::query()
            ->where('idempotency_key', $activationKey)
            ->lockForUpdate()
            ->first();
        $needsReferrerBonus = $referrerBonusVnd > 0
            && ($existingActivationCommission === null
                || $existingActivationCommission->status === ReferralCommission::STATUS_REVERSED);

        $refereeEligible = $refereeBonusVnd > 0
            && ! (bool) $lockedReferee->withdrawal_locked
            && ! $lockedReferee->isReferralFrozen();
        $refereeNetCreditedVnd = 0;
        if ($refereeEligible) {
            $refereeCreditedVnd = (int) WalletTransaction::query()
                ->where('user_id', $lockedReferee->id)
                ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
                ->where('reference_type', $referral->getMorphClass())
                ->where('reference_id', $referral->id)
                ->sum('amount_vnd');
            $refereeReversedVnd = abs((int) WalletTransaction::query()
                ->where('user_id', $lockedReferee->id)
                ->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)
                ->where('reference_type', $referral->getMorphClass())
                ->where('reference_id', $referral->id)
                ->sum('amount_vnd'));
            $refereeNetCreditedVnd = max(0, $refereeCreditedVnd - $refereeReversedVnd);
        }
        $refereeShortfallVnd = $refereeEligible ? max(0, $refereeBonusVnd - $refereeNetCreditedVnd) : 0;
        $needsRefereeBonus = $refereeShortfallVnd > 0;

        $combinedBudgetVnd = ($needsReferrerBonus ? $referrerBonusVnd : 0) + $refereeShortfallVnd;

        if ($combinedBudgetVnd > 0 && ! $this->budgetGuard->consumePromoBudget($combinedBudgetVnd, $settings)) {
            return false;
        }

        if ($needsReferrerBonus) {
            if ($existingActivationCommission !== null) {
                $existingActivationCommission->referral_id = $referral->id;
                $existingActivationCommission->referrer_id = $lockedReferrer->id;
                $existingActivationCommission->referred_user_id = $lockedReferee->id;
                $existingActivationCommission->source_type = ReferralCommission::SOURCE_ACTIVATION_BONUS;
                $existingActivationCommission->source_id = $referral->id;
                $existingActivationCommission->tier_key = (string) ($lockedReferrer->referral_tier ?: ReferralCommission::TIER_BRONZE);
                $existingActivationCommission->rate_percent = 0;
                $existingActivationCommission->base_amount_vnd = $cumulativeUnlockedNetComm;
                $existingActivationCommission->raw_commission_vnd = $referrerBonusVnd;
                $existingActivationCommission->commission_vnd = $referrerBonusVnd;
                $existingActivationCommission->margin_guardrail_applied = false;
                $existingActivationCommission->status = ReferralCommission::STATUS_HOLDING;
                $existingActivationCommission->hold_until = now()->addDays($holdDays);
                $existingActivationCommission->available_at = null;
                $existingActivationCommission->reversed_at = null;
                $existingActivationCommission->reversed_by = null;
                $existingActivationCommission->reversal_reason = null;
                $existingActivationCommission->operation_id = null;
                $existingActivationCommission->save();
                $bonusCommission = $existingActivationCommission;
            } else {
                $bonusCommission = ReferralCommission::query()->create([
                    'idempotency_key' => $activationKey,
                    'referral_id' => $referral->id,
                    'referrer_id' => $lockedReferrer->id,
                    'referred_user_id' => $lockedReferee->id,
                    'source_type' => ReferralCommission::SOURCE_ACTIVATION_BONUS,
                    'source_id' => $referral->id,
                    'tier_key' => (string) ($lockedReferrer->referral_tier ?: ReferralCommission::TIER_BRONZE),
                    'rate_percent' => 0,
                    'base_amount_vnd' => $cumulativeUnlockedNetComm,
                    'raw_commission_vnd' => $referrerBonusVnd,
                    'commission_vnd' => $referrerBonusVnd,
                    'margin_guardrail_applied' => false,
                    'status' => ReferralCommission::STATUS_HOLDING,
                    'hold_until' => now()->addDays($holdDays),
                ]);
            }

            $this->walletService->addReferralPending(
                $lockedReferrer,
                $referrerBonusVnd,
                $bonusCommission,
                'Thưởng kích hoạt bạn mới đủ điều kiện',
            );
        }

        if ($needsRefereeBonus) {
            $this->walletService->creditPromoBonus(
                $lockedReferee,
                $refereeShortfallVnd,
                $referral,
                'Thưởng chào mừng thành viên được giới thiệu',
            );
        }

        return true;
    }

    /**
     * Applies a signed balance adjustment to an existing non-reversed commission row.
     */
    private function adjustExistingCommissionBalanceLocked(
        User $lockedReferrer,
        ReferralCommission $commission,
        int $deltaVnd,
        string $note,
    ): void {
        if ($deltaVnd === 0) {
            return;
        }

        if ($commission->status === ReferralCommission::STATUS_AVAILABLE) {
            if ($deltaVnd > 0) {
                $this->walletService->addReferralPending($lockedReferrer, $deltaVnd, $commission, $note);
                $this->walletService->unlockReferralToAvailable($lockedReferrer, $deltaVnd, $commission, $note);
            } else {
                $this->walletService->deductReferralClawback($lockedReferrer, -$deltaVnd, $commission, $note);
            }

            return;
        }

        $this->walletService->adjustReferralPending($lockedReferrer, $deltaVnd, $commission, $note);
    }

    /**
     * Reverses an existing non-reversed ReferralCommission (caller must hold row lock inside transaction).
     */
    private function reverseExistingCommissionLocked(
        ReferralCommission $commission,
        string $ledgerNote,
        string $reversalReason,
        ?User $actor,
    ): ReferralCommission {
        /** @var User $lockedReferrer */
        $lockedReferrer = User::query()->whereKey($commission->referrer_id)->lockForUpdate()->firstOrFail();
        $amount = (int) $commission->commission_vnd;

        if ($amount > 0) {
            if (in_array($commission->status, [ReferralCommission::STATUS_PENDING, ReferralCommission::STATUS_HOLDING], true)) {
                $this->walletService->adjustReferralPending(
                    $lockedReferrer,
                    -$amount,
                    $commission,
                    $ledgerNote,
                    $actor,
                );
            } elseif ($commission->status === ReferralCommission::STATUS_AVAILABLE) {
                $this->walletService->deductReferralClawback(
                    $lockedReferrer,
                    $amount,
                    $commission,
                    $ledgerNote,
                    $actor,
                );
            }
        }

        $commission->status = ReferralCommission::STATUS_REVERSED;
        $commission->reversed_at = now();
        $commission->reversed_by = $actor?->id;
        $commission->reversal_reason = mb_substr(trim($reversalReason), 0, 500);
        $commission->save();

        return $commission->fresh();
    }

    private function isReferralEligibleForRewards(?Referral $referral): bool
    {
        if ($referral === null) {
            return false;
        }

        if ($referral->fraud_status !== Referral::FRAUD_CLEAN) {
            return false;
        }

        if (! in_array($referral->status, [Referral::STATUS_REGISTERED, Referral::STATUS_QUALIFIED], true)) {
            return false;
        }

        if ($referral->expires_at !== null && $referral->expires_at->lte(now())) {
            return false;
        }

        return true;
    }

    private function sumUnlockedReferredNetCommissionVnd(int $referrerId): int
    {
        return (int) CashbackOrder::query()
            ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
            ->where('has_clawback', false)
            ->whereIn('user_id', function (QueryBuilder $query) use ($referrerId): void {
                $query->select('referred_user_id')
                    ->from('referrals')
                    ->where('referrer_id', $referrerId)
                    ->where('fraud_status', Referral::FRAUD_CLEAN)
                    ->whereIn('status', [Referral::STATUS_REGISTERED, Referral::STATUS_QUALIFIED]);
            })
            ->sum('net_commission_vnd');
    }

    /**
     * Locks two users in deterministic ascending ID order to eliminate cross-transaction deadlocks.
     *
     * @return array{0: ?User, 1: ?User}
     */
    private function lockUsersOrdered(int $firstId, int $secondId): array
    {
        if ($firstId === $secondId) {
            $single = User::query()->whereKey($firstId)->lockForUpdate()->first();

            return [$single, $single];
        }

        $minId = min($firstId, $secondId);
        $maxId = max($firstId, $secondId);

        $firstLocked = User::query()->whereKey($minId)->lockForUpdate()->first();
        $secondLocked = User::query()->whereKey($maxId)->lockForUpdate()->first();

        return $firstId === $minId
            ? [$firstLocked, $secondLocked]
            : [$secondLocked, $firstLocked];
    }

    private function persistSignupFingerprints(User $user, ?string $ipHash, ?string $deviceHash): void
    {
        $updates = [];
        if ($ipHash !== null && $user->signup_ip_hash === null) {
            $updates['signup_ip_hash'] = $ipHash;
        }
        if ($deviceHash !== null && $user->signup_device_hash === null) {
            $updates['signup_device_hash'] = $deviceHash;
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }
    }

    private function normalizeCode(?string $code): ?string
    {
        $normalized = strtoupper(trim((string) ($code ?? '')));
        if ($normalized === '' || preg_match('/^[A-Z0-9]{4,16}$/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }

    private function isBotOrPrefetch(Request $request): bool
    {
        $purposeHeaders = [
            strtolower((string) $request->headers->get('Sec-Purpose', '')),
            strtolower((string) $request->headers->get('Purpose', '')),
            strtolower((string) $request->headers->get('X-Moz', '')),
            strtolower((string) $request->headers->get('X-Purpose', '')),
        ];

        foreach ($purposeHeaders as $header) {
            if (
                str_contains($header, 'prefetch')
                || str_contains($header, 'prerender')
                || str_contains($header, 'preview')
            ) {
                return true;
            }
        }

        $ua = trim((string) ($request->userAgent() ?? ''));
        if ($ua !== '' && preg_match(self::BOT_USER_AGENT_PATTERN, $ua) === 1) {
            return true;
        }

        return false;
    }

    private function resolveDeviceHash(Request $request): ?string
    {
        $token = $this->readDeviceToken($request);

        return $token !== null ? $this->fraudService->hmacHash($token) : null;
    }

    private function readDeviceToken(Request $request): ?string
    {
        $raw = $request->cookie(self::DEVICE_COOKIE);
        if (! is_string($raw) || trim($raw) === '') {
            $raw = $request->attributes->get(self::DEVICE_COOKIE);
        }

        if (! is_string($raw)) {
            return null;
        }

        $token = trim($raw);
        if (preg_match('/^[A-Za-z0-9._-]{16,128}$/', $token) !== 1) {
            return null;
        }

        return $token;
    }

    private function extractRefererHost(Request $request): ?string
    {
        $referer = trim((string) $request->headers->get('referer', ''));
        if ($referer === '') {
            return null;
        }

        $host = parse_url($referer, PHP_URL_HOST);
        if (! is_string($host) || trim($host) === '') {
            return null;
        }

        return mb_substr(strtolower(trim($host)), 0, 120);
    }

    private function blockReasonMessage(?string $reason): string
    {
        return match ($reason) {
            'self_referral' => 'Bạn không thể tự nhập mã giới thiệu của chính mình.',
            'same_canonical_email', 'same_google_id', 'same_telegram_id' => 'Không thể sử dụng mã giới thiệu từ tài khoản trùng thông tin định danh.',
            'circular_referral_loop' => 'Không thể gắn mã giới thiệu do phát hiện vòng lặp giới thiệu.',
            'referrer_frozen', 'referrer_withdrawal_locked' => 'Mã giới thiệu này hiện không khả dụng.',
            'already_bound' => 'Tài khoản của bạn đã được gắn mã giới thiệu trước đó.',
            'has_existing_orders' => 'Không thể nhập mã giới thiệu sau khi tài khoản đã phát sinh đơn hàng.',
            default => 'Không thể gắn mã giới thiệu lúc này. Vui lòng kiểm tra lại điều kiện áp dụng.',
        };
    }
}

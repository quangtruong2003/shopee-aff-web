<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Support\VietnamBanks;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class VipService
{
    public const CACHE_PLANS_KEY = 'growth.vip_plans.cache';

    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const TRANSFER_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const FALLBACK_TRIAL_BOOST_PERCENT = 5;

    private const FALLBACK_TRIAL_MONTHLY_CAP_VND = 50_000;

    public function __construct(
        private readonly WalletService $walletService,
        private readonly AdminAuditLogService $auditLogService,
    ) {}

    /**
     * Returns all active VIP plans sorted by sort_order, cached for 5 minutes.
     * Caches plain raw attribute arrays only so Laravel's serializable_classes=false cache policy is respected.
     *
     * @return Collection<int, VipPlan>
     */
    public function activePlans(): Collection
    {
        $cached = Cache::get(self::CACHE_PLANS_KEY);

        if (is_array($cached)) {
            $rows = $this->extractValidCachedPlanRows($cached);

            if ($rows !== null) {
                return $this->hydrateVipPlans($rows);
            }

            Cache::forget(self::CACHE_PLANS_KEY);
        } elseif ($cached !== null) {
            Cache::forget(self::CACHE_PLANS_KEY);
        }

        $plans = VipPlan::query()->active()->orderBy('sort_order')->get();

        $rows = $plans
            ->map(static fn (VipPlan $plan): array => $plan->getRawOriginal())
            ->values()
            ->all();

        Cache::put(self::CACHE_PLANS_KEY, $rows, 300);

        return $plans;
    }

    public function clearPlansCache(): void
    {
        Cache::forget(self::CACHE_PLANS_KEY);
        Cache::forget('growth.vip_plans.v1');
    }

    /**
     * Total VIP boost already consumed by a user in a calendar month across all subscriptions.
     * Ensures upgrading/renewing mid-month cannot reset the monthly cap.
     */
    public function monthlyBoostUsedVnd(int $userId, string $monthKey): int
    {
        return (int) VipSubscription::query()
            ->where('user_id', $userId)
            ->where('boost_month_key', $monthKey)
            ->sum('boost_used_this_month_vnd');
    }

    /**
     * Validates that a cached payload is a list of plain scalar/null attribute arrays.
     *
     * @param  array<mixed, mixed>  $cached
     * @return list<array<string, scalar|null>>|null
     */
    private function extractValidCachedPlanRows(array $cached): ?array
    {
        if (! array_is_list($cached)) {
            return null;
        }

        $rows = [];

        foreach ($cached as $row) {
            if (! is_array($row) || ! isset($row['id'])) {
                return null;
            }

            $cleanRow = [];
            foreach ($row as $column => $value) {
                if (! is_string($column) || (! is_scalar($value) && $value !== null)) {
                    return null;
                }

                $cleanRow[$column] = $value;
            }

            $rows[] = $cleanRow;
        }

        return $rows;
    }

    /**
     * Rehydrates cached raw attribute arrays into Eloquent VipPlan models.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @return Collection<int, VipPlan>
     */
    private function hydrateVipPlans(array $rows): Collection
    {
        $prototype = new VipPlan;

        return $prototype->newCollection(array_map(
            static fn (array $row): VipPlan => $prototype->newFromBuilder($row),
            $rows,
        ));
    }

    /**
     * Computes an authoritative 100% server-side integer-VND checkout quote for a VIP plan.
     * Never trusts client-supplied pricing or discount numbers.
     *
     * @return array{
     *     vip_plan_id: int,
     *     payment_method: string,
     *     price_vnd: int,
     *     wallet_discount_percent: int,
     *     wallet_discount_vnd: int,
     *     promo_code_id: ?int,
     *     promo_code: ?string,
     *     promo_discount_vnd: int,
     *     discount_vnd: int,
     *     paid_amount_vnd: int
     * }
     */
    public function calculateCheckoutQuote(
        User $user,
        VipPlan $plan,
        string $paymentMethod,
        ?string $promoCode = null,
    ): array {
        $resolvedPlan = $plan->exists
            ? (VipPlan::query()->find($plan->getKey()) ?? $plan)
            : $plan;

        $result = $this->buildQuote(
            user: $user,
            plan: $resolvedPlan,
            paymentMethod: $paymentMethod,
            promoCode: $promoCode,
            settings: AppSetting::current(),
            lockPromo: false,
        );

        return $result['quote'];
    }

    /**
     * Atomically purchases or stacks a VIP subscription using available_balance.
     * Idempotent on $idempotencyKey; locks User and optional PromoCode to prevent double-charging
     * or over-redemption under concurrency.
     */
    public function purchaseWithWallet(
        User $user,
        VipPlan $plan,
        string $idempotencyKey,
        ?string $promoCode = null,
    ): VipSubscription {
        $key = $this->normalizeIdempotencyKey($idempotencyKey);

        return DB::transaction(function () use ($user, $plan, $key, $promoCode): VipSubscription {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $existing = VipSubscription::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $lockedUser->id) {
                    throw new DomainException('Khóa giao dịch đã được sử dụng cho tài khoản khác.');
                }

                return $existing->fresh(['plan', 'promoCode']) ?? $existing;
            }

            $settings = AppSetting::current(fresh: true);
            if (! $settings->isVipEnabled() || ! $settings->isVipWalletConversionEnabled()) {
                throw new DomainException('Tính năng quy đổi số dư ví nâng cấp VIP hiện đang tạm đóng.');
            }

            if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                throw new DomainException('Tài khoản của bạn đang bị tạm khóa giao dịch ví. Vui lòng liên hệ CSKH.');
            }

            /** @var VipPlan $lockedPlan */
            $lockedPlan = VipPlan::query()->whereKey($plan->id)->firstOrFail();
            if (! $lockedPlan->is_active) {
                throw new DomainException('Gói VIP này hiện không khả dụng.');
            }

            $built = $this->buildQuote(
                user: $lockedUser,
                plan: $lockedPlan,
                paymentMethod: VipSubscription::METHOD_WALLET,
                promoCode: $promoCode,
                settings: $settings,
                lockPromo: true,
            );

            $quote = $built['quote'];
            $promo = $built['promo'];

            if ($quote['paid_amount_vnd'] > 0 && (int) $lockedUser->available_balance < $quote['paid_amount_vnd']) {
                throw new RuntimeException('Số dư khả dụng không đủ để nâng cấp gói VIP.');
            }

            [$startsAt, $endsAt] = $this->resolveActivationWindow(
                userId: $lockedUser->id,
                durationDays: max(1, (int) $lockedPlan->duration_days),
                newBoostPercent: max(0, (int) $lockedPlan->cashback_boost_percent),
            );

            $subscription = VipSubscription::query()->create([
                'user_id' => $lockedUser->id,
                'vip_plan_id' => $lockedPlan->id,
                'idempotency_key' => $key,
                'payment_method' => VipSubscription::METHOD_WALLET,
                'status' => VipSubscription::STATUS_ACTIVE,
                'price_vnd' => $quote['price_vnd'],
                'discount_vnd' => $quote['discount_vnd'],
                'paid_amount_vnd' => $quote['paid_amount_vnd'],
                'promo_code_id' => $promo?->id,
                'transfer_code' => null,
                'cashback_boost_percent_snapshot' => max(0, (int) $lockedPlan->cashback_boost_percent),
                'monthly_boost_cap_vnd_snapshot' => max(0, (int) $lockedPlan->monthly_boost_cap_vnd),
                'boost_used_this_month_vnd' => 0,
                'boost_month_key' => now(self::TIMEZONE)->format('Y-m'),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'approved_by' => null,
                'approved_at' => now(),
                'admin_note' => null,
            ]);

            $this->storeDurationDaysSnapshot($subscription, max(1, (int) $lockedPlan->duration_days));

            if ($quote['paid_amount_vnd'] > 0) {
                $this->walletService->spendAvailableCredit(
                    user: $lockedUser,
                    amountVnd: $quote['paid_amount_vnd'],
                    reference: $subscription,
                    note: "Quy đổi số dư ví nâng cấp {$lockedPlan->name}",
                    actor: $lockedUser,
                );
            }

            if ($promo !== null) {
                $this->consumeVipPromoCode($promo, $lockedUser, $subscription, $key, $quote['promo_discount_vnd']);
            }

            return $subscription->fresh(['plan', 'promoCode']) ?? $subscription;
        });
    }

    /**
     * Creates a pending_payment VietQR VIP checkout order with an atomic unique transfer code.
     * Idempotent on $idempotencyKey; reserves any applied VIP promo code immediately.
     */
    public function createVietQrOrder(
        User $user,
        VipPlan $plan,
        string $idempotencyKey,
        ?string $promoCode = null,
    ): VipSubscription {
        $key = $this->normalizeIdempotencyKey($idempotencyKey);

        return DB::transaction(function () use ($user, $plan, $key, $promoCode): VipSubscription {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $existing = VipSubscription::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $lockedUser->id) {
                    throw new DomainException('Khóa giao dịch đã được sử dụng cho tài khoản khác.');
                }

                return $existing->fresh(['plan', 'promoCode']) ?? $existing;
            }

            $settings = AppSetting::current(fresh: true);
            if (! $settings->isVipEnabled() || ! $settings->isVipVietQrEnabled()) {
                throw new DomainException('Tính năng thanh toán VIP qua VietQR hiện đang tạm đóng.');
            }

            if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                throw new DomainException('Tài khoản của bạn đang bị tạm khóa giao dịch VIP. Vui lòng liên hệ CSKH.');
            }

            if (! $settings->isVipVietQrConfigured()) {
                throw new DomainException('Hệ thống chưa cấu hình đầy đủ tài khoản ngân hàng nhận thanh toán VIP.');
            }

            $hasPendingVietQr = VipSubscription::query()
                ->where('user_id', $lockedUser->id)
                ->where('payment_method', VipSubscription::METHOD_VIETQR)
                ->where('status', VipSubscription::STATUS_PENDING_PAYMENT)
                ->lockForUpdate()
                ->exists();

            if ($hasPendingVietQr) {
                throw new DomainException('Bạn đang có một đơn thanh toán VIP qua VietQR chờ xác nhận. Vui lòng hoàn tất hoặc chờ xử lý đơn hiện tại trước khi tạo đơn mới.');
            }

            /** @var VipPlan $lockedPlan */
            $lockedPlan = VipPlan::query()->whereKey($plan->id)->firstOrFail();
            if (! $lockedPlan->is_active) {
                throw new DomainException('Gói VIP này hiện không khả dụng.');
            }

            $built = $this->buildQuote(
                user: $lockedUser,
                plan: $lockedPlan,
                paymentMethod: VipSubscription::METHOD_VIETQR,
                promoCode: $promoCode,
                settings: $settings,
                lockPromo: true,
            );

            $quote = $built['quote'];
            $promo = $built['promo'];

            if ($quote['paid_amount_vnd'] <= 0) {
                throw new DomainException('Giá trị thanh toán sau giảm giá bằng 0đ — vui lòng sử dụng phương thức quy đổi bằng ví.');
            }

            $prefix = $settings->effectiveVipTransferPrefix();
            $subscription = null;

            for ($attempt = 0; $attempt < 10; $attempt++) {
                $transferCode = $prefix.$this->generateRandomCode(10);

                try {
                    $subscription = DB::transaction(static fn (): VipSubscription => VipSubscription::query()->create([
                        'user_id' => $lockedUser->id,
                        'vip_plan_id' => $lockedPlan->id,
                        'idempotency_key' => $key,
                        'payment_method' => VipSubscription::METHOD_VIETQR,
                        'status' => VipSubscription::STATUS_PENDING_PAYMENT,
                        'price_vnd' => $quote['price_vnd'],
                        'discount_vnd' => $quote['discount_vnd'],
                        'paid_amount_vnd' => $quote['paid_amount_vnd'],
                        'promo_code_id' => $promo?->id,
                        'transfer_code' => $transferCode,
                        'cashback_boost_percent_snapshot' => max(0, (int) $lockedPlan->cashback_boost_percent),
                        'monthly_boost_cap_vnd_snapshot' => max(0, (int) $lockedPlan->monthly_boost_cap_vnd),
                        'boost_used_this_month_vnd' => 0,
                        'boost_month_key' => null,
                        'starts_at' => null,
                        'ends_at' => null,
                        'approved_by' => null,
                        'approved_at' => null,
                        'admin_note' => null,
                    ]));
                    break;
                } catch (UniqueConstraintViolationException $exception) {
                    if (! VipSubscription::query()->where('transfer_code', $transferCode)->lockForUpdate()->exists()) {
                        throw $exception;
                    }
                }
            }

            if (! $subscription instanceof VipSubscription) {
                throw new DomainException('Không thể tạo mã chuyển khoản VIP duy nhất. Vui lòng thử lại.');
            }

            $this->storeDurationDaysSnapshot($subscription, max(1, (int) $lockedPlan->duration_days));

            if ($this->buildVietQrUrl($subscription, $settings) === null) {
                throw new DomainException('Không thể tạo mã VietQR thanh toán VIP. Vui lòng kiểm tra cấu hình ngân hàng nhận tiền.');
            }

            if ($promo !== null) {
                $this->consumeVipPromoCode($promo, $lockedUser, $subscription, $key, $quote['promo_discount_vnd']);
            }

            return $subscription->fresh(['plan', 'promoCode']) ?? $subscription;
        });
    }

    /**
     * Generates the inline VietQR image data URI for a pending/active VIP VietQR order,
     * reusing the exact same VietnamBanks::buildVietQrUrl helper as WithdrawalResource.
     */
    public function buildVietQrUrl(
        VipSubscription $subscription,
        ?AppSetting $settings = null,
        string $template = 'compact2',
    ): ?string {
        $cfg = $settings ?? AppSetting::current();
        $bankCode = $cfg->effectiveVipReceivingBankCode();
        $accountNumber = $cfg->decryptedVipReceivingBankAccount();
        $accountName = $cfg->effectiveVipReceivingBankName();
        $transferCode = trim((string) ($subscription->transfer_code ?? ''));
        $amountVnd = (int) $subscription->paid_amount_vnd;

        if ($bankCode === '' || $accountNumber === '' || $transferCode === '' || $amountVnd <= 0) {
            return null;
        }

        return VietnamBanks::buildVietQrUrl(
            bankCodeOrBin: $bankCode,
            accountNumber: $accountNumber,
            amountVnd: $amountVnd,
            transferInfo: $transferCode,
            accountName: $accountName !== '' ? $accountName : null,
            template: $template,
        );
    }

    /**
     * Returns structured VietQR transfer details + inline QR URI for checkout rendering.
     *
     * @return array{
     *     bank_code: string,
     *     bank_label: string,
     *     account_number: string,
     *     account_name: string,
     *     amount_vnd: int,
     *     transfer_code: string,
     *     qr_url: ?string
     * }
     */
    public function vietQrPaymentDetails(
        VipSubscription $subscription,
        ?AppSetting $settings = null,
        string $template = 'compact2',
    ): array {
        $cfg = $settings ?? AppSetting::current();
        $bankCode = $cfg->effectiveVipReceivingBankCode();

        return [
            'bank_code' => $bankCode,
            'bank_label' => VietnamBanks::labelFor($bankCode),
            'account_number' => $cfg->decryptedVipReceivingBankAccount(),
            'account_name' => $cfg->effectiveVipReceivingBankName(),
            'amount_vnd' => (int) $subscription->paid_amount_vnd,
            'transfer_code' => (string) ($subscription->transfer_code ?? ''),
            'qr_url' => $this->buildVietQrUrl($subscription, $cfg, $template),
        ];
    }

    /**
     * Atomically transitions a pending_payment VietQR VIP order to active ONCE ONLY,
     * stacks its validity window cleanly, records cash-VIP referral commission, and writes an audit log.
     */
    public function approveVietQrOrder(
        VipSubscription $subscription,
        User $admin,
        ?string $note = null,
    ): VipSubscription {
        if (! $admin->is_admin) {
            throw new DomainException('Chỉ quản trị viên mới có quyền duyệt đơn nâng cấp VIP.');
        }

        return DB::transaction(function () use ($subscription, $admin, $note): VipSubscription {
            /** @var VipSubscription $locked */
            $locked = VipSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            $isExpiredUnactivatedVietQr = $locked->status === VipSubscription::STATUS_EXPIRED
                && $locked->payment_method === VipSubscription::METHOD_VIETQR
                && $locked->starts_at === null
                && $locked->ends_at === null;

            if ($locked->status !== VipSubscription::STATUS_PENDING_PAYMENT && ! $isExpiredUnactivatedVietQr) {
                throw new DomainException('Đơn nâng cấp VIP này đã được xử lý trước đó.');
            }

            User::query()->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();

            $plan = VipPlan::query()->find($locked->vip_plan_id);
            $durationDays = $this->resolveDurationDaysSnapshot($locked, $plan);
            $boostPercent = max(0, (int) $locked->cashback_boost_percent_snapshot);

            [$startsAt, $endsAt] = $this->resolveActivationWindow(
                userId: (int) $locked->user_id,
                durationDays: $durationDays,
                newBoostPercent: $boostPercent,
                excludeSubscriptionId: (int) $locked->id,
            );

            $oldValues = [
                'status' => $locked->status,
                'starts_at' => $locked->starts_at?->toIso8601String(),
                'ends_at' => $locked->ends_at?->toIso8601String(),
            ];

            $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;

            $locked->status = VipSubscription::STATUS_ACTIVE;
            $locked->starts_at = $startsAt;
            $locked->ends_at = $endsAt;
            $locked->boost_month_key = now(self::TIMEZONE)->format('Y-m');
            $locked->boost_used_this_month_vnd = 0;
            $locked->approved_by = $admin->id;
            $locked->approved_at = now();
            $locked->admin_note = $cleanNote;
            $locked->save();

            if ($isExpiredUnactivatedVietQr) {
                $this->reapplyReleasedVipPromoCodeLocked($locked);
            }

            if (class_exists(ReferralService::class)) {
                app(ReferralService::class)->recordCashVipCommission($locked);
            }

            $this->auditLogService->record(
                action: 'vip.approved',
                admin: $admin,
                subject: $locked,
                oldValues: $oldValues,
                newValues: [
                    'status' => $locked->status,
                    'user_id' => $locked->user_id,
                    'vip_plan_id' => $locked->vip_plan_id,
                    'payment_method' => $locked->payment_method,
                    'paid_amount_vnd' => $locked->paid_amount_vnd,
                    'transfer_code' => $locked->transfer_code,
                    'starts_at' => $locked->starts_at?->toIso8601String(),
                    'ends_at' => $locked->ends_at?->toIso8601String(),
                    'recovered_expired_order' => $isExpiredUnactivatedVietQr,
                    'duration_days' => $durationDays,
                ],
                reason: $cleanNote,
            );

            return $locked->fresh(['user', 'plan', 'promoCode', 'approver']) ?? $locked;
        });
    }

    /**
     * Atomically transitions a pending_payment VietQR VIP order to rejected,
     * releases any reserved VIP promo code usage, and records an immutable admin audit log.
     */
    public function rejectVietQrOrder(
        VipSubscription $subscription,
        User $admin,
        string $reason,
    ): VipSubscription {
        if (! $admin->is_admin) {
            throw new DomainException('Chỉ quản trị viên mới có quyền từ chối đơn nâng cấp VIP.');
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainException('Vui lòng nhập lý do từ chối đơn nâng cấp VIP.');
        }

        return DB::transaction(function () use ($subscription, $admin, $cleanReason): VipSubscription {
            /** @var VipSubscription $locked */
            $locked = VipSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== VipSubscription::STATUS_PENDING_PAYMENT) {
                throw new DomainException('Đơn nâng cấp VIP này đã được xử lý trước đó.');
            }

            $oldValues = [
                'status' => $locked->status,
                'admin_note' => $locked->admin_note,
            ];

            $locked->status = VipSubscription::STATUS_REJECTED;
            $locked->approved_by = $admin->id;
            $locked->approved_at = now();
            $locked->admin_note = mb_substr($cleanReason, 0, 500);
            $locked->save();

            $this->releaseReservedVipPromoCode($locked);

            $this->auditLogService->record(
                action: 'vip.rejected',
                admin: $admin,
                subject: $locked,
                oldValues: $oldValues,
                newValues: [
                    'status' => $locked->status,
                    'user_id' => $locked->user_id,
                    'vip_plan_id' => $locked->vip_plan_id,
                    'paid_amount_vnd' => $locked->paid_amount_vnd,
                    'transfer_code' => $locked->transfer_code,
                ],
                reason: $cleanReason,
            );

            return $locked->fresh(['user', 'plan', 'promoCode', 'approver']) ?? $locked;
        });
    }

    /**
     * Atomically cancels a user's own pending_payment VietQR VIP order and releases any reserved promo code.
     */
    public function cancelPendingVietQrOrder(User $user, VipSubscription $subscription): VipSubscription
    {
        return DB::transaction(function () use ($user, $subscription): VipSubscription {
            /** @var VipSubscription $locked */
            $locked = VipSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->user_id !== (int) $user->id) {
                throw new DomainException('Bạn không có quyền hủy đơn thanh toán VIP này.');
            }

            if ($locked->payment_method !== VipSubscription::METHOD_VIETQR) {
                throw new DomainException('Chỉ có thể hủy đơn thanh toán VIP qua VietQR đang chờ xác nhận.');
            }

            if ($locked->status !== VipSubscription::STATUS_PENDING_PAYMENT) {
                throw new DomainException('Đơn nâng cấp VIP này không còn ở trạng thái chờ thanh toán.');
            }

            $locked->status = VipSubscription::STATUS_CANCELLED;
            $locked->admin_note = 'Người dùng tự hủy đơn chờ thanh toán VietQR.';
            $locked->save();

            $this->releaseReservedVipPromoCode($locked);

            return $locked->fresh(['plan', 'promoCode']) ?? $locked;
        });
    }

    /**
     * Idempotently grants complimentary VIP trial days (mission reward or admin grant)
     * without charging the user's wallet. Stacks cleanly onto any active VIP subscription.
     */
    public function grantTrialDays(
        User $user,
        int $days,
        string $source,
        string $idempotencyKey,
        ?User $admin = null,
    ): VipSubscription {
        if ($days < 1 || $days > 3650) {
            throw new DomainException('Số ngày dùng thử VIP phải từ 1 đến 3.650 ngày.');
        }

        $key = $this->normalizeIdempotencyKey($idempotencyKey);
        $paymentMethod = in_array($source, [VipSubscription::METHOD_ADMIN_GRANT, VipSubscription::METHOD_MISSION_REWARD], true)
            ? $source
            : ($admin !== null ? VipSubscription::METHOD_ADMIN_GRANT : VipSubscription::METHOD_MISSION_REWARD);

        return DB::transaction(function () use ($user, $days, $source, $paymentMethod, $key, $admin): VipSubscription {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $existing = VipSubscription::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $lockedUser->id) {
                    throw new DomainException('Khóa giao dịch đã được sử dụng cho tài khoản khác.');
                }

                return $existing->fresh(['plan']) ?? $existing;
            }

            $activeVip = VipSubscription::query()
                ->where('user_id', $lockedUser->id)
                ->where('status', VipSubscription::STATUS_ACTIVE)
                ->where(static function ($query): void {
                    $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
                })
                ->whereNotNull('ends_at')
                ->where('ends_at', '>', now())
                ->orderByDesc('cashback_boost_percent_snapshot')
                ->orderByDesc('ends_at')
                ->lockForUpdate()
                ->first();

            $activeVipPlan = $activeVip !== null
                ? VipPlan::query()->find($activeVip->vip_plan_id)
                : null;

            $activeLowestPlan = VipPlan::query()
                ->where('is_active', true)
                ->orderBy('price_vnd')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();

            if ($activeVip !== null && $activeVipPlan !== null) {
                $plan = $activeVipPlan;
                $boostPercent = max(0, (int) $activeVip->cashback_boost_percent_snapshot);
                $monthlyCapVnd = max(0, (int) $activeVip->monthly_boost_cap_vnd_snapshot);
            } elseif ($activeLowestPlan !== null) {
                $plan = $activeLowestPlan;
                $boostPercent = max(0, (int) $activeLowestPlan->cashback_boost_percent);
                $monthlyCapVnd = max(0, (int) $activeLowestPlan->monthly_boost_cap_vnd);
            } else {
                $plan = VipPlan::query()->orderBy('price_vnd')->orderBy('id')->first()
                    ?? VipPlan::query()->firstOrCreate(
                        ['slug' => 'vip-trial-default'],
                        [
                            'name' => 'VIP Dùng Thử',
                            'tagline' => 'Gói dùng thử VIP tự động',
                            'badge_text' => 'Dùng thử',
                            'duration_days' => $days,
                            'price_vnd' => 0,
                            'original_price_vnd' => null,
                            'cashback_boost_percent' => self::FALLBACK_TRIAL_BOOST_PERCENT,
                            'monthly_boost_cap_vnd' => self::FALLBACK_TRIAL_MONTHLY_CAP_VND,
                            'first_withdrawal_min_vnd' => null,
                            'zero_withdrawal_fee' => true,
                            'priority_withdrawal' => false,
                            'is_popular' => false,
                            'is_active' => false,
                            'sort_order' => 999,
                            'perks_json' => null,
                        ],
                    );

                $boostPercent = self::FALLBACK_TRIAL_BOOST_PERCENT;
                $monthlyCapVnd = self::FALLBACK_TRIAL_MONTHLY_CAP_VND;
            }

            [$startsAt, $endsAt] = $this->resolveActivationWindow(
                userId: $lockedUser->id,
                durationDays: $days,
                newBoostPercent: $boostPercent,
            );

            $note = $admin !== null
                ? "Quản trị viên tặng {$days} ngày VIP ({$source})"
                : "Thưởng {$days} ngày VIP dùng thử ({$source})";

            $subscription = VipSubscription::query()->create([
                'user_id' => $lockedUser->id,
                'vip_plan_id' => $plan->id,
                'idempotency_key' => $key,
                'payment_method' => $paymentMethod,
                'status' => VipSubscription::STATUS_ACTIVE,
                'price_vnd' => 0,
                'discount_vnd' => 0,
                'paid_amount_vnd' => 0,
                'promo_code_id' => null,
                'transfer_code' => null,
                'cashback_boost_percent_snapshot' => $boostPercent,
                'monthly_boost_cap_vnd_snapshot' => $monthlyCapVnd,
                'boost_used_this_month_vnd' => 0,
                'boost_month_key' => now(self::TIMEZONE)->format('Y-m'),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'approved_by' => $admin?->id,
                'approved_at' => now(),
                'admin_note' => mb_substr($note, 0, 500),
            ]);

            $this->storeDurationDaysSnapshot($subscription, $days);

            if ($admin !== null) {
                $this->auditLogService->record(
                    action: 'vip.trial_granted',
                    admin: $admin,
                    subject: $subscription,
                    oldValues: null,
                    newValues: [
                        'user_id' => $lockedUser->id,
                        'days' => $days,
                        'source' => $source,
                        'boost_percent' => $boostPercent,
                        'monthly_cap_vnd' => $monthlyCapVnd,
                        'starts_at' => $startsAt->toIso8601String(),
                        'ends_at' => $endsAt->toIso8601String(),
                    ],
                    reason: $note,
                );
            }

            return $subscription->fresh(['plan']) ?? $subscription;
        });
    }

    /**
     * Marks all active VIP subscriptions whose ends_at has passed as expired,
     * and auto-expires pending_payment VietQR orders older than 24 hours (releasing reserved promo codes).
     */
    public function expireStaleSubscriptions(): int
    {
        $now = now();

        $expiredActive = VipSubscription::query()
            ->where('status', VipSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<', $now)
            ->update([
                'status' => VipSubscription::STATUS_EXPIRED,
                'updated_at' => $now,
            ]);

        $staleCutoff = $now->copy()->subHours(24);
        $stalePendingIds = VipSubscription::query()
            ->where('payment_method', VipSubscription::METHOD_VIETQR)
            ->where('status', VipSubscription::STATUS_PENDING_PAYMENT)
            ->where('created_at', '<=', $staleCutoff)
            ->pluck('id');

        $expiredPending = 0;

        foreach ($stalePendingIds as $subscriptionId) {
            $didExpire = DB::transaction(function () use ($subscriptionId, $staleCutoff): bool {
                /** @var VipSubscription|null $locked */
                $locked = VipSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();
                if (
                    $locked === null
                    || $locked->payment_method !== VipSubscription::METHOD_VIETQR
                    || $locked->status !== VipSubscription::STATUS_PENDING_PAYMENT
                    || ($locked->created_at !== null && $locked->created_at->gt($staleCutoff))
                ) {
                    return false;
                }

                $locked->status = VipSubscription::STATUS_EXPIRED;
                $locked->admin_note = $locked->admin_note ?: 'Tự động hết hạn sau 24 giờ chưa nhận thanh toán VietQR.';
                $locked->save();

                $this->releaseReservedVipPromoCode($locked);

                return true;
            });

            if ($didExpire) {
                $expiredPending++;
            }
        }

        return $expiredActive + $expiredPending;
    }

    /**
     * @return array{
     *     quote: array{
     *         vip_plan_id: int,
     *         payment_method: string,
     *         price_vnd: int,
     *         wallet_discount_percent: int,
     *         wallet_discount_vnd: int,
     *         promo_code_id: ?int,
     *         promo_code: ?string,
     *         promo_discount_vnd: int,
     *         discount_vnd: int,
     *         paid_amount_vnd: int
     *     },
     *     promo: ?PromoCode
     * }
     */
    private function buildQuote(
        User $user,
        VipPlan $plan,
        string $paymentMethod,
        ?string $promoCode,
        AppSetting $settings,
        bool $lockPromo,
    ): array {
        if (! $settings->isVipEnabled()) {
            throw new DomainException('Tính năng nâng cấp VIP hiện đang tạm đóng.');
        }

        if (! in_array($paymentMethod, [VipSubscription::METHOD_WALLET, VipSubscription::METHOD_VIETQR], true)) {
            throw new DomainException('Phương thức thanh toán VIP không hợp lệ.');
        }

        if ($paymentMethod === VipSubscription::METHOD_WALLET && ! $settings->isVipWalletConversionEnabled()) {
            throw new DomainException('Tính năng quy đổi số dư ví nâng cấp VIP hiện đang tạm đóng.');
        }

        if ($paymentMethod === VipSubscription::METHOD_VIETQR) {
            if (! $settings->isVipVietQrEnabled()) {
                throw new DomainException('Tính năng thanh toán VIP qua VietQR hiện đang tạm đóng.');
            }

            if (! $settings->isVipVietQrConfigured()) {
                throw new DomainException('Hệ thống chưa cấu hình đầy đủ tài khoản ngân hàng nhận thanh toán VIP.');
            }
        }

        if ($plan->is_active === false) {
            throw new DomainException('Gói VIP này hiện không khả dụng.');
        }

        $priceVnd = max(0, (int) $plan->price_vnd);
        $walletDiscountPercent = $paymentMethod === VipSubscription::METHOD_WALLET
            ? $settings->effectiveVipWalletDiscountPercent()
            : 0;
        $walletDiscountVnd = $walletDiscountPercent > 0
            ? intdiv($priceVnd * $walletDiscountPercent, 100)
            : 0;

        $promo = null;
        $promoDiscountVnd = 0;

        $normalizedCode = $promoCode !== null ? strtoupper(trim($promoCode)) : '';
        if ($normalizedCode !== '') {
            if (! $settings->isPromoCodesEnabled()) {
                throw new DomainException('Tính năng mã khuyến mãi hiện đang tạm đóng.');
            }

            $promoQuery = PromoCode::query()->where('code', $normalizedCode);
            if ($lockPromo) {
                $promoQuery->lockForUpdate();
            }

            $promo = $promoQuery->first();
            if ($promo === null) {
                throw new DomainException('Mã khuyến mãi không tồn tại.');
            }

            if (! $promo->isLiveNow()) {
                throw new DomainException('Mã khuyến mãi đã hết hạn hoặc chưa đến thời gian áp dụng.');
            }

            if ($promo->reward_type !== PromoCode::REWARD_VIP_DISCOUNT_PERCENT) {
                throw new DomainException('Mã khuyến mãi này không áp dụng cho thanh toán gói VIP.');
            }

            if ($promo->max_total_uses !== null && (int) $promo->used_count >= (int) $promo->max_total_uses) {
                throw new DomainException('Mã khuyến mãi đã hết lượt sử dụng.');
            }

            $userUsedCount = PromoRedemption::query()
                ->where('promo_code_id', $promo->id)
                ->where('user_id', $user->id)
                ->where('status', '!=', PromoRedemption::STATUS_REVERSED)
                ->count();

            if ($userUsedCount >= max(1, (int) $promo->max_uses_per_user)) {
                throw new DomainException('Bạn đã đạt giới hạn lượt sử dụng cho mã khuyến mãi này.');
            }

            if ($promo->vip_only && ! $user->hasActiveVip()) {
                throw new DomainException('Mã khuyến mãi này chỉ dành cho thành viên VIP hiện tại.');
            }

            if ($promo->first_order_only) {
                $hasUnlockedOrder = CashbackOrder::query()
                    ->where('user_id', $user->id)
                    ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->exists();
                if ($hasUnlockedOrder) {
                    throw new DomainException('Mã khuyến mãi này chỉ áp dụng cho tài khoản chưa có đơn hoàn tiền thành công.');
                }
            }

            if ((int) $promo->min_commission_vnd > 0) {
                $unlockedNetCommissionVnd = (int) CashbackOrder::query()
                    ->where('user_id', $user->id)
                    ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->where('has_clawback', false)
                    ->sum('net_commission_vnd');
                if ($unlockedNetCommissionVnd < (int) $promo->min_commission_vnd) {
                    throw new DomainException('Bạn chưa đạt mức hoa hồng ròng tối thiểu để sử dụng mã khuyến mãi này.');
                }
            }

            $remainingBudget = $promo->remainingBudgetVnd();
            if ($remainingBudget !== null && $remainingBudget <= 0) {
                throw new DomainException('Mã khuyến mãi đã hết ngân sách ưu đãi.');
            }

            $promoPercent = max(0, min(100, (int) $promo->reward_value));
            $promoDiscountVnd = intdiv($priceVnd * $promoPercent, 100);

            if ($promo->max_discount_vnd !== null && (int) $promo->max_discount_vnd > 0) {
                $promoDiscountVnd = min($promoDiscountVnd, (int) $promo->max_discount_vnd);
            }

            if ($remainingBudget !== null) {
                $promoDiscountVnd = min($promoDiscountVnd, $remainingBudget);
            }

            $promoDiscountVnd = min($promoDiscountVnd, max(0, $priceVnd - $walletDiscountVnd));
        }

        $discountVnd = min($priceVnd, $walletDiscountVnd + $promoDiscountVnd);
        $paidAmountVnd = max(0, $priceVnd - $discountVnd);

        return [
            'quote' => [
                'vip_plan_id' => (int) $plan->id,
                'payment_method' => $paymentMethod,
                'price_vnd' => $priceVnd,
                'wallet_discount_percent' => $walletDiscountPercent,
                'wallet_discount_vnd' => $walletDiscountVnd,
                'promo_code_id' => $promo?->id,
                'promo_code' => $promo?->code,
                'promo_discount_vnd' => $promoDiscountVnd,
                'discount_vnd' => $discountVnd,
                'paid_amount_vnd' => $paidAmountVnd,
            ],
            'promo' => $promo,
        ];
    }

    /**
     * Computes [starts_at, ends_at] for a newly activated VIP subscription.
     * - When upgrading to a strictly higher cashback_boost_percent than the currently active tier,
     *   activates IMMEDIATELY (`starts_at = now()`) carrying all remaining active duration cleanly
     *   and closes the superseded weaker tier(s) at `now()`.
     * - When renewing the same tier (or stacking an equal/lower tier), stacks cleanly onto latest ends_at.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveActivationWindow(
        int $userId,
        int $durationDays,
        int $newBoostPercent,
        ?int $excludeSubscriptionId = null,
    ): array {
        $now = now();
        $days = max(1, $durationDays);

        $activeSubs = VipSubscription::query()
            ->where('user_id', $userId)
            ->where('status', VipSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now)
            ->when($excludeSubscriptionId !== null, static fn ($query) => $query->where('id', '!=', $excludeSubscriptionId))
            ->orderBy('ends_at')
            ->lockForUpdate()
            ->get();

        if ($activeSubs->isEmpty()) {
            return [$now->copy(), $now->copy()->addDays($days)];
        }

        $latestEndRaw = $activeSubs->max('ends_at');
        $latestEnd = $latestEndRaw instanceof Carbon
            ? $latestEndRaw->copy()
            : Carbon::parse((string) $latestEndRaw);

        if ($latestEnd->lt($now)) {
            $latestEnd = $now->copy();
        }

        $currentActiveSubs = $activeSubs->filter(
            static fn (VipSubscription $sub): bool => $sub->starts_at === null || $sub->starts_at->lte($now),
        );
        $currentBoostPercent = $currentActiveSubs->isNotEmpty()
            ? (int) $currentActiveSubs->max('cashback_boost_percent_snapshot')
            : (int) $activeSubs->max('cashback_boost_percent_snapshot');

        if ($newBoostPercent > $currentBoostPercent) {
            foreach ($activeSubs as $existingSub) {
                if ((int) $existingSub->cashback_boost_percent_snapshot < $newBoostPercent) {
                    if ($existingSub->starts_at !== null && $existingSub->starts_at->gt($now)) {
                        $existingSub->starts_at = $now->copy();
                    }
                    $existingSub->ends_at = $now->copy();
                    $existingSub->status = VipSubscription::STATUS_EXPIRED;
                    $existingSub->save();
                }
            }

            return [$now->copy(), $latestEnd->copy()->addDays($days)];
        }

        return [$latestEnd->copy(), $latestEnd->copy()->addDays($days)];
    }

    private function consumeVipPromoCode(
        PromoCode $promo,
        User $user,
        VipSubscription $subscription,
        string $vipIdempotencyKey,
        int $promoDiscountVnd,
    ): void {
        PromoRedemption::query()->create([
            'promo_code_id' => $promo->id,
            'user_id' => $user->id,
            'idempotency_key' => $this->promoRedemptionIdempotencyKey($vipIdempotencyKey),
            'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
            'reward_amount_vnd' => max(0, $promoDiscountVnd),
            'reference_type' => $subscription->getMorphClass(),
            'reference_id' => $subscription->id,
            'status' => PromoRedemption::STATUS_APPLIED,
            'created_at' => now(),
        ]);

        $promo->used_count = (int) $promo->used_count + 1;
        $promo->budget_spent_vnd = (int) $promo->budget_spent_vnd + max(0, $promoDiscountVnd);
        $promo->save();
    }

    private function releaseReservedVipPromoCode(VipSubscription $subscription): void
    {
        if ($subscription->promo_code_id === null) {
            return;
        }

        $redemption = PromoRedemption::query()
            ->where('reference_type', $subscription->getMorphClass())
            ->where('reference_id', $subscription->id)
            ->where('status', PromoRedemption::STATUS_APPLIED)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $redemption->status = PromoRedemption::STATUS_REVERSED;
        $redemption->save();

        $promo = PromoCode::query()->whereKey($subscription->promo_code_id)->lockForUpdate()->first();
        if ($promo !== null) {
            $promo->used_count = max(0, (int) $promo->used_count - 1);
            $promo->budget_spent_vnd = max(0, (int) $promo->budget_spent_vnd - (int) $redemption->reward_amount_vnd);
            $promo->save();
        }
    }

    private function storeDurationDaysSnapshot(VipSubscription $subscription, int $durationDays): void
    {
        if (! Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot')) {
            return;
        }

        $subscription->forceFill(['duration_days_snapshot' => max(1, $durationDays)])->save();
    }

    private function resolveDurationDaysSnapshot(VipSubscription $subscription, ?VipPlan $plan): int
    {
        if (Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot')) {
            $snapshot = $subscription->getAttributes()['duration_days_snapshot'] ?? null;
            if (is_numeric($snapshot) && (int) $snapshot > 0) {
                return (int) $snapshot;
            }
        }

        return max(1, (int) ($plan?->duration_days ?? 30));
    }

    private function reapplyReleasedVipPromoCodeLocked(VipSubscription $subscription): void
    {
        if ($subscription->promo_code_id === null) {
            return;
        }

        $redemption = PromoRedemption::query()
            ->where('reference_type', $subscription->getMorphClass())
            ->where('reference_id', $subscription->id)
            ->where('status', PromoRedemption::STATUS_REVERSED)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $promo = PromoCode::query()->whereKey($subscription->promo_code_id)->lockForUpdate()->first();
        if ($promo === null) {
            return;
        }

        // Revalidate the promo under lock: while the VietQR order was expired, the code may
        // have been disabled, expired, exhausted, or consumed by other users.
        if (! $promo->isLiveNow()) {
            throw new DomainException("Mã khuyến mãi {$promo->code} đã hết hiệu lực nên không thể áp dụng lại. Vui lòng xử lý đơn thủ công.");
        }

        if ($promo->reward_type !== PromoCode::REWARD_VIP_DISCOUNT_PERCENT) {
            throw new DomainException("Mã khuyến mãi {$promo->code} không còn áp dụng cho gói VIP.");
        }

        if ($promo->max_total_uses !== null && (int) $promo->used_count >= (int) $promo->max_total_uses) {
            throw new DomainException("Mã khuyến mãi {$promo->code} đã hết lượt sử dụng nên không thể áp dụng lại.");
        }

        $userUsedCount = PromoRedemption::query()
            ->where('promo_code_id', $promo->id)
            ->where('user_id', $subscription->user_id)
            ->where('status', '!=', PromoRedemption::STATUS_REVERSED)
            ->count();

        if ($userUsedCount >= max(1, (int) $promo->max_uses_per_user)) {
            throw new DomainException("Tài khoản đã đạt giới hạn lượt sử dụng mã {$promo->code} nên không thể áp dụng lại.");
        }

        $rewardVnd = max(0, (int) $redemption->reward_amount_vnd);
        $remainingBudget = $promo->remainingBudgetVnd();
        if ($remainingBudget !== null && $rewardVnd > $remainingBudget) {
            throw new DomainException("Mã khuyến mãi {$promo->code} không còn đủ ngân sách ưu đãi để áp dụng lại.");
        }

        if ($promo->budget_cap_vnd !== null && ((int) $promo->budget_spent_vnd + $rewardVnd) > (int) $promo->budget_cap_vnd) {
            throw new DomainException("Mã khuyến mãi {$promo->code} không còn đủ ngân sách ưu đãi để áp dụng lại.");
        }

        $redemption->status = PromoRedemption::STATUS_APPLIED;
        $redemption->save();

        $promo->used_count = (int) $promo->used_count + 1;
        $promo->budget_spent_vnd = (int) $promo->budget_spent_vnd + $rewardVnd;
        $promo->save();
    }

    private function normalizeIdempotencyKey(string $idempotencyKey): string
    {
        $clean = trim($idempotencyKey);
        if ($clean === '' || strlen($clean) > 100) {
            throw new DomainException('Khóa chống trùng lặp giao dịch không hợp lệ.');
        }

        return $clean;
    }

    private function promoRedemptionIdempotencyKey(string $vipIdempotencyKey): string
    {
        $candidate = 'vip_promo:'.$vipIdempotencyKey;
        if (strlen($candidate) <= 100) {
            return $candidate;
        }

        return 'vip_promo:'.hash('sha256', $vipIdempotencyKey);
    }

    private function generateRandomCode(int $length): string
    {
        $alphabet = self::TRANSFER_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return $code;
    }
}

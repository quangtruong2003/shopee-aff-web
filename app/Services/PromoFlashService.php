<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\VipSubscription;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PromoFlashService
{
    public const CACHE_FLASH_KEY = 'growth.flash_active.v2';

    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const DEFAULT_TICKET_MAX_BONUS_VND = 50_000;

    public function __construct(
        private readonly WalletService $walletService,
        private readonly BudgetGuardService $budgetGuardService,
        private readonly MarginGuardrailService $marginGuardrailService,
        private readonly VipService $vipService,
    ) {}

    /**
     * Atomically validates and redeems a platform promo code for a member.
     * Enforces promo_codes_enabled, user lock/freeze state, idempotency, usage/user caps,
     * eligibility flags, and promo + global daily/monthly budget caps.
     *
     * @return array{
     *     ok: bool,
     *     idempotent: bool,
     *     consumed: bool,
     *     code: string,
     *     promo_code_id: ?int,
     *     reward_type: string,
     *     reward_value: int,
     *     reward_amount_vnd: int,
     *     redemption: ?PromoRedemption,
     *     ticket: ?UserBoostTicket,
     *     message: string
     * }
     */
    public function redeemPromoCode(User $user, string $rawCode, string $idempotencyKey): array
    {
        $code = strtoupper(trim($rawCode));
        if ($code === '') {
            throw new DomainException('Vui lòng nhập mã khuyến mãi.');
        }

        $key = trim($idempotencyKey);
        if ($key === '' || strlen($key) > 100) {
            throw new DomainException('Khóa chống trùng lặp giao dịch không hợp lệ.');
        }

        $settings = AppSetting::current(fresh: true);
        if (! $settings->isPromoCodesEnabled()) {
            throw new DomainException('Tính năng mã khuyến mãi hiện đang tạm đóng.');
        }

        return DB::transaction(function () use ($user, $code, $key, $settings): array {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                throw new DomainException('Tài khoản của bạn đang bị tạm khóa chức năng nhận ưu đãi.');
            }

            $existingRedemption = PromoRedemption::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existingRedemption !== null) {
                if ((int) $existingRedemption->user_id !== (int) $lockedUser->id) {
                    throw new DomainException('Khóa giao dịch đã được sử dụng cho tài khoản khác.');
                }

                $existingPromo = $existingRedemption->promoCode;
                $existingTicket = $existingRedemption->reference_type === UserBoostTicket::class && $existingRedemption->reference_id !== null
                    ? UserBoostTicket::query()->find($existingRedemption->reference_id)
                    : null;

                return [
                    'ok' => true,
                    'idempotent' => true,
                    'consumed' => true,
                    'code' => $existingPromo?->code ?? $code,
                    'promo_code_id' => $existingRedemption->promo_code_id,
                    'reward_type' => (string) $existingRedemption->reward_type,
                    'reward_value' => (int) ($existingPromo?->reward_value ?? $existingRedemption->reward_amount_vnd),
                    'reward_amount_vnd' => (int) $existingRedemption->reward_amount_vnd,
                    'redemption' => $existingRedemption,
                    'ticket' => $existingTicket,
                    'message' => 'Mã khuyến mãi này đã được áp dụng trước đó.',
                ];
            }

            $promo = PromoCode::query()
                ->where('code', $code)
                ->lockForUpdate()
                ->first();

            if ($promo === null) {
                throw new DomainException('Mã khuyến mãi không tồn tại.');
            }

            if (! $promo->isLiveNow()) {
                throw new DomainException('Mã khuyến mãi đã hết hạn hoặc chưa đến thời gian áp dụng.');
            }

            if ($promo->max_total_uses !== null && (int) $promo->used_count >= (int) $promo->max_total_uses) {
                throw new DomainException('Mã khuyến mãi đã hết lượt sử dụng.');
            }

            $userUsedCount = PromoRedemption::query()
                ->where('promo_code_id', $promo->id)
                ->where('user_id', $lockedUser->id)
                ->where('status', '!=', PromoRedemption::STATUS_REVERSED)
                ->count();

            if ($userUsedCount >= max(1, (int) $promo->max_uses_per_user)) {
                throw new DomainException('Bạn đã đạt giới hạn lượt sử dụng cho mã khuyến mãi này.');
            }

            if ($promo->first_order_only) {
                $hasUnlockedOrder = CashbackOrder::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->exists();
                if ($hasUnlockedOrder) {
                    throw new DomainException('Mã khuyến mãi này chỉ áp dụng cho thành viên chưa có đơn hoàn tiền thành công.');
                }
            }

            if ($promo->vip_only && ! $lockedUser->hasActiveVip()) {
                throw new DomainException('Mã khuyến mãi này chỉ dành cho thành viên VIP đang hoạt động.');
            }

            if ((int) $promo->min_commission_vnd > 0) {
                $unlockedNetCommissionVnd = (int) CashbackOrder::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->where('has_clawback', false)
                    ->sum('net_commission_vnd');
                if ($unlockedNetCommissionVnd < (int) $promo->min_commission_vnd) {
                    throw new DomainException('Bạn chưa đạt mức hoa hồng ròng tối thiểu để sử dụng mã khuyến mãi này.');
                }
            }

            if ($promo->reward_type === PromoCode::REWARD_VIP_DISCOUNT_PERCENT) {
                $remainingBudget = $promo->remainingBudgetVnd();
                if ($remainingBudget !== null && $remainingBudget <= 0) {
                    throw new DomainException('Mã khuyến mãi đã hết ngân sách ưu đãi.');
                }

                $pct = max(0, min(100, (int) $promo->reward_value));
                $capSuffix = $promo->max_discount_vnd !== null && (int) $promo->max_discount_vnd > 0
                    ? ' (tối đa '.number_format((int) $promo->max_discount_vnd, 0, ',', '.').'đ)'
                    : '';

                return [
                    'ok' => true,
                    'idempotent' => false,
                    'consumed' => false,
                    'code' => $promo->code,
                    'promo_code_id' => $promo->id,
                    'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
                    'reward_value' => $pct,
                    'reward_amount_vnd' => 0,
                    'redemption' => null,
                    'ticket' => null,
                    'message' => "Mã {$promo->code} hợp lệ (giảm {$pct}% gói VIP{$capSuffix}). Vui lòng áp dụng mã này tại trang thanh toán /vip.",
                ];
            }

            if ($promo->reward_type === PromoCode::REWARD_CASHBACK_BOOST_TICKET) {
                $boostPercent = max(1, min(100, (int) $promo->reward_value));
                $maxBonusVnd = $promo->max_discount_vnd !== null && (int) $promo->max_discount_vnd > 0
                    ? (int) $promo->max_discount_vnd
                    : self::DEFAULT_TICKET_MAX_BONUS_VND;
                $ttlHours = max(1, (int) ($promo->ticket_ttl_hours ?: 48));
                $budgetCostVnd = $maxBonusVnd;

                if ($promo->budget_cap_vnd !== null && ((int) $promo->budget_spent_vnd + $budgetCostVnd) > (int) $promo->budget_cap_vnd) {
                    throw new DomainException('Mã khuyến mãi đã hết ngân sách ưu đãi.');
                }

                if (! $this->budgetGuardService->consumePromoBudget($budgetCostVnd, $settings)) {
                    throw new DomainException('Ngân sách khuyến mãi trong ngày/tháng đã đạt hạn mức. Vui lòng thử lại sau.');
                }

                $budgetNow = now(self::TIMEZONE);

                $ticket = UserBoostTicket::query()->create([
                    'user_id' => $lockedUser->id,
                    'source' => UserBoostTicket::SOURCE_PROMO_CODE,
                    'source_id' => $promo->id,
                    'boost_percent' => $boostPercent,
                    'max_bonus_vnd' => $maxBonusVnd,
                    'status' => UserBoostTicket::STATUS_ACTIVE,
                    'expires_at' => now()->addHours($ttlHours),
                    'budget_reserved_vnd' => $budgetCostVnd,
                    'budget_refunded_vnd' => 0,
                    'applied_bonus_vnd' => 0,
                    'budget_day_key' => $budgetNow->format('Y-m-d'),
                    'budget_month_key' => $budgetNow->format('Y-m'),
                ]);

                $redemption = PromoRedemption::query()->create([
                    'promo_code_id' => $promo->id,
                    'user_id' => $lockedUser->id,
                    'idempotency_key' => $key,
                    'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
                    'reward_amount_vnd' => 0,
                    'reference_type' => $ticket->getMorphClass(),
                    'reference_id' => $ticket->id,
                    'status' => PromoRedemption::STATUS_APPLIED,
                    'created_at' => now(),
                ]);

                $promo->used_count = (int) $promo->used_count + 1;
                $promo->budget_spent_vnd = (int) $promo->budget_spent_vnd + $budgetCostVnd;
                $promo->save();

                $capFmt = number_format($maxBonusVnd, 0, ',', '.');

                return [
                    'ok' => true,
                    'idempotent' => false,
                    'consumed' => true,
                    'code' => $promo->code,
                    'promo_code_id' => $promo->id,
                    'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
                    'reward_value' => $boostPercent,
                    'reward_amount_vnd' => 0,
                    'redemption' => $redemption,
                    'ticket' => $ticket,
                    'message' => "Đổi mã thành công! Bạn nhận được vé tăng +{$boostPercent}% hoàn tiền (tối đa {$capFmt}đ, hiệu lực {$ttlHours} giờ).",
                ];
            }

            if ($promo->reward_type === PromoCode::REWARD_FIXED_WALLET_BONUS) {
                $rewardVnd = max(0, (int) $promo->reward_value);
                if ($rewardVnd <= 0) {
                    throw new DomainException('Giá trị thưởng của mã khuyến mãi không hợp lệ.');
                }

                if ($promo->budget_cap_vnd !== null && ((int) $promo->budget_spent_vnd + $rewardVnd) > (int) $promo->budget_cap_vnd) {
                    throw new DomainException('Mã khuyến mãi đã hết ngân sách thưởng.');
                }

                if (! $this->budgetGuardService->consumePromoBudget($rewardVnd, $settings)) {
                    throw new DomainException('Ngân sách khuyến mãi trong ngày/tháng đã đạt hạn mức. Vui lòng thử lại sau.');
                }

                $redemption = PromoRedemption::query()->create([
                    'promo_code_id' => $promo->id,
                    'user_id' => $lockedUser->id,
                    'idempotency_key' => $key,
                    'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
                    'reward_amount_vnd' => $rewardVnd,
                    'reference_type' => null,
                    'reference_id' => null,
                    'status' => PromoRedemption::STATUS_APPLIED,
                    'created_at' => now(),
                ]);

                $this->walletService->creditPromoBonus(
                    user: $lockedUser,
                    amountVnd: $rewardVnd,
                    reference: $redemption,
                    note: "Thưởng nhập mã khuyến mãi {$promo->code}",
                );

                $promo->used_count = (int) $promo->used_count + 1;
                $promo->budget_spent_vnd = (int) $promo->budget_spent_vnd + $rewardVnd;
                $promo->save();

                $amtFmt = number_format($rewardVnd, 0, ',', '.');

                return [
                    'ok' => true,
                    'idempotent' => false,
                    'consumed' => true,
                    'code' => $promo->code,
                    'promo_code_id' => $promo->id,
                    'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
                    'reward_value' => $rewardVnd,
                    'reward_amount_vnd' => $rewardVnd,
                    'redemption' => $redemption,
                    'ticket' => null,
                    'message' => "Áp dụng mã {$promo->code} thành công! Đã cộng +{$amtFmt}đ vào ví Khả dụng.",
                ];
            }

            throw new DomainException('Loại phần thưởng của mã khuyến mãi không được hỗ trợ.');
        });
    }

    /**
     * Returns live Flash Boost campaigns sorted by ends_at ascending, cached for 60 seconds.
     * Caches plain raw attribute arrays only so Laravel's serializable_classes=false cache policy is respected.
     *
     * @return Collection<int, FlashCampaign>
     */
    public function activeFlashCampaigns(): Collection
    {
        $cached = Cache::get(self::CACHE_FLASH_KEY);

        if (is_array($cached)) {
            $rows = $this->extractValidCachedFlashRows($cached);

            if ($rows !== null) {
                return $this->hydrateFlashCampaigns($rows);
            }

            Cache::forget(self::CACHE_FLASH_KEY);
        } elseif ($cached !== null) {
            Cache::forget(self::CACHE_FLASH_KEY);
        }

        $campaigns = FlashCampaign::query()->liveNow()->orderBy('ends_at')->get();

        $rows = $campaigns
            ->map(static fn (FlashCampaign $campaign): array => $campaign->getRawOriginal())
            ->values()
            ->all();

        Cache::put(self::CACHE_FLASH_KEY, $rows, 60);

        return $campaigns;
    }

    public function clearFlashCache(): void
    {
        Cache::forget(self::CACHE_FLASH_KEY);
        Cache::forget('growth.flash_active.v1');
    }

    /**
     * Validates that a cached payload is a list of plain scalar/null attribute arrays.
     *
     * @param  array<mixed, mixed>  $cached
     * @return list<array<string, scalar|null>>|null
     */
    private function extractValidCachedFlashRows(array $cached): ?array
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
     * Rehydrates cached raw attribute arrays into Eloquent FlashCampaign models.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @return Collection<int, FlashCampaign>
     */
    private function hydrateFlashCampaigns(array $rows): Collection
    {
        $prototype = new FlashCampaign;

        return $prototype->newCollection(array_map(
            static fn (array $row): FlashCampaign => $prototype->newFromBuilder($row),
            $rows,
        ));
    }

    /**
     * Evaluates eligible buyer boost sources (VIP subscription, live Flash campaign, active Boost ticket)
     * together with the active referrer tier rate through MarginGuardrailService, then clamps buyer boost
     * cleanly by VIP monthly cap, Flash order/budget cap, and Ticket max_bonus_vnd.
     *
     * @return array{
     *     boost_amount_vnd: int,
     *     boost_source: ?string,
     *     margin_guardrail_applied: bool,
     *     guardrail: array<string, mixed>,
     *     vip_sub_id: ?int,
     *     flash_id: ?int,
     *     ticket_id: ?int,
     *     vip_boost_vnd: int,
     *     flash_boost_vnd: int,
     *     ticket_boost_vnd: int
     * }
     */
    public function resolveOrderBoost(User $user, CashbackOrder $order, int $netCommissionVnd): array
    {
        $settings = AppSetting::current();
        $net = max(0, $netCommissionVnd);

        $referrerRatePercent = 0;
        if (class_exists(ReferralService::class)) {
            $referrerMeta = app(ReferralService::class)->resolveReferrerOrderRate($user, $settings);
            $referrerRatePercent = max(0, (int) ($referrerMeta['rate_percent'] ?? 0));
        }

        if ($net <= 0 || $order->payout_status === CashbackOrder::PAYOUT_CANCELLED) {
            $guardrail = $this->marginGuardrailService->calculateOrderPayouts(
                netCommissionVnd: 0,
                baseCashbackRatePercent: (int) $order->cashback_rate_percent,
                requestedBuyerBoostPercent: 0,
                requestedBuyerFixedBonusVnd: 0,
                requestedReferrerRatePercent: $referrerRatePercent,
                settings: $settings,
            );

            return [
                'boost_amount_vnd' => 0,
                'boost_source' => null,
                'margin_guardrail_applied' => (bool) $guardrail['margin_guardrail_applied'],
                'guardrail' => $guardrail,
                'vip_sub_id' => null,
                'flash_id' => null,
                'ticket_id' => null,
                'vip_boost_vnd' => 0,
                'flash_boost_vnd' => 0,
                'ticket_boost_vnd' => 0,
            ];
        }

        $referenceTime = $order->ordered_at ?? $order->created_at ?? now();
        $currentMonth = now(self::TIMEZONE)->format('Y-m');

        // 1) VIP Subscription active at ordered_at (reset monthly boost counter on month rollover)
        $vipSub = null;
        $vipBoostPercent = 0;
        $vipRemainingCap = 0;

        if ($settings->isVipEnabled()) {
            $candidateVip = $this->findEligibleVipSubscription($user, $referenceTime);
            if ($candidateVip !== null) {
                $usedThisMonth = $this->vipService->monthlyBoostUsedVnd((int) $user->id, $currentMonth);
                $remainingCap = max(0, (int) $candidateVip->monthly_boost_cap_vnd_snapshot - $usedThisMonth);
                $candidatePct = max(0, (int) $candidateVip->cashback_boost_percent_snapshot);

                if ($candidatePct > 0 && $remainingCap > 0) {
                    $vipSub = $candidateVip;
                    $vipBoostPercent = $candidatePct;
                    $vipRemainingCap = $remainingCap;
                }
            }
        }

        // 2) Best Flash Campaign active at ordered_at with capacity & matching order amount/category
        $flash = null;
        $flashBoostPercent = 0;
        $flashEffectiveCap = null;

        if ($settings->isFlashDealsEnabled()) {
            $candidateFlash = $this->findBestMatchingFlashCampaign($order, $referenceTime);
            if ($candidateFlash !== null && (int) $candidateFlash->boost_percent > 0) {
                $flashCap = $this->computeFlashEffectiveCap($candidateFlash);
                if ($flashCap === null || $flashCap > 0) {
                    $flash = $candidateFlash;
                    $flashBoostPercent = max(0, (int) $candidateFlash->boost_percent);
                    $flashEffectiveCap = $flashCap;
                }
            }
        }

        // 3) Highest UserBoostTicket valid at ordered_at (prefer ticket already reserved for this order)
        $ticket = $this->findEligibleBoostTicket($user, $order, $referenceTime);
        $ticketBoostPercent = $ticket !== null ? max(0, (int) $ticket->boost_percent) : 0;
        $ticketCap = $ticket !== null && (int) $ticket->max_bonus_vnd > 0 ? (int) $ticket->max_bonus_vnd : null;

        $combinedBoostPercent = $vipBoostPercent + $flashBoostPercent + $ticketBoostPercent;

        $guardrail = $this->marginGuardrailService->calculateOrderPayouts(
            netCommissionVnd: $net,
            baseCashbackRatePercent: (int) $order->cashback_rate_percent,
            requestedBuyerBoostPercent: $combinedBoostPercent,
            requestedBuyerFixedBonusVnd: 0,
            requestedReferrerRatePercent: $referrerRatePercent,
            settings: $settings,
        );

        $vipRaw = $vipBoostPercent > 0 ? intdiv($net * $vipBoostPercent, 100) : 0;
        $vipCapped = min($vipRaw, $vipRemainingCap);

        $flashRaw = $flashBoostPercent > 0 ? intdiv($net * $flashBoostPercent, 100) : 0;
        $flashCapped = $flashEffectiveCap !== null ? min($flashRaw, $flashEffectiveCap) : $flashRaw;

        $ticketRaw = $ticketBoostPercent > 0 ? intdiv($net * $ticketBoostPercent, 100) : 0;
        $ticketCapped = $ticketCap !== null ? min($ticketRaw, $ticketCap) : $ticketRaw;

        $remainingGuardrailBoost = max(0, (int) $guardrail['buyer_boost_vnd']);

        $vipAmount = min($vipCapped, $remainingGuardrailBoost);
        $remainingGuardrailBoost -= $vipAmount;

        $flashAmount = min($flashCapped, $remainingGuardrailBoost);
        $remainingGuardrailBoost -= $flashAmount;

        $ticketAmount = min($ticketCapped, $remainingGuardrailBoost);

        $totalBoostVnd = $vipAmount + $flashAmount + $ticketAmount;
        $marginGuardrailApplied = (bool) $guardrail['margin_guardrail_applied'];

        if ($totalBoostVnd < (int) $guardrail['buyer_boost_vnd'] && $referrerRatePercent > 0) {
            $wasBuyerClampedByGuardrail = (int) $guardrail['buyer_boost_vnd'] < (int) $guardrail['raw_buyer_boost_vnd'];
            $guardrail = $this->marginGuardrailService->calculateOrderPayouts(
                netCommissionVnd: $net,
                baseCashbackRatePercent: (int) $order->cashback_rate_percent,
                requestedBuyerBoostPercent: 0,
                requestedBuyerFixedBonusVnd: $totalBoostVnd,
                requestedReferrerRatePercent: $referrerRatePercent,
                settings: $settings,
            );
            $marginGuardrailApplied = $wasBuyerClampedByGuardrail || (bool) $guardrail['margin_guardrail_applied'];
            $guardrail['margin_guardrail_applied'] = $marginGuardrailApplied;
        }

        $sources = [];
        if ($vipAmount > 0 && $vipSub !== null) {
            $sources[] = 'vip';
        }
        if ($flashAmount > 0 && $flash !== null) {
            $sources[] = 'flash';
        }
        if ($ticketAmount > 0 && $ticket !== null) {
            $sources[] = 'ticket';
        }

        return [
            'boost_amount_vnd' => $totalBoostVnd,
            'boost_source' => $sources !== [] ? implode('+', $sources) : null,
            'margin_guardrail_applied' => $marginGuardrailApplied,
            'guardrail' => $guardrail,
            'vip_sub_id' => $vipAmount > 0 ? $vipSub?->id : null,
            'flash_id' => $flashAmount > 0 ? $flash?->id : null,
            'ticket_id' => $ticketAmount > 0 ? $ticket?->id : null,
            'vip_boost_vnd' => $vipAmount,
            'flash_boost_vnd' => $flashAmount,
            'ticket_boost_vnd' => $ticketAmount,
        ];
    }

    /**
     * Computes only the incremental buyer boost owed for a post-unlock net commission increase.
     * Caps already consumed by the order's original boost remain respected.
     *
     * @return array{
     *     boost_amount_vnd: int,
     *     boost_source: ?string,
     *     margin_guardrail_applied: bool,
     *     vip_sub_id: ?int,
     *     flash_id: ?int,
     *     ticket_id: ?int,
     *     vip_boost_vnd: int,
     *     flash_boost_vnd: int,
     *     ticket_boost_vnd: int
     * }
     */
    public function resolveUnlockedOrderBoostDelta(
        User $user,
        CashbackOrder $order,
        int $deltaNetCommissionVnd,
        int $alreadyCreditedVnd = 0,
        ?array $priorBreakdown = null,
    ): array {
        $zero = [
            'boost_amount_vnd' => 0,
            'boost_source' => null,
            'margin_guardrail_applied' => false,
            'vip_sub_id' => null,
            'flash_id' => null,
            'ticket_id' => null,
            'vip_boost_vnd' => 0,
            'flash_boost_vnd' => 0,
            'ticket_boost_vnd' => 0,
        ];

        $deltaNet = max(0, $deltaNetCommissionVnd);
        if ($deltaNet <= 0 || $order->payout_status === CashbackOrder::PAYOUT_CANCELLED) {
            return $zero;
        }

        $settings = AppSetting::current();
        $referenceTime = $order->ordered_at ?? $order->created_at ?? now();
        $currentMonth = now(self::TIMEZONE)->format('Y-m');
        $sourceTokens = array_values(array_filter(explode('+', strtolower(trim((string) ($order->boost_source ?? ''))))));
        if ($sourceTokens === []) {
            return $zero;
        }

        $breakdown = is_array($priorBreakdown)
            ? $priorBreakdown
            : (is_array($order->boost_breakdown_json) ? $order->boost_breakdown_json : []);
        $alreadyCreditedVnd = max(0, $alreadyCreditedVnd);

        $referrerRatePercent = 0;
        if (class_exists(ReferralService::class)) {
            $referrerMeta = app(ReferralService::class)->resolveReferrerOrderRate($user, $settings);
            $referrerRatePercent = max(0, (int) ($referrerMeta['rate_percent'] ?? 0));
        }

        // 1) VIP: cap is enforced against actual monthly usage, so prior VIP boost is already deducted.
        $vipSub = null;
        $vipPct = 0;
        $vipAmount = 0;
        $vipRaw = 0;
        if ($settings->isVipEnabled() && in_array('vip', $sourceTokens, true)) {
            $vipSubId = isset($breakdown['vip_sub_id']) ? (int) $breakdown['vip_sub_id'] : null;
            $candidateVip = $vipSubId !== null
                ? VipSubscription::query()->whereKey($vipSubId)->where('user_id', $user->id)->lockForUpdate()->first()
                : $this->findEligibleVipSubscription($user, $referenceTime, forUpdate: true);

            if ($candidateVip !== null && ! $this->wasVipActiveAt($candidateVip, $referenceTime)) {
                $candidateVip = null;
            }

            if ($candidateVip !== null) {
                $usedThisMonth = $this->vipService->monthlyBoostUsedVnd((int) $user->id, $currentMonth);
                $remainingCap = max(0, (int) $candidateVip->monthly_boost_cap_vnd_snapshot - $usedThisMonth);
                $candidatePct = max(0, (int) $candidateVip->cashback_boost_percent_snapshot);
                $raw = $candidatePct > 0 ? intdiv($deltaNet * $candidatePct, 100) : 0;
                if ($raw > 0 && $remainingCap > 0) {
                    $vipSub = $candidateVip;
                    $vipPct = $candidatePct;
                    $vipRaw = $raw;
                    $vipAmount = min($raw, $remainingCap);
                }
            }
        }

        // 2) Flash: resolve the exact campaign remembered at credit time so an exhausted/inactive
        //    campaign still pays the earned delta (within its remaining budget/per-order cap).
        $flash = null;
        $flashPct = 0;
        $flashAmount = 0;
        $flashRaw = 0;
        if ($settings->isFlashDealsEnabled() && in_array('flash', $sourceTokens, true)) {
            $flashId = isset($breakdown['flash_id']) ? (int) $breakdown['flash_id'] : null;
            $candidateFlash = null;
            if ($flashId !== null) {
                $candidateFlash = FlashCampaign::query()->whereKey($flashId)->lockForUpdate()->first();
            }
            if ($candidateFlash === null) {
                $candidateFlash = $this->findFlashCampaignForOrderAt(
                    $order,
                    $referenceTime,
                    requireCapacity: false,
                    forUpdate: true,
                );
            }

            if ($candidateFlash !== null && ! $this->wasFlashActiveAt($candidateFlash, $referenceTime)) {
                $candidateFlash = null;
            }

            if ($candidateFlash !== null && (int) $candidateFlash->boost_percent > 0) {
                $pct = max(0, (int) $candidateFlash->boost_percent);
                $raw = intdiv($deltaNet * $pct, 100);
                $caps = [];
                if ((int) $candidateFlash->max_bonus_per_order_vnd > 0) {
                    $priorFlash = $this->priorForSourceCap('flash', $sourceTokens, $alreadyCreditedVnd, $breakdown);
                    $caps[] = max(0, (int) $candidateFlash->max_bonus_per_order_vnd - $priorFlash);
                }
                $remainingBudget = $candidateFlash->remainingBudgetVnd();
                if ($remainingBudget !== null) {
                    $caps[] = $remainingBudget;
                }
                $amount = max(0, $raw);
                if ($caps !== []) {
                    $amount = min($amount, min($caps));
                }
                if ($amount > 0) {
                    $flash = $candidateFlash;
                    $flashPct = $pct;
                    $flashRaw = $raw;
                    $flashAmount = $amount;
                }
            }
        }

        // 3) Ticket: use the ticket remembered on the order and never exceed max_bonus/reserved budget.
        $ticket = null;
        $ticketPct = 0;
        $ticketAmount = 0;
        $ticketRaw = 0;
        if (in_array('ticket', $sourceTokens, true)) {
            $ticketId = isset($breakdown['ticket_id']) ? (int) $breakdown['ticket_id'] : null;
            $candidateTicket = $ticketId !== null
                ? UserBoostTicket::query()
                    ->whereKey($ticketId)
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first()
                : UserBoostTicket::query()
                    ->where('user_id', $user->id)
                    ->where('used_on_order_id', $order->id)
                    ->whereIn('status', [UserBoostTicket::STATUS_ACTIVE, UserBoostTicket::STATUS_USED])
                    ->orderByDesc('boost_percent')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

            if ($candidateTicket !== null) {
                $eligibleAtOrder = true;
                if ($candidateTicket->created_at !== null && $candidateTicket->created_at->gt($referenceTime)) {
                    $eligibleAtOrder = false;
                }
                if ($candidateTicket->expires_at !== null && $candidateTicket->expires_at->lt($referenceTime)) {
                    $eligibleAtOrder = false;
                }
                $belongsToOrder = (int) ($candidateTicket->used_on_order_id ?? 0) === (int) $order->id;
                if (! $eligibleAtOrder || ! $belongsToOrder || ! in_array($candidateTicket->status, [UserBoostTicket::STATUS_ACTIVE, UserBoostTicket::STATUS_USED], true)) {
                    $candidateTicket = null;
                }
            }

            if ($candidateTicket !== null && (int) $candidateTicket->boost_percent > 0) {
                $pct = max(0, (int) $candidateTicket->boost_percent);
                $raw = intdiv($deltaNet * $pct, 100);
                $priorTicket = $this->priorForSourceCap('ticket', $sourceTokens, $alreadyCreditedVnd, $breakdown);
                $caps = [];
                if ((int) $candidateTicket->max_bonus_vnd > 0) {
                    $caps[] = max(0, (int) $candidateTicket->max_bonus_vnd - $priorTicket);
                }
                $amount = max(0, $raw);
                if ($caps !== []) {
                    $amount = min($amount, min($caps));
                }
                if ($amount > 0) {
                    $ticket = $candidateTicket;
                    $ticketPct = $pct;
                    $ticketRaw = $raw;
                    $ticketAmount = $amount;
                }
            }
        }

        // Aggregate guardrail/order-bonus cap must account for boost already paid on this order,
        // otherwise a delta could be capped at a fresh max_order_bonus_vnd and double-pay the order.
        $fullNetVnd = max(0, (int) $order->net_commission_vnd);
        $combinedPct = ($vipAmount > 0 ? $vipPct : 0)
            + ($flashAmount > 0 ? $flashPct : 0)
            + ($ticketAmount > 0 ? $ticketPct : 0);
        $guardrailFull = $this->marginGuardrailService->calculateOrderPayouts(
            netCommissionVnd: $fullNetVnd,
            baseCashbackRatePercent: (int) $order->cashback_rate_percent,
            requestedBuyerBoostPercent: $combinedPct,
            requestedBuyerFixedBonusVnd: 0,
            requestedReferrerRatePercent: $referrerRatePercent,
            settings: $settings,
        );

        $rawDeltaTotal = $vipAmount + $flashAmount + $ticketAmount;
        $allowedDelta = max(0, (int) $guardrailFull['buyer_boost_vnd'] - $alreadyCreditedVnd);
        $maxOrderBonusVnd = $settings->effectiveMaxOrderBonusVnd();
        if ($maxOrderBonusVnd > 0) {
            $allowedDelta = min($allowedDelta, max(0, $maxOrderBonusVnd - $alreadyCreditedVnd));
        }

        $remainingDelta = min($rawDeltaTotal, $allowedDelta);
        $vipAmount = min($vipAmount, $remainingDelta);
        $remainingDelta -= $vipAmount;
        $flashAmount = min($flashAmount, $remainingDelta);
        $remainingDelta -= $flashAmount;
        $ticketAmount = min($ticketAmount, $remainingDelta);

        $sources = [];
        if ($vipAmount > 0) {
            $sources[] = 'vip';
        }
        if ($flashAmount > 0) {
            $sources[] = 'flash';
        }
        if ($ticketAmount > 0) {
            $sources[] = 'ticket';
        }

        $sourceCapApplied = ($vipAmount > 0 && $vipAmount < $vipRaw)
            || ($flashAmount > 0 && $flashAmount < $flashRaw)
            || ($ticketAmount > 0 && $ticketAmount < $ticketRaw);

        return [
            'boost_amount_vnd' => $vipAmount + $flashAmount + $ticketAmount,
            'boost_source' => $sources !== [] ? implode('+', $sources) : null,
            'margin_guardrail_applied' => (bool) $guardrailFull['margin_guardrail_applied'] || $sourceCapApplied,
            'vip_sub_id' => $vipAmount > 0 ? $vipSub?->id : null,
            'flash_id' => $flashAmount > 0 ? $flash?->id : null,
            'ticket_id' => $ticketAmount > 0 ? $ticket?->id : null,
            'vip_boost_vnd' => $vipAmount,
            'flash_boost_vnd' => $flashAmount,
            'ticket_boost_vnd' => $ticketAmount,
        ];
    }

    /**
     * Produces a breakdown of already-credited boost per source. Legacy pre-migration orders
     * without a stored breakdown fall back conservatively to the full credited amount.
     */
    public function priorBreakdownForOrder(CashbackOrder $order, int $alreadyCreditedVnd): array
    {
        $sourceTokens = array_values(array_filter(explode('+', strtolower(trim((string) ($order->boost_source ?? ''))))));
        $breakdown = is_array($order->boost_breakdown_json) ? $order->boost_breakdown_json : [];

        return [
            'vip' => $this->priorForSourceCap('vip', $sourceTokens, $alreadyCreditedVnd, $breakdown),
            'flash' => $this->priorForSourceCap('flash', $sourceTokens, $alreadyCreditedVnd, $breakdown),
            'ticket' => $this->priorForSourceCap('ticket', $sourceTokens, $alreadyCreditedVnd, $breakdown),
            'vip_sub_id' => $breakdown['vip_sub_id'] ?? null,
            'flash_id' => $breakdown['flash_id'] ?? null,
            'ticket_id' => $breakdown['ticket_id'] ?? null,
            'credit_month' => $breakdown['credit_month'] ?? now(self::TIMEZONE)->format('Y-m'),
        ];
    }

    private function priorForSourceCap(string $source, array $sourceTokens, int $alreadyCreditedVnd, array $breakdown): int
    {
        if (array_key_exists($source, $breakdown)) {
            return max(0, (int) $breakdown[$source]);
        }

        if (! in_array($source, $sourceTokens, true) || $alreadyCreditedVnd <= 0) {
            return 0;
        }

        // Single source: all credited boost belongs to it. Multi-source without a stored breakdown:
        // stay conservative and treat the full total as already consumed for this source's cap.
        return $alreadyCreditedVnd;
    }

    /**
     * Ensures a boost ticket's remaining budget reservation covers the total applied bonus.
     * When unused budget was refunded earlier (e.g. after a clawback restore), the needed
     * amount is re-consumed under the current promo budget caps before allowing the extra payout.
     */
    public function reserveTicketBudgetForAppliedAmount(
        UserBoostTicket $ticket,
        int $desiredTotalAppliedVnd,
        ?AppSetting $settings = null,
    ): int {
        $desired = max(0, $desiredTotalAppliedVnd);
        $reserved = max(0, (int) $ticket->budget_reserved_vnd);
        if ($reserved <= 0) {
            return $desired;
        }

        $refunded = max(0, (int) $ticket->budget_refunded_vnd);
        $available = max(0, $reserved - $refunded);
        if ($desired <= $available) {
            return $desired;
        }

        $needed = min($desired - $available, $refunded);
        if ($needed <= 0) {
            return min($desired, $available);
        }

        $cfg = $settings ?? AppSetting::current();
        if (! $this->budgetGuardService->consumePromoBudget($needed, $cfg)) {
            return min($desired, $available);
        }

        if ($ticket->source === UserBoostTicket::SOURCE_PROMO_CODE && $ticket->source_id !== null) {
            $promo = PromoCode::query()->whereKey((int) $ticket->source_id)->lockForUpdate()->first();
            if ($promo !== null) {
                $promo->budget_spent_vnd = max(0, (int) $promo->budget_spent_vnd) + $needed;
                $promo->save();
            }
        }

        $ticket->budget_refunded_vnd = max(0, $refunded - $needed);
        $ticket->save();
        $available += $needed;

        return min($desired, $available);
    }

    /**
     * Expires past-due boost tickets and refunds unused budget reservations:
     * - active tickets past expires_at -> expired and full unused reservation refunded
     * - used/expired/revoked tickets -> refund reserved - applied - already-refunded
     * Refunds update BudgetBucket daily/monthly spent_vnd and PromoCode.budget_spent_vnd.
     *
     * @return array{expired: int, refunded_tickets: int, refunded_vnd: int}
     */
    public function expireAndRefundBoostTickets(): array
    {
        $now = now();
        $expiredCount = 0;

        UserBoostTicket::query()
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->chunkById(200, function ($tickets) use ($now, &$expiredCount): void {
                foreach ($tickets as $ticket) {
                    $updated = UserBoostTicket::query()
                        ->whereKey($ticket->id)
                        ->where('status', UserBoostTicket::STATUS_ACTIVE)
                        ->update(['status' => UserBoostTicket::STATUS_EXPIRED, 'updated_at' => $now]);
                    if ($updated > 0) {
                        $expiredCount++;
                    }
                }
            });

        $candidateIds = UserBoostTicket::query()
            ->where('budget_reserved_vnd', '>', 0)
            ->whereColumn('budget_refunded_vnd', '<', 'budget_reserved_vnd')
            ->where(function ($query) use ($now): void {
                $query->whereIn('status', [
                    UserBoostTicket::STATUS_USED,
                    UserBoostTicket::STATUS_EXPIRED,
                    UserBoostTicket::STATUS_REVOKED,
                ])->orWhere(function ($active) use ($now): void {
                    $active->where('status', UserBoostTicket::STATUS_ACTIVE)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now);
                });
            })
            ->orderBy('id')
            ->pluck('id');

        $refundedTickets = 0;
        $refundedVnd = 0;

        foreach ($candidateIds as $ticketId) {
            $result = DB::transaction(function () use ($ticketId): int {
                /** @var UserBoostTicket|null $ticket */
                $ticket = UserBoostTicket::query()->whereKey($ticketId)->lockForUpdate()->first();
                if ($ticket === null) {
                    return 0;
                }

                $reserved = max(0, (int) $ticket->budget_reserved_vnd);
                $applied = max(0, (int) $ticket->applied_bonus_vnd);
                $refunded = max(0, (int) $ticket->budget_refunded_vnd);
                $refundable = max(0, min($reserved - $refunded, $reserved - $applied - $refunded));
                if ($refundable <= 0) {
                    return 0;
                }

                $this->budgetGuardService->refundPromoBudget(
                    $refundable,
                    $ticket->budget_day_key,
                    $ticket->budget_month_key,
                );

                if ($ticket->source === UserBoostTicket::SOURCE_PROMO_CODE && $ticket->source_id !== null) {
                    $promo = PromoCode::query()->whereKey((int) $ticket->source_id)->lockForUpdate()->first();
                    if ($promo !== null) {
                        $promo->budget_spent_vnd = max(0, (int) $promo->budget_spent_vnd - $refundable);
                        $promo->save();
                    }
                }

                $ticket->budget_refunded_vnd = $refunded + $refundable;
                $ticket->save();

                return $refundable;
            });

            if ($result > 0) {
                $refundedTickets++;
                $refundedVnd += $result;
            }
        }

        return [
            'expired' => $expiredCount,
            'refunded_tickets' => $refundedTickets,
            'refunded_vnd' => $refundedVnd,
        ];
    }

    private function wasVipActiveAt(VipSubscription $vip, CarbonInterface $at): bool
    {
        if (! in_array($vip->status, [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED], true)) {
            return false;
        }
        if ($vip->starts_at !== null && $vip->starts_at->gt($at)) {
            return false;
        }

        return $vip->ends_at === null || $vip->ends_at->gte($at);
    }

    private function wasFlashActiveAt(FlashCampaign $campaign, CarbonInterface $at): bool
    {
        if ($campaign->starts_at !== null && $campaign->starts_at->gt($at)) {
            return false;
        }

        return $campaign->ends_at === null || $campaign->ends_at->gte($at);
    }

    /**
     * Locates the best VIP subscription that was active at $referenceTime
     * (including rows that later transitioned to `expired` before delayed order settlement).
     */
    public function findEligibleVipSubscription(
        User $user,
        CarbonInterface $referenceTime,
        bool $forUpdate = false,
    ): ?VipSubscription {
        return VipSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [VipSubscription::STATUS_ACTIVE, VipSubscription::STATUS_EXPIRED])
            ->where(static function ($query) use ($referenceTime): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $referenceTime);
            })
            ->where(static function ($query) use ($referenceTime): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', $referenceTime);
            })
            ->orderByDesc('cashback_boost_percent_snapshot')
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->when($forUpdate, static fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * Locates the best matching FlashCampaign with remaining capacity for an order.
     * When $referenceTime is given (e.g. ordered_at), matches campaigns active at that timestamp.
     */
    public function findBestMatchingFlashCampaign(
        CashbackOrder $order,
        ?CarbonInterface $referenceTime = null,
    ): ?FlashCampaign {
        return $this->findFlashCampaignForOrderAt(
            $order,
            $referenceTime ?? $order->ordered_at ?? $order->created_at ?? now(),
            requireCapacity: true,
        );
    }

    /**
     * Matches a FlashCampaign active at $referenceTime for an order.
     * When $requireCapacity is false (e.g. clawback restoration), matches even exhausted campaigns.
     */
    public function findFlashCampaignForOrderAt(
        CashbackOrder $order,
        CarbonInterface $referenceTime,
        bool $requireCapacity = true,
        bool $forUpdate = false,
    ): ?FlashCampaign {
        $campaigns = FlashCampaign::query()
            ->when($requireCapacity, static fn ($query) => $query->where('is_active', true))
            ->when(! $requireCapacity, static fn ($query) => $query->where('claimed_count', '>', 0))
            ->where('starts_at', '<=', $referenceTime)
            ->where('ends_at', '>=', $referenceTime)
            ->orderByDesc('boost_percent')
            ->orderBy('ends_at')
            ->orderBy('id')
            ->when($forUpdate, static fn ($query) => $query->lockForUpdate())
            ->get();

        if ($campaigns->isEmpty()) {
            return null;
        }

        $orderAmountVnd = max(0, (int) $order->order_amount_vnd);
        $orderCategory = $this->resolveOrderCategory($order);

        foreach ($campaigns as $campaign) {
            if ($requireCapacity && ! $campaign->hasCapacity()) {
                continue;
            }

            if ($orderAmountVnd < max(0, (int) $campaign->min_order_amount_vnd)) {
                continue;
            }

            $targetCategory = trim((string) ($campaign->target_category ?? ''));
            if ($targetCategory !== '' && ! $this->categoryMatches($orderCategory, $targetCategory)) {
                continue;
            }

            return $campaign;
        }

        return null;
    }

    private function findEligibleBoostTicket(
        User $user,
        CashbackOrder $order,
        ?CarbonInterface $referenceTime = null,
    ): ?UserBoostTicket {
        $at = $referenceTime ?? $order->ordered_at ?? $order->created_at ?? now();

        if ($order->exists) {
            $reserved = UserBoostTicket::query()
                ->where('user_id', $user->id)
                ->where('used_on_order_id', $order->id)
                ->where('status', UserBoostTicket::STATUS_ACTIVE)
                ->where(static function ($query) use ($at): void {
                    $query->whereNull('created_at')->orWhere('created_at', '<=', $at);
                })
                ->where(static function ($query) use ($at): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>=', $at);
                })
                ->first();

            if ($reserved !== null) {
                return $reserved;
            }
        }

        return UserBoostTicket::query()
            ->where('user_id', $user->id)
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->whereNull('used_on_order_id')
            ->where(static function ($query) use ($at): void {
                $query->whereNull('created_at')->orWhere('created_at', '<=', $at);
            })
            ->where(static function ($query) use ($at): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', $at);
            })
            ->orderByDesc('boost_percent')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->first();
    }

    private function computeFlashEffectiveCap(FlashCampaign $campaign): ?int
    {
        $perOrderCap = (int) $campaign->max_bonus_per_order_vnd;
        $remainingBudget = $campaign->remainingBudgetVnd();

        $caps = [];
        if ($perOrderCap > 0) {
            $caps[] = $perOrderCap;
        }
        if ($remainingBudget !== null) {
            $caps[] = max(0, $remainingBudget);
        }

        return $caps !== [] ? min($caps) : null;
    }

    private function resolveOrderCategory(CashbackOrder $order): string
    {
        if ($order->converted_link_id !== null) {
            $order->loadMissing('convertedLink:id,category_name');
            $linkCategory = trim((string) ($order->convertedLink?->category_name ?? ''));
            if ($linkCategory !== '') {
                return $linkCategory;
            }
        }

        $raw = is_array($order->raw_row_json) ? $order->raw_row_json : [];
        foreach (['category_name', 'category', 'global_category', 'item_category'] as $key) {
            $value = trim((string) ($raw[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function categoryMatches(string $orderCategory, string $targetCategory): bool
    {
        $orderNorm = mb_strtolower(trim($orderCategory));
        $targetNorm = mb_strtolower(trim($targetCategory));

        if ($orderNorm === '' || $targetNorm === '') {
            return false;
        }

        return $orderNorm === $targetNorm || str_contains($orderNorm, $targetNorm);
    }
}

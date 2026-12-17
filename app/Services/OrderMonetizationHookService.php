<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class OrderMonetizationHookService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public function __construct(
        private readonly PromoFlashService $promoFlashService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Coordinates post-sync boost evaluation, margin guardrail tagging, referral commission sync,
     * and unlock/clawback/cancel lifecycle hooks without altering base cashback_orders.cashback_amount_vnd.
     */
    public function onOrderSynced(CashbackOrder $order, string $previousPayoutStatus): void
    {
        if ($order->user_id === null) {
            return;
        }

        $user = User::query()->find($order->user_id);
        if ($user === null) {
            return;
        }

        $currentStatus = (string) $order->payout_status;

        if ($currentStatus === CashbackOrder::PAYOUT_CANCELLED) {
            $this->zeroPendingBoostAndReleaseTicket($order);
            $this->onOrderCancelled($order);

            return;
        }

        if ($currentStatus === CashbackOrder::PAYOUT_CLAWBACK) {
            $this->onOrderClawedBack($order);

            return;
        }

        if ($currentStatus === CashbackOrder::PAYOUT_UNLOCKED) {
            if ($previousPayoutStatus !== CashbackOrder::PAYOUT_UNLOCKED) {
                $alreadyCredited = $this->hasCreditedOrderBoost($order);

                if (! $alreadyCredited) {
                    $boost = $this->promoFlashService->resolveOrderBoost(
                        $user,
                        $order,
                        (int) $order->net_commission_vnd,
                    );

                    $this->persistOrderBoostSnapshot($order, $boost);
                    $this->reserveOrderTicket($order, $boost['ticket_id']);
                    $this->syncReferralOrderCommission($order, $boost['guardrail']);
                    $this->unlockOrderWithContext($order, $boost);

                    return;
                }
            }

            if ($previousPayoutStatus !== CashbackOrder::PAYOUT_UNLOCKED) {
                $this->notifyReferralUnlocked($order);
            }

            return;
        }

        // Order is still pending or ready (not yet unlocked/cancelled/clawback).
        $boost = $this->promoFlashService->resolveOrderBoost(
            $user,
            $order,
            (int) $order->net_commission_vnd,
        );

        $this->persistOrderBoostSnapshot($order, $boost);
        $this->reserveOrderTicket($order, $boost['ticket_id']);
        $this->syncReferralOrderCommission($order, $boost['guardrail']);
    }

    /**
     * Credits the order's buyer boost ONCE (strictly idempotent via WalletTransaction check inside lockForUpdate),
     * consumes matched boost ticket / VIP monthly cap / Flash campaign budget, and triggers Referral unlock.
     */
    public function onOrderUnlocked(CashbackOrder $order): void
    {
        $this->unlockOrderWithContext($order, null);
    }

    /**
     * Reverses any previously credited buyer boost ONCE (strictly idempotent via WalletTransaction check)
     * and triggers Referral clawback reversal.
     */
    public function onOrderClawedBack(CashbackOrder $order): void
    {
        if ($order->user_id === null) {
            return;
        }

        $lockedOrder = DB::transaction(function () use ($order): ?CashbackOrder {
            /** @var CashbackOrder|null $locked */
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null || $locked->user_id === null) {
                return null;
            }

            /** @var User|null $lockedUser */
            $lockedUser = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
            if ($lockedUser === null) {
                return $locked;
            }

            $alreadyReversed = WalletTransaction::query()
                ->where('user_id', $lockedUser->id)
                ->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)
                ->where('reference_type', $locked->getMorphClass())
                ->where('reference_id', $locked->id)
                ->exists();

            if (! $alreadyReversed) {
                $creditedVnd = (int) WalletTransaction::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
                    ->where('reference_type', $locked->getMorphClass())
                    ->where('reference_id', $locked->id)
                    ->sum('amount_vnd');

                if ($creditedVnd > 0) {
                    $this->walletService->reversePromoBonus(
                        user: $lockedUser,
                        amountVnd: $creditedVnd,
                        reference: $locked,
                        note: "Thu hồi thưởng tăng hoàn tiền đơn #{$locked->order_id} (clawback)",
                    );
                }
            }

            if ((int) $locked->boost_amount_vnd !== 0) {
                $locked->forceFill([
                    'boost_amount_vnd' => 0,
                ])->save();
            }

            return $locked;
        });

        if ($lockedOrder !== null && class_exists(ReferralService::class)) {
            app(ReferralService::class)->onOrderClawedBack($lockedOrder);
        }
    }

    /**
     * Handles cancelled orders by releasing any reserved boost ticket and reversing any pending referral commission.
     */
    public function onOrderCancelled(CashbackOrder $order): void
    {
        if ($order->user_id === null) {
            return;
        }

        $this->zeroPendingBoostAndReleaseTicket($order);
        $this->syncReferralOrderCommission($order, null);
    }

    /**
     * @param  array{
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
     * }|null  $preResolvedBoost
     */
    private function unlockOrderWithContext(CashbackOrder $order, ?array $preResolvedBoost): void
    {
        if ($order->user_id === null) {
            return;
        }

        $lockedOrder = DB::transaction(function () use ($order, $preResolvedBoost): ?CashbackOrder {
            /** @var CashbackOrder|null $locked */
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null || $locked->user_id === null) {
                return null;
            }

            /** @var User|null $lockedUser */
            $lockedUser = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
            if ($lockedUser === null) {
                return $locked;
            }

            if ($this->hasCreditedOrderBoost($locked)) {
                return $locked;
            }

            $snapshottedBoostVnd = $preResolvedBoost !== null
                ? max(0, (int) $preResolvedBoost['boost_amount_vnd'])
                : max(0, (int) $locked->boost_amount_vnd);

            if ($snapshottedBoostVnd <= 0) {
                return $locked;
            }

            $sourceTokens = $this->parseSourceTokens($preResolvedBoost['boost_source'] ?? $locked->boost_source);
            $netCommissionVnd = max(0, (int) $locked->net_commission_vnd);
            $currentMonth = now(self::TIMEZONE)->format('Y-m');

            if ($sourceTokens === []) {
                $this->walletService->creditPromoBonus(
                    user: $lockedUser,
                    amountVnd: $snapshottedBoostVnd,
                    reference: $locked,
                    note: "Thưởng tăng hoàn tiền đơn #{$locked->order_id}",
                );

                return $locked;
            }

            // Lock all participating boost sources BEFORE crediting to enforce live caps,
            // remaining Flash slots/budgets, and ticket availability under concurrent unlocks.
            $remainingOrderCap = $snapshottedBoostVnd;

            // 1) VIP monthly boost cap (with Asia/Ho_Chi_Minh Y-m rollover)
            $vipSub = null;
            $payableVipVnd = 0;
            $vipSubId = isset($preResolvedBoost['vip_sub_id']) ? (int) $preResolvedBoost['vip_sub_id'] : null;
            if ($vipSubId !== null || in_array('vip', $sourceTokens, true)) {
                $candidateVip = $vipSubId !== null
                    ? VipSubscription::query()->whereKey($vipSubId)->lockForUpdate()->first()
                    : $lockedUser->activeVipSubscription()->lockForUpdate()->first();

                if ($candidateVip !== null && $candidateVip->isCurrentlyActive()) {
                    $vipSub = $candidateVip;
                    $vipUsedThisMonth = $vipSub->boost_month_key === $currentMonth
                        ? max(0, (int) $vipSub->boost_used_this_month_vnd)
                        : 0;
                    $vipRemainingCap = max(0, (int) $vipSub->monthly_boost_cap_vnd_snapshot - $vipUsedThisMonth);

                    if ($vipRemainingCap > 0 && $remainingOrderCap > 0) {
                        if ($preResolvedBoost !== null) {
                            $requestedVipVnd = max(0, (int) ($preResolvedBoost['vip_boost_vnd'] ?? 0));
                        } elseif ($sourceTokens === ['vip']) {
                            $requestedVipVnd = $remainingOrderCap;
                        } else {
                            $vipPct = max(0, (int) $vipSub->cashback_boost_percent_snapshot);
                            $vipRaw = ($netCommissionVnd > 0 && $vipPct > 0)
                                ? intdiv($netCommissionVnd * $vipPct, 100)
                                : 0;
                            $requestedVipVnd = min($vipRaw, $remainingOrderCap);
                        }

                        $payableVipVnd = min($requestedVipVnd, $vipRemainingCap, $remainingOrderCap);
                        $remainingOrderCap -= $payableVipVnd;
                    }
                }
            }

            // 2) Flash campaign slots (max_claims) & remaining budget (budget_cap_vnd - budget_spent_vnd)
            $campaign = null;
            $payableFlashVnd = 0;
            $flashId = isset($preResolvedBoost['flash_id']) ? (int) $preResolvedBoost['flash_id'] : null;
            if ($flashId !== null || in_array('flash', $sourceTokens, true)) {
                if ($flashId !== null) {
                    $campaign = FlashCampaign::query()->whereKey($flashId)->lockForUpdate()->first();
                } else {
                    $matched = $this->promoFlashService->findBestMatchingFlashCampaign($locked)
                        ?? $this->promoFlashService->findBestMatchingFlashCampaign(
                            $locked,
                            $locked->ordered_at ?? $locked->created_at,
                        );

                    if ($matched !== null) {
                        $campaign = FlashCampaign::query()->whereKey($matched->id)->lockForUpdate()->first();
                    }
                }

                if ($campaign !== null && $campaign->is_active && $remainingOrderCap > 0) {
                    $hasSlot = $campaign->max_claims === null
                        || (int) $campaign->claimed_count < (int) $campaign->max_claims;
                    $remainingBudget = $campaign->budget_cap_vnd !== null
                        ? max(0, (int) $campaign->budget_cap_vnd - (int) $campaign->budget_spent_vnd)
                        : null;
                    $perOrderCap = (int) $campaign->max_bonus_per_order_vnd > 0
                        ? (int) $campaign->max_bonus_per_order_vnd
                        : null;

                    if ($hasSlot && ($remainingBudget === null || $remainingBudget > 0)) {
                        if ($preResolvedBoost !== null) {
                            $requestedFlashVnd = max(0, (int) ($preResolvedBoost['flash_boost_vnd'] ?? 0));
                        } elseif ($sourceTokens === ['flash']) {
                            $requestedFlashVnd = $remainingOrderCap;
                        } else {
                            $flashPct = max(0, (int) $campaign->boost_percent);
                            $flashRaw = ($netCommissionVnd > 0 && $flashPct > 0)
                                ? intdiv($netCommissionVnd * $flashPct, 100)
                                : 0;
                            $requestedFlashVnd = min($flashRaw, $remainingOrderCap);
                        }

                        $payableFlashVnd = min($requestedFlashVnd, $remainingOrderCap);
                        if ($perOrderCap !== null) {
                            $payableFlashVnd = min($payableFlashVnd, $perOrderCap);
                        }
                        if ($remainingBudget !== null) {
                            $payableFlashVnd = min($payableFlashVnd, $remainingBudget);
                        }
                        $payableFlashVnd = max(0, $payableFlashVnd);
                        $remainingOrderCap -= $payableFlashVnd;
                    }
                }
            }

            // 3) Active usable UserBoostTicket
            $ticket = null;
            $payableTicketVnd = 0;
            $ticketId = isset($preResolvedBoost['ticket_id']) ? (int) $preResolvedBoost['ticket_id'] : null;
            $hasTicketSource = $ticketId !== null || in_array('ticket', $sourceTokens, true);
            if ($hasTicketSource) {
                $ticket = $this->lockEligibleUserBoostTicket($lockedUser, $locked, $ticketId);

                if ($ticket !== null && $remainingOrderCap > 0) {
                    if ($preResolvedBoost !== null) {
                        $requestedTicketVnd = max(0, (int) ($preResolvedBoost['ticket_boost_vnd'] ?? 0));
                    } elseif ($sourceTokens === ['ticket']) {
                        $requestedTicketVnd = $remainingOrderCap;
                    } else {
                        $ticketPct = max(0, (int) $ticket->boost_percent);
                        $ticketRaw = ($netCommissionVnd > 0 && $ticketPct > 0)
                            ? intdiv($netCommissionVnd * $ticketPct, 100)
                            : 0;
                        $requestedTicketVnd = min($ticketRaw, $remainingOrderCap);
                    }

                    $payableTicketVnd = min($requestedTicketVnd, $remainingOrderCap);
                    if ((int) $ticket->max_bonus_vnd > 0) {
                        $payableTicketVnd = min($payableTicketVnd, (int) $ticket->max_bonus_vnd);
                    }
                    $payableTicketVnd = max(0, $payableTicketVnd);
                    $remainingOrderCap -= $payableTicketVnd;
                }
            }

            $finalBoostVnd = $payableVipVnd + $payableFlashVnd + $payableTicketVnd;
            $finalSources = [];
            if ($payableVipVnd > 0) {
                $finalSources[] = 'vip';
            }
            if ($payableFlashVnd > 0) {
                $finalSources[] = 'flash';
            }
            if ($payableTicketVnd > 0) {
                $finalSources[] = 'ticket';
            }
            $finalBoostSource = $finalSources !== [] ? implode('+', $finalSources) : null;
            $wasClamped = $finalBoostVnd < $snapshottedBoostVnd;

            if (
                (int) $locked->boost_amount_vnd !== $finalBoostVnd
                || $locked->boost_source !== $finalBoostSource
                || ($wasClamped && ! (bool) $locked->margin_guardrail_applied)
            ) {
                $locked->forceFill([
                    'boost_amount_vnd' => $finalBoostVnd,
                    'boost_source' => $finalBoostSource,
                    'margin_guardrail_applied' => $wasClamped ? true : (bool) $locked->margin_guardrail_applied,
                ])->save();
            }

            if ($finalBoostVnd > 0) {
                $this->walletService->creditPromoBonus(
                    user: $lockedUser,
                    amountVnd: $finalBoostVnd,
                    reference: $locked,
                    note: "Thưởng tăng hoàn tiền đơn #{$locked->order_id}",
                );

                if ($vipSub !== null && $payableVipVnd > 0) {
                    if ($vipSub->boost_month_key !== $currentMonth) {
                        $vipSub->boost_month_key = $currentMonth;
                        $vipSub->boost_used_this_month_vnd = 0;
                    }

                    $vipSub->boost_used_this_month_vnd = (int) $vipSub->boost_used_this_month_vnd + $payableVipVnd;
                    $vipSub->save();
                }

                if ($campaign !== null && $payableFlashVnd > 0) {
                    $campaign->claimed_count = (int) $campaign->claimed_count + 1;
                    $campaign->budget_spent_vnd = (int) $campaign->budget_spent_vnd + $payableFlashVnd;
                    $campaign->save();
                }

                if ($ticket !== null && $payableTicketVnd > 0) {
                    $ticket->status = UserBoostTicket::STATUS_USED;
                    $ticket->used_on_order_id = $locked->id;
                    $ticket->used_at = now();
                    $ticket->save();
                }
            }

            if ($payableTicketVnd <= 0) {
                UserBoostTicket::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('used_on_order_id', $locked->id)
                    ->where('status', UserBoostTicket::STATUS_ACTIVE)
                    ->update(['used_on_order_id' => null]);
            }

            return $locked;
        });

        if ($lockedOrder !== null) {
            $this->notifyReferralUnlocked($lockedOrder);
        }
    }

    /**
     * @param  array{boost_amount_vnd: int, boost_source: ?string, margin_guardrail_applied: bool}  $boost
     */
    private function persistOrderBoostSnapshot(CashbackOrder $order, array $boost): void
    {
        $nextAmount = max(0, (int) $boost['boost_amount_vnd']);
        $nextSource = $boost['boost_source'];
        $nextGuardrail = (bool) $boost['margin_guardrail_applied'];

        if (
            (int) $order->boost_amount_vnd === $nextAmount
            && $order->boost_source === $nextSource
            && (bool) $order->margin_guardrail_applied === $nextGuardrail
        ) {
            return;
        }

        $order->forceFill([
            'boost_amount_vnd' => $nextAmount,
            'boost_source' => $nextSource,
            'margin_guardrail_applied' => $nextGuardrail,
        ])->save();
    }

    private function reserveOrderTicket(CashbackOrder $order, ?int $ticketId): void
    {
        if (! $order->exists || $order->user_id === null) {
            return;
        }

        UserBoostTicket::query()
            ->where('user_id', $order->user_id)
            ->where('used_on_order_id', $order->id)
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->when($ticketId !== null, static fn ($q) => $q->where('id', '!=', $ticketId))
            ->update(['used_on_order_id' => null]);

        if ($ticketId === null) {
            return;
        }

        UserBoostTicket::query()
            ->whereKey($ticketId)
            ->where('user_id', $order->user_id)
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->where(static function ($query) use ($order): void {
                $query->whereNull('used_on_order_id')
                    ->orWhere('used_on_order_id', $order->id);
            })
            ->update(['used_on_order_id' => $order->id]);
    }

    private function zeroPendingBoostAndReleaseTicket(CashbackOrder $order): void
    {
        DB::transaction(function () use ($order): void {
            /** @var CashbackOrder|null $locked */
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            if (
                (int) $locked->boost_amount_vnd !== 0
                || $locked->boost_source !== null
                || (bool) $locked->margin_guardrail_applied !== false
            ) {
                $locked->forceFill([
                    'boost_amount_vnd' => 0,
                    'boost_source' => null,
                    'margin_guardrail_applied' => false,
                ])->save();
            }

            if ($locked->user_id !== null) {
                UserBoostTicket::query()
                    ->where('user_id', $locked->user_id)
                    ->where('used_on_order_id', $locked->id)
                    ->where('status', UserBoostTicket::STATUS_ACTIVE)
                    ->update(['used_on_order_id' => null]);
            }
        });
    }

    private function lockEligibleUserBoostTicket(
        User $lockedUser,
        CashbackOrder $lockedOrder,
        ?int $ticketId,
    ): ?UserBoostTicket {
        if ($ticketId !== null) {
            $candidate = UserBoostTicket::query()
                ->whereKey($ticketId)
                ->where('user_id', $lockedUser->id)
                ->where('status', UserBoostTicket::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if (
                $candidate !== null
                && (
                    (int) ($candidate->used_on_order_id ?? 0) === (int) $lockedOrder->id
                    || ($candidate->used_on_order_id === null && $candidate->isUsable())
                )
            ) {
                return $candidate;
            }
        }

        $reserved = UserBoostTicket::query()
            ->where('user_id', $lockedUser->id)
            ->where('used_on_order_id', $lockedOrder->id)
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->lockForUpdate()
            ->first();

        if ($reserved !== null) {
            return $reserved;
        }

        return UserBoostTicket::query()
            ->where('user_id', $lockedUser->id)
            ->usable()
            ->whereNull('used_on_order_id')
            ->orderByDesc('boost_percent')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function hasCreditedOrderBoost(CashbackOrder $order): bool
    {
        if ($order->user_id === null) {
            return false;
        }

        return WalletTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->id)
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function parseSourceTokens(?string $boostSource): array
    {
        $raw = strtolower(trim((string) ($boostSource ?? '')));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(explode('+', $raw), static fn (string $token): bool => $token !== ''));
    }

    /**
     * @param  array<string, mixed>|null  $guardrailResult
     */
    private function syncReferralOrderCommission(CashbackOrder $order, ?array $guardrailResult): void
    {
        if (class_exists(ReferralService::class)) {
            app(ReferralService::class)->syncOrderCommission($order, $guardrailResult);
        }
    }

    private function notifyReferralUnlocked(CashbackOrder $order): void
    {
        if (class_exists(ReferralService::class)) {
            app(ReferralService::class)->onOrderUnlocked($order);
        }
    }
}

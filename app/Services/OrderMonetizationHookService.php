<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\FlashCampaign;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use Carbon\CarbonInterface;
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
            $alreadyCredited = $this->hasCreditedOrderBoost($order);
            $processed = $order->monetization_processed_at !== null;

            if (! $alreadyCredited && ! $processed) {
                // First evaluation or recovery after a crashed/uncommitted hook: credit boost + referral once.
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

            if ($previousPayoutStatus === CashbackOrder::PAYOUT_UNLOCKED || ! $processed) {
                // Healing path: an already-unlocked order must still recover missing referral commission
                // and pay/correct any boost delta when Shopee reports a different net commission.
                $this->healUnlockedOrderDelta($order, $user);
            }

            $this->syncReferralOrderCommission($order, null);
            $this->notifyReferralUnlocked($order);

            return;
        }

        // Previously unlocked order moved back to ready/pending after a net-commission increase:
        // credit only the boost/commission delta instead of re-evaluating the full order.
        if ($this->hasCreditedOrderBoost($order)) {
            $this->healUnlockedOrderDelta($order, $user);
            $this->syncReferralOrderCommission($order, null);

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
     * Applies a signed boost delta when an already-unlocked order's net commission changes:
     * - increase: pays the incremental boost within remaining per-source and per-order caps;
     * - decrease: claws back boost proportionally without needing a full order clawback.
     * All reads/writes happen inside one locked transaction and persist the new net baseline.
     */
    private function healUnlockedOrderDelta(CashbackOrder $order, User $user): void
    {
        DB::transaction(function () use ($order): void {
            /** @var CashbackOrder|null $locked */
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null || $locked->user_id === null) {
                return;
            }

            /** @var User|null $lockedUser */
            $lockedUser = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
            if ($lockedUser === null) {
                return;
            }

            $currentNet = max(0, (int) $locked->net_commission_vnd);
            $baseline = $locked->monetization_net_baseline_vnd;
            if ($baseline === null) {
                $baseline = $this->resolvePreviousNetCommissionVnd($locked);
            }
            $baseline = max(0, (int) $baseline);

            $creditedPrior = $this->sumCreditedOrderBoost($locked);
            $breakdown = $this->parseBreakdown($locked);

            if (($breakdown['vip'] + $breakdown['flash'] + $breakdown['ticket']) <= 0 && $creditedPrior > 0) {
                $legacy = $this->promoFlashService->priorBreakdownForOrder($locked, $creditedPrior);
                $breakdown = array_merge($breakdown, [
                    'vip' => $legacy['vip'],
                    'flash' => $legacy['flash'],
                    'ticket' => $legacy['ticket'],
                    'vip_sub_id' => $legacy['vip_sub_id'],
                    'flash_id' => $legacy['flash_id'],
                    'ticket_id' => $legacy['ticket_id'],
                    'credit_month' => $legacy['credit_month'],
                ]);
            }

            if ($currentNet === $baseline) {
                $this->persistMonetizationMarker($locked, $baseline, $creditedPrior, $breakdown);

                return;
            }

            if ($creditedPrior <= 0) {
                // No boost was ever credited for this order (e.g. cap exhausted at unlock).
                // Never retroactively evaluate a new boost source; only advance the baseline.
                $locked->forceFill([
                    'monetization_net_baseline_vnd' => $currentNet,
                    'monetization_processed_at' => $locked->monetization_processed_at ?? now(),
                ])->save();

                return;
            }

            if ($currentNet > $baseline) {
                $this->applyBoostIncreaseLocked($locked, $lockedUser, $currentNet, $baseline, $creditedPrior, $breakdown);

                return;
            }

            $this->applyBoostDecreaseLocked($locked, $lockedUser, $currentNet, $baseline, $creditedPrior, $breakdown);
        });
    }

    private function applyBoostIncreaseLocked(
        CashbackOrder $locked,
        User $lockedUser,
        int $currentNet,
        int $baseline,
        int $creditedPrior,
        array $breakdown,
    ): void {
        $deltaNet = $currentNet - $baseline;
        $delta = $this->promoFlashService->resolveUnlockedOrderBoostDelta(
            $lockedUser,
            $locked,
            $deltaNet,
            $creditedPrior,
            $breakdown,
        );

        $vipDelta = max(0, (int) ($delta['vip_boost_vnd'] ?? 0));
        $flashDelta = max(0, (int) ($delta['flash_boost_vnd'] ?? 0));
        $ticketDelta = max(0, (int) ($delta['ticket_boost_vnd'] ?? 0));

        $ticketModel = null;
        if ($ticketDelta > 0 && isset($delta['ticket_id'])) {
            /** @var UserBoostTicket|null $ticketModel */
            $ticketModel = UserBoostTicket::query()->whereKey((int) $delta['ticket_id'])->lockForUpdate()->first();
            if ($ticketModel === null) {
                $ticketDelta = 0;
            } else {
                $priorApplied = max((int) $breakdown['ticket'], (int) $ticketModel->applied_bonus_vnd);
                $allowedTotal = $this->promoFlashService->reserveTicketBudgetForAppliedAmount(
                    $ticketModel,
                    $priorApplied + $ticketDelta,
                );
                $ticketDelta = max(0, min($ticketDelta, $allowedTotal - $priorApplied));
            }
        }

        $deltaBoostVnd = $vipDelta + $flashDelta + $ticketDelta;
        if ($deltaBoostVnd <= 0) {
            $this->persistMonetizationMarker($locked, $currentNet, $creditedPrior, $breakdown);

            return;
        }

        $newTotalBoostVnd = max(0, (int) $locked->boost_amount_vnd) + $deltaBoostVnd;
        $breakdown['vip'] += $vipDelta;
        $breakdown['flash'] += $flashDelta;
        $breakdown['ticket'] += $ticketDelta;
        if ($vipDelta > 0 && isset($delta['vip_sub_id'])) {
            $breakdown['vip_sub_id'] = (int) $delta['vip_sub_id'];
        }
        if ($flashDelta > 0 && isset($delta['flash_id'])) {
            $breakdown['flash_id'] = (int) $delta['flash_id'];
        }
        if ($ticketDelta > 0 && isset($delta['ticket_id'])) {
            $breakdown['ticket_id'] = (int) $delta['ticket_id'];
        }
        $breakdown['credit_month'] = $breakdown['credit_month'] ?: now(self::TIMEZONE)->format('Y-m');

        $oldTokens = $this->parseSourceTokens($locked->boost_source);
        $newTokens = [];
        foreach (['vip', 'flash', 'ticket'] as $token) {
            if ($breakdown[$token] > 0 || in_array($token, $oldTokens, true)) {
                $newTokens[] = $token;
            }
        }

        $this->walletService->creditPromoBonus(
            user: $lockedUser,
            amountVnd: $deltaBoostVnd,
            reference: $locked,
            note: "Cộng bù thưởng tăng hoàn tiền do đơn #{$locked->order_id} tăng giá trị",
        );

        CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
            'source' => CashbackOrderEvent::SOURCE_BOOST,
            'from_shopee_status' => $locked->shopee_status,
            'to_shopee_status' => $locked->shopee_status,
            'from_item_status' => $locked->shopee_item_status,
            'to_item_status' => $locked->shopee_item_status,
            'from_payout_status' => $locked->payout_status,
            'to_payout_status' => $locked->payout_status,
            'boost_amount_vnd' => $newTotalBoostVnd,
            'note' => 'Cộng bù thưởng tăng hoàn tiền +'.number_format($deltaBoostVnd, 0, ',', '.').'đ do giá trị đơn tăng',
        ]);

        $locked->forceFill([
            'boost_amount_vnd' => $newTotalBoostVnd,
            'boost_source' => $newTokens !== [] ? implode('+', $newTokens) : $locked->boost_source,
            'boost_breakdown_json' => $this->normalizeBreakdownForSave($breakdown),
            'margin_guardrail_applied' => (bool) $locked->margin_guardrail_applied || (bool) ($delta['margin_guardrail_applied'] ?? false),
            'monetization_processed_at' => $locked->monetization_processed_at ?? now(),
            'monetization_net_baseline_vnd' => $currentNet,
        ])->save();

        $currentMonth = now(self::TIMEZONE)->format('Y-m');
        if ($vipDelta > 0 && ! empty($breakdown['vip_sub_id'])) {
            /** @var VipSubscription|null $vipSub */
            $vipSub = VipSubscription::query()->whereKey((int) $breakdown['vip_sub_id'])->lockForUpdate()->first();
            if ($vipSub !== null) {
                $ownUsed = $vipSub->boost_month_key === $currentMonth
                    ? max(0, (int) $vipSub->boost_used_this_month_vnd)
                    : 0;
                $vipSub->boost_month_key = $currentMonth;
                $vipSub->boost_used_this_month_vnd = $ownUsed + $vipDelta;
                $vipSub->save();
                $breakdown['credit_month'] = $currentMonth;
            }
        }

        if ($flashDelta > 0 && ! empty($breakdown['flash_id'])) {
            /** @var FlashCampaign|null $campaign */
            $campaign = FlashCampaign::query()->whereKey((int) $breakdown['flash_id'])->lockForUpdate()->first();
            if ($campaign !== null) {
                $campaign->budget_spent_vnd = (int) $campaign->budget_spent_vnd + $flashDelta;
                if (! in_array('flash', $oldTokens, true)) {
                    $campaign->claimed_count = (int) $campaign->claimed_count + 1;
                }
                $campaign->save();
                $this->promoFlashService->clearFlashCache();
            }
        }

        if ($ticketDelta > 0 && $ticketModel !== null) {
            $ticketModel->applied_bonus_vnd = max((int) $ticketModel->applied_bonus_vnd, (int) $breakdown['ticket']);
            if ($ticketModel->status === UserBoostTicket::STATUS_ACTIVE) {
                $ticketModel->status = UserBoostTicket::STATUS_USED;
                $ticketModel->used_on_order_id = $locked->id;
                $ticketModel->used_at = now();
            }
            $ticketModel->save();
        }

        // Persist possibly updated credit_month / ids after VIP/Flash updates.
        $normalizedBreakdown = $this->normalizeBreakdownForSave($breakdown);
        if ($locked->boost_breakdown_json !== $normalizedBreakdown) {
            $locked->forceFill(['boost_breakdown_json' => $normalizedBreakdown])->save();
        }
    }

    private function applyBoostDecreaseLocked(
        CashbackOrder $locked,
        User $lockedUser,
        int $currentNet,
        int $baseline,
        int $creditedPrior,
        array $breakdown,
    ): void {
        if ($baseline <= 0) {
            $locked->forceFill(['monetization_net_baseline_vnd' => $currentNet])->save();

            return;
        }

        $targets = ['vip' => 0, 'flash' => 0, 'ticket' => 0];
        $reductions = ['vip' => 0, 'flash' => 0, 'ticket' => 0];
        foreach (['vip', 'flash', 'ticket'] as $source) {
            $prior = max(0, (int) $breakdown[$source]);
            $target = $prior > 0 ? intdiv($prior * $currentNet, $baseline) : 0;
            $targets[$source] = $target;
            $reductions[$source] = max(0, $prior - $target);
        }

        $totalReduction = min($creditedPrior, $reductions['vip'] + $reductions['flash'] + $reductions['ticket']);
        if ($totalReduction <= 0) {
            $locked->forceFill([
                'monetization_net_baseline_vnd' => $currentNet,
                'monetization_processed_at' => $locked->monetization_processed_at ?? now(),
            ])->save();

            return;
        }

        $newTotalBoostVnd = max(0, (int) $locked->boost_amount_vnd - $totalReduction);
        if (($targets['vip'] + $targets['flash'] + $targets['ticket']) <= 0) {
            $newTotalBoostVnd = 0;
        }

        $this->walletService->reversePromoBonus(
            user: $lockedUser,
            amountVnd: $totalReduction,
            reference: $locked,
            note: "Thu hồi bớt thưởng tăng hoàn tiền đơn #{$locked->order_id} do giá trị đơn giảm",
        );

        CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
            'source' => CashbackOrderEvent::SOURCE_BOOST,
            'from_shopee_status' => $locked->shopee_status,
            'to_shopee_status' => $locked->shopee_status,
            'from_item_status' => $locked->shopee_item_status,
            'to_item_status' => $locked->shopee_item_status,
            'from_payout_status' => $locked->payout_status,
            'to_payout_status' => $locked->payout_status,
            'boost_amount_vnd' => $newTotalBoostVnd,
            'note' => 'Điều chỉnh giảm thưởng tăng hoàn tiền -'.number_format($totalReduction, 0, ',', '.').'đ do giá trị đơn giảm',
        ]);

        if ($reductions['vip'] > 0 && ! empty($breakdown['vip_sub_id'])) {
            /** @var VipSubscription|null $vipSub */
            $vipSub = VipSubscription::query()->whereKey((int) $breakdown['vip_sub_id'])->lockForUpdate()->first();
            if (
                $vipSub !== null
                && $vipSub->boost_month_key === $breakdown['credit_month']
                && (int) $vipSub->boost_used_this_month_vnd > 0
            ) {
                $vipSub->boost_used_this_month_vnd = max(0, (int) $vipSub->boost_used_this_month_vnd - $reductions['vip']);
                $vipSub->save();
            }
        }

        if ($reductions['flash'] > 0 && ! empty($breakdown['flash_id'])) {
            /** @var FlashCampaign|null $campaign */
            $campaign = FlashCampaign::query()->whereKey((int) $breakdown['flash_id'])->lockForUpdate()->first();
            if ($campaign !== null) {
                $campaign->budget_spent_vnd = max(0, (int) $campaign->budget_spent_vnd - $reductions['flash']);
                if ($targets['flash'] <= 0 && (int) $campaign->claimed_count > 0) {
                    $campaign->claimed_count = max(0, (int) $campaign->claimed_count - 1);
                }
                $campaign->save();
                $this->promoFlashService->clearFlashCache();
            }
        }

        if ($reductions['ticket'] > 0 && ! empty($breakdown['ticket_id'])) {
            /** @var UserBoostTicket|null $ticket */
            $ticket = UserBoostTicket::query()->whereKey((int) $breakdown['ticket_id'])->lockForUpdate()->first();
            if ($ticket !== null) {
                $ticket->applied_bonus_vnd = max(0, (int) $ticket->applied_bonus_vnd - $reductions['ticket']);
                $ticket->save();
            }
        }

        $breakdown['vip'] = $targets['vip'];
        $breakdown['flash'] = $targets['flash'];
        $breakdown['ticket'] = $targets['ticket'];
        $sources = [];
        foreach (['vip', 'flash', 'ticket'] as $token) {
            if ($targets[$token] > 0) {
                $sources[] = $token;
            }
        }

        if ($newTotalBoostVnd <= 0 || $sources === []) {
            // Boost fully clawed back: clear monetization markers so a later valid
            // re-unlock/report can evaluate the order cleanly from scratch.
            $locked->forceFill([
                'boost_amount_vnd' => 0,
                'boost_source' => null,
                'boost_breakdown_json' => null,
                'monetization_processed_at' => null,
                'monetization_net_baseline_vnd' => null,
            ])->save();

            return;
        }

        $locked->forceFill([
            'boost_amount_vnd' => $newTotalBoostVnd,
            'boost_source' => implode('+', $sources),
            'boost_breakdown_json' => $this->normalizeBreakdownForSave($breakdown),
            'monetization_processed_at' => $locked->monetization_processed_at ?? now(),
            'monetization_net_baseline_vnd' => $currentNet,
        ])->save();
    }

    private function persistMonetizationMarker(
        CashbackOrder $locked,
        int $baselineNetVnd,
        int $creditedPrior,
        array $breakdown,
    ): void {
        $attrs = [];
        if ($locked->monetization_processed_at === null) {
            $attrs['monetization_processed_at'] = now();
        }
        if ($locked->monetization_net_baseline_vnd === null) {
            $attrs['monetization_net_baseline_vnd'] = $baselineNetVnd;
        }
        if ($creditedPrior > 0 && ! is_array($locked->boost_breakdown_json)
            && ($breakdown['vip'] + $breakdown['flash'] + $breakdown['ticket']) > 0) {
            $attrs['boost_breakdown_json'] = $this->normalizeBreakdownForSave($breakdown);
        }
        if ($attrs !== []) {
            $locked->forceFill($attrs)->save();
        }
    }

    private function markOrderMonetizationDone(CashbackOrder $order, ?array $breakdown = null, bool $clearBreakdown = false): void
    {
        $attrs = [];
        if ($order->monetization_processed_at === null) {
            $attrs['monetization_processed_at'] = now();
        }
        if ($order->monetization_net_baseline_vnd === null) {
            $attrs['monetization_net_baseline_vnd'] = max(0, (int) $order->net_commission_vnd);
        }
        if ($breakdown !== null) {
            $attrs['boost_breakdown_json'] = $breakdown;
        } elseif ($clearBreakdown) {
            $attrs['boost_breakdown_json'] = null;
        }

        if ($attrs !== []) {
            $order->forceFill($attrs)->save();
        }
    }

    private function resolvePreviousNetCommissionVnd(CashbackOrder $order): int
    {
        if ($order->monetization_net_baseline_vnd !== null) {
            return max(0, (int) $order->monetization_net_baseline_vnd);
        }

        $commissionBase = (int) ReferralCommission::query()
            ->where('idempotency_key', "ref_order:{$order->id}")
            ->value('base_amount_vnd');
        if ($commissionBase > 0) {
            return $commissionBase;
        }

        if ($order->user_id === null) {
            return 0;
        }

        $unlockedBaseVnd = (int) WalletTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->id)
            ->sum('amount_vnd');
        $rate = max(0, (int) $order->cashback_rate_percent);

        return ($unlockedBaseVnd > 0 && $rate > 0) ? intdiv($unlockedBaseVnd * 100, $rate) : 0;
    }

    /**
     * @return array{vip: int, flash: int, ticket: int, vip_sub_id: ?int, flash_id: ?int, ticket_id: ?int, credit_month: string}
     */
    private function parseBreakdown(CashbackOrder $order): array
    {
        $raw = is_array($order->boost_breakdown_json) ? $order->boost_breakdown_json : [];

        return [
            'vip' => max(0, (int) ($raw['vip'] ?? 0)),
            'flash' => max(0, (int) ($raw['flash'] ?? 0)),
            'ticket' => max(0, (int) ($raw['ticket'] ?? 0)),
            'vip_sub_id' => isset($raw['vip_sub_id']) && (int) $raw['vip_sub_id'] > 0 ? (int) $raw['vip_sub_id'] : null,
            'flash_id' => isset($raw['flash_id']) && (int) $raw['flash_id'] > 0 ? (int) $raw['flash_id'] : null,
            'ticket_id' => isset($raw['ticket_id']) && (int) $raw['ticket_id'] > 0 ? (int) $raw['ticket_id'] : null,
            'credit_month' => is_string($raw['credit_month'] ?? null) && $raw['credit_month'] !== ''
                ? $raw['credit_month']
                : now(self::TIMEZONE)->format('Y-m'),
        ];
    }

    /**
     * @param  array{vip: int, flash: int, ticket: int, vip_sub_id: ?int, flash_id: ?int, ticket_id: ?int, credit_month: string}  $breakdown
     * @return array<string, mixed>
     */
    private function normalizeBreakdownForSave(array $breakdown): array
    {
        return [
            'vip' => max(0, (int) $breakdown['vip']),
            'flash' => max(0, (int) $breakdown['flash']),
            'ticket' => max(0, (int) $breakdown['ticket']),
            'vip_sub_id' => $breakdown['vip_sub_id'] ?: null,
            'flash_id' => $breakdown['flash_id'] ?: null,
            'ticket_id' => $breakdown['ticket_id'] ?: null,
            'credit_month' => $breakdown['credit_month'],
        ];
    }

    private function sumCreditedOrderBoost(CashbackOrder $order): int
    {
        if ($order->user_id === null) {
            return 0;
        }

        $credited = (int) WalletTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->id)
            ->sum('amount_vnd');
        $reversed = abs((int) WalletTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->id)
            ->sum('amount_vnd'));

        return max(0, $credited - $reversed);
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

            $remainingCredit = $this->sumCreditedOrderBoost($locked);

            if ($remainingCredit > 0) {
                $firstCredit = WalletTransaction::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
                    ->where('reference_type', $locked->getMorphClass())
                    ->where('reference_id', $locked->id)
                    ->orderBy('id')
                    ->first();

                $breakdown = $this->parseBreakdown($locked);

                $this->walletService->reversePromoBonus(
                    user: $lockedUser,
                    amountVnd: $remainingCredit,
                    reference: $locked,
                    note: "Thu hồi thưởng tăng hoàn tiền đơn #{$locked->order_id} (clawback)",
                );

                $this->restoreConsumedBoostSourcesLocked(
                    $lockedUser,
                    $locked,
                    $remainingCredit,
                    $firstCredit?->created_at,
                    $breakdown,
                );

                CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
                    'source' => CashbackOrderEvent::SOURCE_BOOST,
                    'from_shopee_status' => $locked->shopee_status,
                    'to_shopee_status' => $locked->shopee_status,
                    'from_item_status' => $locked->shopee_item_status,
                    'to_item_status' => $locked->shopee_item_status,
                    'from_payout_status' => $locked->payout_status,
                    'to_payout_status' => $locked->payout_status,
                    'boost_amount_vnd' => 0,
                    'note' => 'Thu hồi thưởng tăng hoàn tiền -'.number_format($remainingCredit, 0, ',', '.').'đ do đơn hàng bị điều chỉnh',
                ]);
            } else {
                UserBoostTicket::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('used_on_order_id', $locked->id)
                    ->where('status', UserBoostTicket::STATUS_ACTIVE)
                    ->update(['used_on_order_id' => null]);
            }

            if (
                (int) $locked->boost_amount_vnd !== 0
                || $locked->boost_source !== null
                || $locked->boost_breakdown_json !== null
                || $locked->monetization_processed_at !== null
                || $locked->monetization_net_baseline_vnd !== null
            ) {
                $locked->forceFill([
                    'boost_amount_vnd' => 0,
                    'boost_source' => null,
                    'boost_breakdown_json' => null,
                    'monetization_processed_at' => null,
                    'monetization_net_baseline_vnd' => null,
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
                $this->markOrderMonetizationDone($locked);

                return $locked;
            }

            $snapshottedBoostVnd = $preResolvedBoost !== null
                ? max(0, (int) $preResolvedBoost['boost_amount_vnd'])
                : max(0, (int) $locked->boost_amount_vnd);

            if ($snapshottedBoostVnd <= 0) {
                // Mark the order processed even when no boost is owed (e.g. monthly cap exhausted),
                // otherwise a later sync in a new month could retroactively credit a boost.
                $this->markOrderMonetizationDone($locked, null, true);

                return $locked;
            }

            $sourceTokens = $this->parseSourceTokens($preResolvedBoost['boost_source'] ?? $locked->boost_source);
            $netCommissionVnd = max(0, (int) $locked->net_commission_vnd);
            $referenceTime = $locked->ordered_at ?? $locked->created_at ?? now();
            $currentMonth = now(self::TIMEZONE)->format('Y-m');

            if ($sourceTokens === []) {
                $this->walletService->creditPromoBonus(
                    user: $lockedUser,
                    amountVnd: $snapshottedBoostVnd,
                    reference: $locked,
                    note: "Thưởng tăng hoàn tiền đơn #{$locked->order_id}",
                );

                CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
                    'source' => CashbackOrderEvent::SOURCE_BOOST,
                    'from_shopee_status' => $locked->shopee_status,
                    'to_shopee_status' => $locked->shopee_status,
                    'from_item_status' => $locked->shopee_item_status,
                    'to_item_status' => $locked->shopee_item_status,
                    'from_payout_status' => $locked->payout_status,
                    'to_payout_status' => $locked->payout_status,
                    'boost_amount_vnd' => $snapshottedBoostVnd,
                    'note' => 'Đã cộng thưởng tăng hoàn tiền +'.number_format($snapshottedBoostVnd, 0, ',', '.').'đ vào ví khả dụng',
                ]);

                $this->markOrderMonetizationDone($locked, [
                    'vip' => 0,
                    'flash' => 0,
                    'ticket' => 0,
                    'legacy' => $snapshottedBoostVnd,
                    'vip_sub_id' => null,
                    'flash_id' => null,
                    'ticket_id' => null,
                    'credit_month' => $currentMonth,
                ]);

                return $locked;
            }

            // Lock all participating boost sources BEFORE crediting to enforce live caps,
            // remaining Flash slots/budgets, and ticket availability under concurrent unlocks,
            // while validating eligibility windows strictly against $referenceTime (ordered_at).
            $remainingOrderCap = $snapshottedBoostVnd;

            // 1) VIP monthly boost cap (eligible at ordered_at, with Asia/Ho_Chi_Minh Y-m rollover)
            $vipSub = null;
            $payableVipVnd = 0;
            $vipSubId = isset($preResolvedBoost['vip_sub_id']) ? (int) $preResolvedBoost['vip_sub_id'] : null;
            if ($vipSubId !== null || in_array('vip', $sourceTokens, true)) {
                $candidateVip = $vipSubId !== null
                    ? VipSubscription::query()->whereKey($vipSubId)->lockForUpdate()->first()
                    : $this->lockEligibleVipSubscriptionAt($lockedUser->id, $referenceTime);

                if ($candidateVip !== null && $this->wasVipActiveAt($candidateVip, $referenceTime)) {
                    $vipSub = $candidateVip;
                    $vipUsedThisMonth = app(VipService::class)->monthlyBoostUsedVnd((int) $lockedUser->id, $currentMonth);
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

            // 2) Flash campaign slots (max_claims) & remaining budget (validated at ordered_at)
            $campaign = null;
            $payableFlashVnd = 0;
            $flashId = isset($preResolvedBoost['flash_id']) ? (int) $preResolvedBoost['flash_id'] : null;
            if ($flashId !== null || in_array('flash', $sourceTokens, true)) {
                if ($flashId !== null) {
                    $campaign = FlashCampaign::query()->whereKey($flashId)->lockForUpdate()->first();
                } else {
                    $matched = $this->promoFlashService->findBestMatchingFlashCampaign($locked, $referenceTime);

                    if ($matched !== null) {
                        $campaign = FlashCampaign::query()->whereKey($matched->id)->lockForUpdate()->first();
                    }
                }

                if ($campaign !== null && $campaign->is_active && $this->wasFlashActiveAt($campaign, $referenceTime) && $remainingOrderCap > 0) {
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

            // 3) UserBoostTicket valid at ordered_at
            $ticket = null;
            $payableTicketVnd = 0;
            $ticketId = isset($preResolvedBoost['ticket_id']) ? (int) $preResolvedBoost['ticket_id'] : null;
            $hasTicketSource = $ticketId !== null || in_array('ticket', $sourceTokens, true);
            if ($hasTicketSource) {
                $ticket = $this->lockEligibleUserBoostTicket($lockedUser, $locked, $ticketId, $referenceTime);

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

                    if ($payableTicketVnd > 0) {
                        $priorTicketApplied = max(0, (int) $ticket->applied_bonus_vnd);
                        $allowedTicketTotal = $this->promoFlashService->reserveTicketBudgetForAppliedAmount(
                            $ticket,
                            $priorTicketApplied + $payableTicketVnd,
                        );
                        $payableTicketVnd = max(0, min($payableTicketVnd, $allowedTicketTotal - $priorTicketApplied));
                    }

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

            $breakdown = [
                'vip' => $payableVipVnd,
                'flash' => $payableFlashVnd,
                'ticket' => $payableTicketVnd,
                'vip_sub_id' => $payableVipVnd > 0 ? $vipSub?->id : null,
                'flash_id' => $payableFlashVnd > 0 ? $campaign?->id : null,
                'ticket_id' => $payableTicketVnd > 0 ? $ticket?->id : null,
                'credit_month' => $currentMonth,
            ];

            $locked->forceFill([
                'boost_amount_vnd' => $finalBoostVnd,
                'boost_source' => $finalBoostSource,
                'boost_breakdown_json' => $this->normalizeBreakdownForSave($breakdown),
                'margin_guardrail_applied' => $wasClamped ? true : (bool) $locked->margin_guardrail_applied,
                'monetization_processed_at' => $locked->monetization_processed_at ?? now(),
                'monetization_net_baseline_vnd' => $locked->monetization_net_baseline_vnd ?? max(0, (int) $locked->net_commission_vnd),
            ])->save();

            if ($finalBoostVnd > 0) {
                $this->walletService->creditPromoBonus(
                    user: $lockedUser,
                    amountVnd: $finalBoostVnd,
                    reference: $locked,
                    note: "Thưởng tăng hoàn tiền đơn #{$locked->order_id}",
                );

                CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
                    'source' => CashbackOrderEvent::SOURCE_BOOST,
                    'from_shopee_status' => $locked->shopee_status,
                    'to_shopee_status' => $locked->shopee_status,
                    'from_item_status' => $locked->shopee_item_status,
                    'to_item_status' => $locked->shopee_item_status,
                    'from_payout_status' => $locked->payout_status,
                    'to_payout_status' => $locked->payout_status,
                    'boost_amount_vnd' => $finalBoostVnd,
                    'note' => 'Đã cộng thưởng tăng hoàn tiền +'.number_format($finalBoostVnd, 0, ',', '.').'đ vào ví khả dụng',
                ]);

                if ($vipSub !== null && $payableVipVnd > 0) {
                    $ownUsedThisMonth = $vipSub->boost_month_key === $currentMonth
                        ? max(0, (int) $vipSub->boost_used_this_month_vnd)
                        : 0;
                    $vipSub->boost_month_key = $currentMonth;
                    $vipSub->boost_used_this_month_vnd = $ownUsedThisMonth + $payableVipVnd;
                    $vipSub->save();
                }

                if ($campaign !== null && $payableFlashVnd > 0) {
                    $campaign->claimed_count = (int) $campaign->claimed_count + 1;
                    $campaign->budget_spent_vnd = (int) $campaign->budget_spent_vnd + $payableFlashVnd;
                    $campaign->save();
                    $this->promoFlashService->clearFlashCache();
                }

                if ($ticket !== null && $payableTicketVnd > 0) {
                    $ticket->applied_bonus_vnd = max(0, (int) $ticket->applied_bonus_vnd) + $payableTicketVnd;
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
        $previousAmount = (int) $order->boost_amount_vnd;
        $nextAmount = max(0, (int) $boost['boost_amount_vnd']);
        $nextSource = $boost['boost_source'];
        $nextGuardrail = (bool) $boost['margin_guardrail_applied'];

        if (
            $previousAmount === $nextAmount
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

        if ($previousAmount !== $nextAmount && $order->payout_status !== CashbackOrder::PAYOUT_UNLOCKED) {
            $note = $nextAmount > 0
                ? 'Cập nhật thưởng tăng hoàn tiền dự kiến (+'.number_format($nextAmount, 0, ',', '.').'đ)'
                : 'Hủy thưởng tăng hoàn tiền dự kiến';

            CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_BOOST_UPDATED, [
                'source' => CashbackOrderEvent::SOURCE_BOOST,
                'from_shopee_status' => $order->shopee_status,
                'to_shopee_status' => $order->shopee_status,
                'from_item_status' => $order->shopee_item_status,
                'to_item_status' => $order->shopee_item_status,
                'from_payout_status' => $order->payout_status,
                'to_payout_status' => $order->payout_status,
                'boost_amount_vnd' => $nextAmount,
                'note' => $note,
            ]);
        }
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
        CarbonInterface $referenceTime,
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
                && $this->wasTicketEligibleAt($candidate, $referenceTime)
                && (
                    (int) ($candidate->used_on_order_id ?? 0) === (int) $lockedOrder->id
                    || $candidate->used_on_order_id === null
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

        if ($reserved !== null && $this->wasTicketEligibleAt($reserved, $referenceTime)) {
            return $reserved;
        }

        return UserBoostTicket::query()
            ->where('user_id', $lockedUser->id)
            ->where('status', UserBoostTicket::STATUS_ACTIVE)
            ->whereNull('used_on_order_id')
            ->where(static function ($query) use ($referenceTime): void {
                $query->whereNull('created_at')->orWhere('created_at', '<=', $referenceTime);
            })
            ->where(static function ($query) use ($referenceTime): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', $referenceTime);
            })
            ->orderByDesc('boost_percent')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function lockEligibleVipSubscriptionAt(int $userId, CarbonInterface $referenceTime): ?VipSubscription
    {
        return VipSubscription::query()
            ->where('user_id', $userId)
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
            ->lockForUpdate()
            ->first();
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

    private function wasTicketEligibleAt(UserBoostTicket $ticket, CarbonInterface $at): bool
    {
        if ($ticket->status !== UserBoostTicket::STATUS_ACTIVE) {
            return false;
        }

        if ($ticket->created_at !== null && $ticket->created_at->gt($at)) {
            return false;
        }

        return $ticket->expires_at === null || $ticket->expires_at->gte($at);
    }

    /**
     * Restores consumed VIP monthly cap, Flash campaign slots/budget, and unexpired UserBoostTicket
     * when a previously credited order boost is reversed due to clawback.
     */
    private function restoreConsumedBoostSourcesLocked(
        User $lockedUser,
        CashbackOrder $lockedOrder,
        int $creditedVnd,
        ?CarbonInterface $creditedAt,
        array $breakdown = [],
    ): void {
        $referenceTime = $lockedOrder->ordered_at ?? $lockedOrder->created_at ?? now();
        $sourceTokens = $this->parseSourceTokens($lockedOrder->boost_source);
        $hasBreakdown = ((int) ($breakdown['vip'] ?? 0) + (int) ($breakdown['flash'] ?? 0) + (int) ($breakdown['ticket'] ?? 0)) > 0;
        $creditMonthKey = ! empty($breakdown['credit_month'])
            ? (string) $breakdown['credit_month']
            : ($creditedAt ?? $lockedOrder->unlocked_at ?? now())
                ->copy()
                ->timezone(self::TIMEZONE)
                ->format('Y-m');

        $usedTickets = UserBoostTicket::query()
            ->where('user_id', $lockedUser->id)
            ->where('used_on_order_id', $lockedOrder->id)
            ->lockForUpdate()
            ->get();

        $consumedTicket = $usedTickets->first(
            static fn (UserBoostTicket $ticket): bool => $ticket->status === UserBoostTicket::STATUS_USED,
        );

        $vipSub = null;
        if (in_array('vip', $sourceTokens, true) || (int) ($breakdown['vip'] ?? 0) > 0) {
            $vipSubId = isset($breakdown['vip_sub_id']) ? (int) $breakdown['vip_sub_id'] : null;
            $vipSub = $vipSubId !== null
                ? VipSubscription::query()->whereKey($vipSubId)->where('user_id', $lockedUser->id)->lockForUpdate()->first()
                : $this->lockEligibleVipSubscriptionAt($lockedUser->id, $referenceTime);
        }

        $campaign = null;
        if (in_array('flash', $sourceTokens, true) || (int) ($breakdown['flash'] ?? 0) > 0) {
            $flashId = isset($breakdown['flash_id']) ? (int) $breakdown['flash_id'] : null;
            if ($flashId !== null) {
                $campaign = FlashCampaign::query()->whereKey($flashId)->lockForUpdate()->first();
            } else {
                $matchedFlash = $this->promoFlashService->findFlashCampaignForOrderAt(
                    $lockedOrder,
                    $referenceTime,
                    requireCapacity: false,
                    forUpdate: true,
                );
                if ($matchedFlash !== null) {
                    $campaign = FlashCampaign::query()->whereKey($matchedFlash->id)->lockForUpdate()->first();
                }
            }
        }

        $vipRefundVnd = 0;
        $flashRefundVnd = 0;

        if ($hasBreakdown) {
            $vipRefundVnd = (int) $breakdown['vip'];
            $flashRefundVnd = (int) $breakdown['flash'];
        } elseif ($sourceTokens === ['vip']) {
            $vipRefundVnd = $creditedVnd;
        } elseif ($sourceTokens === ['flash']) {
            $flashRefundVnd = $creditedVnd;
        } elseif ($sourceTokens !== [] && $sourceTokens !== ['ticket']) {
            $origNetComm = $this->estimateOriginalNetCommissionVnd($lockedUser, $lockedOrder);
            $vipPct = $vipSub !== null ? max(0, (int) $vipSub->cashback_boost_percent_snapshot) : 0;
            $flashPct = $campaign !== null ? max(0, (int) $campaign->boost_percent) : 0;
            $ticketPct = $consumedTicket !== null ? max(0, (int) $consumedTicket->boost_percent) : 0;
            $totalPct = $vipPct + $flashPct + $ticketPct;
            $remaining = $creditedVnd;

            if ($vipSub !== null && in_array('vip', $sourceTokens, true) && $remaining > 0) {
                $vipUsedLimit = $vipSub->boost_month_key === $creditMonthKey
                    ? max(0, (int) $vipSub->boost_used_this_month_vnd)
                    : $remaining;

                if ($origNetComm > 0 && $vipPct > 0) {
                    $vipEst = intdiv($origNetComm * $vipPct, 100);
                } elseif ($totalPct > 0 && $vipPct > 0) {
                    $vipEst = intdiv($creditedVnd * $vipPct, $totalPct);
                } else {
                    $vipEst = $remaining;
                }

                $vipRefundVnd = min($vipEst, $remaining, $vipUsedLimit);
                $remaining -= $vipRefundVnd;
            }

            if ($campaign !== null && in_array('flash', $sourceTokens, true) && $remaining > 0) {
                $flashSpentLimit = max(0, (int) $campaign->budget_spent_vnd);
                if (! in_array('ticket', $sourceTokens, true)) {
                    $flashRefundVnd = min($remaining, $flashSpentLimit);
                } else {
                    if ($origNetComm > 0 && $flashPct > 0) {
                        $flashEst = intdiv($origNetComm * $flashPct, 100);
                    } elseif ($totalPct > 0 && $flashPct > 0) {
                        $flashEst = intdiv($creditedVnd * $flashPct, $totalPct);
                    } else {
                        $flashEst = $remaining;
                    }

                    if ((int) $campaign->max_bonus_per_order_vnd > 0) {
                        $flashEst = min($flashEst, (int) $campaign->max_bonus_per_order_vnd);
                    }

                    $flashRefundVnd = min($flashEst, $remaining, $flashSpentLimit);
                }
            }
        }

        if (
            $vipSub !== null
            && $vipRefundVnd > 0
            && $vipSub->boost_month_key === $creditMonthKey
            && (int) $vipSub->boost_used_this_month_vnd > 0
        ) {
            $vipSub->boost_used_this_month_vnd = max(0, (int) $vipSub->boost_used_this_month_vnd - $vipRefundVnd);
            $vipSub->save();
        }

        if ($campaign !== null && (in_array('flash', $sourceTokens, true) || (int) ($breakdown['flash'] ?? 0) > 0)) {
            $campaign->claimed_count = max(0, (int) $campaign->claimed_count - 1);
            if ($flashRefundVnd > 0) {
                $campaign->budget_spent_vnd = max(0, (int) $campaign->budget_spent_vnd - $flashRefundVnd);
            }
            $campaign->save();
            $this->promoFlashService->clearFlashCache();
        }

        $now = now();
        foreach ($usedTickets as $ticket) {
            if ($ticket->status === UserBoostTicket::STATUS_USED) {
                $ticket->applied_bonus_vnd = 0;
                if ($ticket->expires_at === null || $ticket->expires_at->gt($now)) {
                    $ticket->status = UserBoostTicket::STATUS_ACTIVE;
                    $ticket->used_on_order_id = null;
                    $ticket->used_at = null;
                    $ticket->save();
                } else {
                    $ticket->status = UserBoostTicket::STATUS_EXPIRED;
                    $ticket->used_on_order_id = null;
                    $ticket->save();
                }
            } elseif ($ticket->status === UserBoostTicket::STATUS_ACTIVE) {
                $ticket->used_on_order_id = null;
                $ticket->save();
            }
        }
    }

    private function estimateOriginalNetCommissionVnd(User $lockedUser, CashbackOrder $lockedOrder): int
    {
        if ((int) $lockedOrder->net_commission_vnd > 0) {
            return (int) $lockedOrder->net_commission_vnd;
        }

        $rate = max(0, (int) $lockedOrder->cashback_rate_percent);
        if ($rate <= 0) {
            return 0;
        }

        $unlockedBaseVnd = (int) WalletTransaction::query()
            ->where('user_id', $lockedUser->id)
            ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where('reference_type', $lockedOrder->getMorphClass())
            ->where('reference_id', $lockedOrder->id)
            ->sum('amount_vnd');

        return $unlockedBaseVnd > 0 ? intdiv($unlockedBaseVnd * 100, $rate) : 0;
    }

    private function hasCreditedOrderBoost(CashbackOrder $order): bool
    {
        return $this->sumCreditedOrderBoost($order) > 0;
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

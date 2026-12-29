<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Support\VietnamBanks;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class WalletService
{
    public const MAX_LEDGER_AMOUNT_VND = 999_999_999_999;

    public const MAX_BALANCE_VND = 999_999_999_999;

    public function __construct(private readonly ProfileSecurity $profileSecurity) {}

    /**
     * Atomically updates a user's balance bucket and appends an immutable ledger entry.
     */
    public function recordLedgerEntry(
        User|int $user,
        string $type,
        string $bucket,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
        ?string $operationId = null,
    ): WalletTransaction {
        if ($amountVnd === 0) {
            throw new InvalidArgumentException('Số tiền ghi sổ cái phải khác 0.');
        }

        if ($amountVnd > self::MAX_LEDGER_AMOUNT_VND || $amountVnd < -self::MAX_LEDGER_AMOUNT_VND) {
            throw new InvalidArgumentException('Số tiền ghi sổ cái vượt quá hạn mức cho phép.');
        }

        if (! in_array($bucket, [WalletTransaction::BUCKET_PENDING, WalletTransaction::BUCKET_AVAILABLE], true)) {
            throw new InvalidArgumentException("Loại ví không hợp lệ: {$bucket}");
        }

        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $column = $bucket === WalletTransaction::BUCKET_PENDING ? 'pending_balance' : 'available_balance';

        return DB::transaction(function () use ($userId, $type, $bucket, $column, $amountVnd, $reference, $note, $actor, $operationId): WalletTransaction {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            $before = (int) $lockedUser->{$column};
            if ($amountVnd > 0 && $before > self::MAX_BALANCE_VND - $amountVnd) {
                throw new DomainException('Số dư ví vượt quá hạn mức cho phép.');
            }
            if ($amountVnd < 0 && $before < -self::MAX_BALANCE_VND - $amountVnd) {
                throw new DomainException('Số dư ví vượt quá hạn mức cho phép.');
            }
            $after = $before + $amountVnd;
            if ($after > self::MAX_BALANCE_VND || $after < -self::MAX_BALANCE_VND) {
                throw new DomainException('Số dư ví vượt quá hạn mức cho phép.');
            }

            $lockedUser->{$column} = $after;
            $lockedUser->save();

            return WalletTransaction::create([
                'user_id' => $lockedUser->id,
                'type' => $type,
                'balance_bucket' => $bucket,
                'amount_vnd' => $amountVnd,
                'balance_before' => $before,
                'balance_after' => $after,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'operation_id' => $operationId,
                'note' => $note !== null ? mb_substr(trim($note), 0, 500) : null,
                'created_by' => $actor?->id,
            ]);
        });
    }

    public function addPending(
        User|int $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): ?WalletTransaction {
        if ($amountVnd === 0) {
            return null;
        }

        $type = $amountVnd > 0
            ? WalletTransaction::TYPE_PENDING_ADD
            : WalletTransaction::TYPE_PENDING_ADJUST;

        return $this->recordLedgerEntry(
            $user,
            $type,
            WalletTransaction::BUCKET_PENDING,
            $amountVnd,
            $reference,
            $note,
            $actor,
        );
    }

    public function adjustPending(
        User|int $user,
        int $deltaVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): ?WalletTransaction {
        if ($deltaVnd === 0) {
            return null;
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_PENDING_ADJUST,
            WalletTransaction::BUCKET_PENDING,
            $deltaVnd,
            $reference,
            $note,
            $actor,
        );
    }

    /**
     * Deducts clawback amount from available_balance (may result in a negative balance if already withdrawn).
     */
    public function deductClawback(
        User|int $user,
        int $deductAmountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): ?WalletTransaction {
        if ($deductAmountVnd <= 0) {
            return null;
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            WalletTransaction::BUCKET_AVAILABLE,
            -$deductAmountVnd,
            $reference,
            $note,
            $actor,
        );
    }

    /**
     * Manual Admin balance adjustment (note/reason is mandatory for auditability).
     */
    public function adjustBalance(
        User|int $user,
        string $bucket,
        int $amountVnd,
        string $note,
        User $admin,
    ): WalletTransaction {
        $reason = trim($note);
        if ($reason === '') {
            throw new DomainException('Vui lòng nhập lý do điều chỉnh số dư.');
        }

        if ($amountVnd === 0) {
            throw new DomainException('Số tiền điều chỉnh phải khác 0đ.');
        }

        $subject = $user instanceof User ? $user : User::query()->findOrFail($user);

        return DB::transaction(function () use ($subject, $bucket, $amountVnd, $reason, $admin): WalletTransaction {
            $transaction = $this->recordLedgerEntry(
                $subject,
                WalletTransaction::TYPE_ADMIN_ADJUST,
                $bucket,
                $amountVnd,
                null,
                $reason,
                $admin,
            );

            app(AdminAuditLogService::class)->record(
                action: 'wallet.adjusted',
                admin: $admin,
                subject: $subject,
                oldValues: ['balance_bucket' => $bucket, 'balance_vnd' => $transaction->balance_before],
                newValues: [
                    'balance_bucket' => $bucket,
                    'balance_vnd' => $transaction->balance_after,
                    'amount_vnd' => $transaction->amount_vnd,
                    'transaction_id' => $transaction->id,
                ],
                reason: $reason,
            );

            return $transaction;
        });
    }

    /**
     * Credits a pending referral commission into pending_balance atomically.
     */
    public function addReferralPending(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền hoa hồng giới thiệu chờ duyệt phải lớn hơn 0đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_REFERRAL_PENDING_ADD,
            WalletTransaction::BUCKET_PENDING,
            $amountVnd,
            $reference,
            $note ?? 'Ghi nhận hoa hồng giới thiệu chờ duyệt',
            $actor,
        );
    }

    /**
     * Adjusts a pending referral balance delta (positive or negative) atomically.
     */
    public function adjustReferralPending(
        User $user,
        int $deltaVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($deltaVnd === 0) {
            throw new InvalidArgumentException('Chênh lệch điều chỉnh hoa hồng giới thiệu phải khác 0đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_REFERRAL_PENDING_ADJUST,
            WalletTransaction::BUCKET_PENDING,
            $deltaVnd,
            $reference,
            $note ?? 'Điều chỉnh hoa hồng giới thiệu chờ duyệt',
            $actor,
        );
    }

    /**
     * Atomically unlocks referral commission from pending_balance to available_balance
     * using a paired UUID operation_id.
     */
    public function unlockReferralToAvailable(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): string {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền mở khóa hoa hồng giới thiệu phải lớn hơn 0đ.');
        }

        return DB::transaction(function () use ($user, $amountVnd, $reference, $note, $actor): string {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $operationId = (string) Str::uuid();
            $debitNote = $note ?? 'Mở khóa hoa hồng giới thiệu sang ví Khả dụng';
            $creditNote = $note ?? 'Nhận hoa hồng giới thiệu vào ví Khả dụng';

            $this->recordLedgerEntry(
                $lockedUser,
                WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE,
                WalletTransaction::BUCKET_PENDING,
                -$amountVnd,
                $reference,
                $debitNote,
                $actor,
                $operationId,
            );

            $this->recordLedgerEntry(
                $lockedUser,
                WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE,
                WalletTransaction::BUCKET_AVAILABLE,
                $amountVnd,
                $reference,
                $creditNote,
                $actor,
                $operationId,
            );

            return $operationId;
        });
    }

    /**
     * Deducts clawed-back referral commission from available_balance (allows negative offset balance).
     */
    public function deductReferralClawback(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền thu hồi hoa hồng giới thiệu phải lớn hơn 0đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT,
            WalletTransaction::BUCKET_AVAILABLE,
            -$amountVnd,
            $reference,
            $note ?? 'Thu hồi hoa hồng giới thiệu',
            $actor,
        );
    }

    /**
     * Credits a promotional, mission, check-in, or welcome bonus into available_balance.
     */
    public function creditPromoBonus(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền thưởng khuyến mãi phải lớn hơn 0đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_PROMO_BONUS_CREDIT,
            WalletTransaction::BUCKET_AVAILABLE,
            $amountVnd,
            $reference,
            $note ?? 'Cộng thưởng khuyến mãi vào ví Khả dụng',
            $actor,
        );
    }

    /**
     * Reverses a promotional or mission bonus from available_balance.
     */
    public function reversePromoBonus(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền thu hồi thưởng khuyến mãi phải lớn hơn 0đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_PROMO_BONUS_REVERSE,
            WalletTransaction::BUCKET_AVAILABLE,
            -$amountVnd,
            $reference,
            $note ?? 'Thu hồi thưởng khuyến mãi',
            $actor,
        );
    }

    /**
     * Spends available_balance for in-app VIP conversion / credit purchases.
     * Strictly checks lock/freeze status and sufficient balance inside lockForUpdate() — never goes negative.
     */
    public function spendAvailableCredit(
        User $user,
        int $amountVnd,
        ?Model $reference = null,
        ?string $note = null,
        ?User $actor = null,
    ): WalletTransaction {
        if ($amountVnd <= 0) {
            throw new InvalidArgumentException('Số tiền thanh toán bằng số dư ví phải lớn hơn 0đ.');
        }

        return DB::transaction(function () use ($user, $amountVnd, $reference, $note, $actor): WalletTransaction {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedUser->withdrawal_locked || $lockedUser->isReferralFrozen()) {
                throw new RuntimeException('Tài khoản đang bị tạm khóa giao dịch ví. Vui lòng liên hệ CSKH.');
            }

            if ((int) $lockedUser->available_balance < $amountVnd) {
                throw new RuntimeException('Số dư khả dụng không đủ để thực hiện giao dịch.');
            }

            return $this->recordLedgerEntry(
                $lockedUser,
                WalletTransaction::TYPE_WALLET_CREDIT_SPEND,
                WalletTransaction::BUCKET_AVAILABLE,
                -$amountVnd,
                $reference,
                $note ?? 'Quy đổi số dư ví khả dụng',
                $actor ?? $lockedUser,
            );
        });
    }

    /**
     * Moves a 'ready' order's remaining cashback from pending_balance to available_balance.
     * Idempotent: returns false if order is not ready or already fully unlocked.
     */
    public function unlockOrder(
        CashbackOrder $order,
        ?User $admin = null,
        bool $notifyTelegram = true,
        bool $runMonetizationHooks = true,
        ?string $unlockSource = null,
        bool $recordAudit = true,
    ): bool {
        $telegramNotification = null;

        $unlocked = DB::transaction(function () use ($order, $admin, $unlockSource, $runMonetizationHooks, $recordAudit, &$telegramNotification): bool {
            return $this->unlockOrderRecord($order, $admin, $runMonetizationHooks, $unlockSource, $recordAudit, $telegramNotification);
        });

        if ($unlocked && $notifyTelegram) {
            $this->dispatchUnlockNotification($telegramNotification);
        }

        return $unlocked;
    }

    /**
     * Bulk-unlocks an iterable collection of CashbackOrder models in a single transaction.
     * A failed unlock or audit rolls back every order in the batch.
     *
     * @param  iterable<CashbackOrder>  $orders
     * @return array{unlocked_count: int, skipped_count: int, total_unlocked_vnd: int}
     */
    public function unlockOrders(iterable $orders, ?User $admin = null, bool $notifyTelegram = true): array
    {
        $orderList = collect($orders)
            ->sortBy(static fn (CashbackOrder $order): int => (int) $order->getKey())
            ->values();
        $orderIds = $orderList->map(static fn (CashbackOrder $order): int => (int) $order->getKey())->all();
        $unlockedCount = 0;
        $skippedCount = 0;
        $totalUnlockedVnd = 0;
        $notifications = [];

        DB::transaction(function () use ($orderList, $orderIds, $admin, $notifyTelegram, &$unlockedCount, &$skippedCount, &$totalUnlockedVnd, &$notifications): void {
            if ($orderIds !== []) {
                // Lock orders and then distinct users in deterministic ascending ID order for MariaDB deadlock safety.
                $lockedOrders = CashbackOrder::query()
                    ->whereIn('id', $orderIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $userIds = $lockedOrders->pluck('user_id')->filter()->unique()->sort()->values()->all();
                if ($userIds !== []) {
                    User::query()->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get();
                }
            }

            foreach ($orderList as $order) {
                $telegramNotification = null;
                $unlockedDelta = 0;
                if ($this->unlockOrderRecord($order, $admin, true, null, false, $telegramNotification, $unlockedDelta)) {
                    $unlockedCount++;
                    $totalUnlockedVnd += $unlockedDelta;
                    if ($notifyTelegram && $telegramNotification !== null) {
                        $notifications[] = $telegramNotification;
                    }
                } else {
                    $skippedCount++;
                }
            }

            if ($unlockedCount > 0 && $admin !== null) {
                app(AdminAuditLogService::class)->record(
                    action: 'cashback_orders.bulk_unlocked',
                    admin: $admin,
                    subject: null,
                    oldValues: ['order_ids' => $orderIds],
                    newValues: [
                        'unlocked_count' => $unlockedCount,
                        'skipped_count' => $skippedCount,
                        'total_unlocked_vnd' => $totalUnlockedVnd,
                    ],
                    reason: 'Chốt kỳ & mở khóa tiền hàng loạt',
                );
            }
        });

        if ($notifyTelegram) {
            foreach ($notifications as $telegramNotification) {
                $this->dispatchUnlockNotification($telegramNotification);
            }
        }

        return [
            'unlocked_count' => $unlockedCount,
            'skipped_count' => $skippedCount,
            'total_unlocked_vnd' => $totalUnlockedVnd,
        ];
    }

    /**
     * Must be called inside an active database transaction.
     *
     * @param  array{chat_id: int|string, amount: int, order_id: string, available: int}|null  $telegramNotification
     */
    private function unlockOrderRecord(
        CashbackOrder $order,
        ?User $admin,
        bool $runMonetizationHooks,
        ?string $unlockSource,
        bool $recordAudit,
        ?array &$telegramNotification,
        int &$unlockedDelta = 0,
    ): bool {
        /** @var CashbackOrder|null $lockedOrder */
        $lockedOrder = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
        if ($lockedOrder === null) {
            return false;
        }

        $evaluation = app(OrderUnlockEligibilityService::class)->evaluate($lockedOrder);
        if (! $evaluation['eligible']) {
            return false;
        }

        $remaining = $evaluation['remaining_vnd'];

        /** @var User|null $lockedUser */
        $lockedUser = User::query()->whereKey($lockedOrder->user_id)->lockForUpdate()->first();
        if ($lockedUser === null) {
            return false;
        }

        $operationId = (string) Str::uuid();
        $this->recordLedgerEntry(
            $lockedUser,
            WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            WalletTransaction::BUCKET_PENDING,
            -$remaining,
            $lockedOrder,
            "Mở khóa hoàn tiền đơn #{$lockedOrder->order_id} sang ví Khả dụng",
            $admin,
            $operationId,
        );

        $this->recordLedgerEntry(
            $lockedUser,
            WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            WalletTransaction::BUCKET_AVAILABLE,
            $remaining,
            $lockedOrder,
            "Nhận hoàn tiền khả dụng đơn #{$lockedOrder->order_id}",
            $admin,
            $operationId,
        );

        $previousPayoutStatus = (string) $lockedOrder->payout_status;
        $previousUnlockedAmount = (int) $lockedOrder->unlocked_amount_vnd;

        $lockedOrder->payout_status = CashbackOrder::PAYOUT_UNLOCKED;
        $lockedOrder->unlocked_amount_vnd = (int) $lockedOrder->cashback_amount_vnd;
        $lockedOrder->unlocked_at = now();
        $lockedOrder->save();

        $unlockedDelta = $remaining;

        $resolvedSource = $unlockSource
            ?? ($admin !== null ? CashbackOrderEvent::SOURCE_ADMIN_UNLOCK : CashbackOrderEvent::SOURCE_AUTO_UNLOCK);

        CashbackOrderEvent::record($lockedOrder, CashbackOrderEvent::TYPE_UNLOCKED, [
            'actor_id' => $admin?->id,
            'source' => $resolvedSource,
            'from_shopee_status' => $lockedOrder->shopee_status,
            'to_shopee_status' => $lockedOrder->shopee_status,
            'from_item_status' => $lockedOrder->shopee_item_status,
            'to_item_status' => $lockedOrder->shopee_item_status,
            'from_payout_status' => $previousPayoutStatus,
            'to_payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'cashback_amount_vnd' => (int) $lockedOrder->cashback_amount_vnd,
            'cashback_delta_vnd' => 0,
            'unlocked_amount_vnd' => $remaining,
            'boost_amount_vnd' => (int) $lockedOrder->boost_amount_vnd,
            'note' => 'Đã mở khóa '.number_format($remaining, 0, ',', '.').'đ hoàn tiền sang ví khả dụng',
        ]);

        if ($recordAudit && $admin !== null && $resolvedSource === CashbackOrderEvent::SOURCE_ADMIN_UNLOCK) {
            app(AdminAuditLogService::class)->record(
                action: 'cashback_order.unlocked',
                admin: $admin,
                subject: $lockedOrder,
                oldValues: [
                    'payout_status' => $previousPayoutStatus,
                    'unlocked_amount_vnd' => $previousUnlockedAmount,
                ],
                newValues: [
                    'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
                    'unlocked_amount_vnd' => (int) $lockedOrder->unlocked_amount_vnd,
                ],
                reason: "Mở khóa đơn hàng #{$lockedOrder->order_id}",
            );
        }

        if ($runMonetizationHooks) {
            app(OrderMonetizationHookService::class)->onOrderUnlocked($lockedOrder);
        }

        $lockedUser->refresh();

        if ($lockedUser->telegram_id) {
            $telegramNotification = [
                'chat_id' => $lockedUser->telegram_id,
                'amount' => $remaining,
                'order_id' => $lockedOrder->order_id,
                'available' => (int) $lockedUser->available_balance,
            ];
        }

        return true;
    }

    /**
     * @param  array{chat_id: int|string, amount: int, order_id: string, available: int}|null  $telegramNotification
     */
    private function dispatchUnlockNotification(?array $telegramNotification): void
    {
        if ($telegramNotification === null || ! AppSetting::current()->shouldTelegramNotifyUserUnlock()) {
            return;
        }

        $amtFmt = number_format($telegramNotification['amount'], 0, ',', '.');
        $availFmt = number_format($telegramNotification['available'], 0, ',', '.');
        $orderIdEsc = htmlspecialchars((string) $telegramNotification['order_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        SendTelegramMessageJob::dispatch(
            $telegramNotification['chat_id'],
            "✅ <b>Tiền hoàn đã về ví Khả dụng!</b>\n\n"
            ."• Đơn hàng: <code>{$orderIdEsc}</code>\n"
            ."• Mở khóa: <b>+{$amtFmt}đ</b>\n"
            ."• Số dư khả dụng hiện tại: <b>{$availFmt}đ</b>\n\n"
            .'Gõ /rut để tạo yêu cầu rút tiền về ngân hàng.'
        );
    }

    /**
     * Returns 2-tier withdrawal eligibility and progress bar metrics for UI / Bot.
     *
     * `can_withdraw` covers the financial/account gates (balance, amounts, lock, pending,
     * verification requirement). `ready_to_withdraw` is the single full-readiness flag:
     * `can_withdraw` plus saved bank info, no bank cooldown, and an available verification method.
     *
     * @return array{
     *     can_withdraw: bool,
     *     ready_to_withdraw: bool,
     *     is_first_withdrawal: bool,
     *     paid_withdrawals_count: int,
     *     min_amount_vnd: int,
     *     fee_vnd: int,
     *     available_balance: int,
     *     has_pending_withdrawal: bool,
     *     is_locked: bool,
     *     has_bank_info: bool,
     *     bank_in_cooldown: bool,
     *     bank_cooldown_ends_at: ?string,
     *     has_verification_method: bool,
     *     shortfall_vnd: int,
     *     progress_percent: int
     * }
     */
    public function getWithdrawalEligibility(User $user): array
    {
        $settings = AppSetting::current();
        $paidCount = $user->withdrawals()->where('status', Withdrawal::STATUS_PAID)->count();
        $isFirst = $paidCount === 0;
        $minAmount = $isFirst
            ? $user->effectiveFirstWithdrawalMinVnd($settings)
            : (int) $settings->subsequent_withdrawal_min_vnd;
        $hasPending = $user->withdrawals()->where('status', Withdrawal::STATUS_PENDING)->exists();
        $available = (int) $user->available_balance;
        $fee = $user->effectiveWithdrawalFeeVnd($settings);
        $minAmount = max(1000, $minAmount, $fee + 1);
        $isLocked = (bool) $user->withdrawal_locked;
        $hasBankInfo = $user->hasBankInfo();
        $bankInCooldown = $hasBankInfo && $user->bankInCooldown();
        $hasVerificationMethod = $this->profileSecurity->verificationMethods($user) !== [];

        $needsVerification = AuthPolicy::verificationRequired($user);
        $canWithdraw = ! $needsVerification && ! $isLocked
            && ! $hasPending
            && $available > 0
            && $available >= $minAmount
            && ($available - $fee) > 0;
        $readyToWithdraw = $canWithdraw
            && $hasBankInfo
            && ! $bankInCooldown
            && $hasVerificationMethod;

        $shortfall = max(0, $minAmount - $available);
        $progress = $minAmount > 0
            ? (int) min(100, floor(max(0, $available) * 100 / $minAmount))
            : 100;

        return [
            'can_withdraw' => $canWithdraw,
            'ready_to_withdraw' => $readyToWithdraw,
            'is_first_withdrawal' => $isFirst,
            'paid_withdrawals_count' => $paidCount,
            'min_amount_vnd' => $minAmount,
            'fee_vnd' => $fee,
            'available_balance' => $available,
            'has_pending_withdrawal' => $hasPending,
            'is_locked' => $isLocked,
            'has_bank_info' => $hasBankInfo,
            'bank_in_cooldown' => $bankInCooldown,
            'bank_cooldown_ends_at' => $bankInCooldown ? $user->bankCooldownEndsAt() : null,
            'has_verification_method' => $hasVerificationMethod,
            'needs_verification' => $needsVerification,
            'shortfall_vnd' => $shortfall,
            'progress_percent' => $progress,
        ];
    }

    /**
     * Creates a withdrawal request with 2-tier limit enforcement, anti-abuse checks,
     * VietQR bank normalization, and immediate balance hold.
     */
    public function createWithdrawal(
        User|int $user,
        int $amountVnd,
        ?string $bankCode = null,
        ?string $bankAccountNumber = null,
        ?string $bankAccountName = null,
        ?array $confirmation = null,
        bool $saveBankInfo = false,
        ?Closure $authorize = null,
    ): Withdrawal {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        AppSetting::current();
        $created = false;

        $withdrawal = DB::transaction(function () use (
            $userId,
            $amountVnd,
            $bankCode,
            $bankAccountNumber,
            $bankAccountName,
            $confirmation,
            $authorize,
            &$created
        ): Withdrawal|DomainException {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            if ($confirmation !== null) {
                $existing = Withdrawal::query()->where('user_id', $userId)->where('idempotency_key', $confirmation['key'])->first();
                if ($existing) {
                    if ($existing->amount_vnd !== $amountVnd || $existing->bank_code !== $bankCode || $existing->bank_account_number !== $bankAccountNumber || $existing->bank_account_name !== $bankAccountName) {
                        throw new DomainException('Yêu cầu đã được sử dụng với thông tin khác.');
                    }

                    return $existing;
                }
                if ($confirmation['expires'] <= now()->timestamp) {
                    throw new DomainException('Xác nhận đã hết hạn. Vui lòng kiểm tra lại lệnh rút.');
                }
            }

            $settings = AppSetting::query()->orderBy('id')->firstOrFail();
            if (AuthPolicy::verificationRequired($lockedUser)) {
                throw new DomainException('Vui lòng liên kết Google hoặc Telegram trước khi rút tiền.');
            }
            if ($lockedUser->withdrawal_locked) {
                throw new DomainException('Tài khoản của bạn đang bị tạm khóa chức năng rút tiền. Vui lòng liên hệ CSKH.');
            }

            if ((int) $lockedUser->available_balance <= 0) {
                throw new DomainException('Số dư khả dụng hiện không đủ để tạo lệnh rút tiền.');
            }

            $hasPending = Withdrawal::query()
                ->where('user_id', $lockedUser->id)
                ->where('status', Withdrawal::STATUS_PENDING)
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw new DomainException('Bạn đang có một lệnh rút tiền chờ duyệt. Vui lòng đợi xử lý xong trước khi tạo lệnh mới.');
            }

            $paidCount = Withdrawal::query()
                ->where('user_id', $lockedUser->id)
                ->where('status', Withdrawal::STATUS_PAID)
                ->count();

            $minAmount = $paidCount === 0
                ? $lockedUser->effectiveFirstWithdrawalMinVnd($settings)
                : (int) $settings->subsequent_withdrawal_min_vnd;

            $feeVnd = $lockedUser->effectiveWithdrawalFeeVnd($settings);
            $minAmount = max(1000, $minAmount, $feeVnd + 1);
            if ($confirmation !== null && ((int) $lockedUser->available_balance < (int) $confirmation['balance'] || $confirmation['fee'] !== $feeVnd || $confirmation['minimum'] !== $minAmount)) {
                throw new DomainException('Số dư, phí hoặc hạn mức đã thay đổi. Vui lòng kiểm tra lại lệnh rút.');
            }

            if ($amountVnd < $minAmount) {
                $minFmt = number_format($minAmount, 0, ',', '.');
                $tierNote = $paidCount === 0 ? 'lần đầu' : 'các lần tiếp theo';

                throw new DomainException("Số tiền rút tối thiểu ({$tierNote}) là {$minFmt}đ.");
            }

            if ($amountVnd > (int) $lockedUser->available_balance) {
                throw new DomainException('Số tiền rút vượt quá số dư khả dụng hiện tại.');
            }

            $resolvedBankCode = $bankCode ?? $lockedUser->bank_code;
            $bank = VietnamBanks::find($resolvedBankCode);
            if ($bank === null) {
                throw new DomainException('Ngân hàng thụ hưởng không hợp lệ hoặc chưa được thiết lập.');
            }

            $resolvedAccountNo = VietnamBanks::normalizeAccountNumber((string) ($bankAccountNumber ?? $lockedUser->bank_account_number ?? ''));
            if (strlen($resolvedAccountNo) < 4 || strlen($resolvedAccountNo) > 32) {
                throw new DomainException('Số tài khoản ngân hàng không hợp lệ.');
            }

            $resolvedAccountName = VietnamBanks::normalizeAccountName((string) ($bankAccountName ?? $lockedUser->bank_account_name ?? ''));
            if (strlen($resolvedAccountName) < 2 || strlen($resolvedAccountName) > 120) {
                throw new DomainException('Vui lòng nhập đầy đủ tên chủ tài khoản ngân hàng.');
            }

            if (! $lockedUser->matchesBank($bank['code'], $resolvedAccountNo, $resolvedAccountName)) {
                throw new DomainException('Chỉ rút về tài khoản ngân hàng đã lưu.');
            }
            if ($lockedUser->bankInCooldown()) {
                throw new DomainException('Tài khoản ngân hàng mới có thể dùng từ '.($lockedUser->bankCooldownEndsAt() ?? '').'.');
            }

            $feeVnd = $lockedUser->effectiveWithdrawalFeeVnd($settings);
            $netAmountVnd = $amountVnd - $feeVnd;
            if ($netAmountVnd <= 0) {
                throw new DomainException('Số tiền thực nhận sau phí rút phải lớn hơn 0đ.');
            }

            try {
                $authorize?->__invoke($lockedUser);
            } catch (DomainException $e) {
                // Commit a failed OTP attempt. A later write failure rolls back a successful OTP consumption.
                return $e;
            }

            $prefix = $settings->sanitizedTransferPrefix();
            $withdrawal = null;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $transferCode = $prefix.random_int(1000000000, 9999999999);
                try {
                    $withdrawal = DB::transaction(fn (): Withdrawal => Withdrawal::create([
                        'user_id' => $lockedUser->id,
                        'amount_vnd' => $amountVnd,
                        'fee_vnd' => $feeVnd,
                        'net_amount_vnd' => $netAmountVnd,
                        'bank_code' => $bank['code'],
                        'bank_account_number' => $resolvedAccountNo,
                        'bank_account_name' => $resolvedAccountName,
                        'transfer_code' => $transferCode,
                        'idempotency_key' => $confirmation['key'] ?? null,
                        'status' => Withdrawal::STATUS_PENDING,
                    ]));
                    break;
                } catch (UniqueConstraintViolationException $exception) {
                    // Retry only transfer-code collisions; do not swallow other uniqueness failures.
                    if (! Withdrawal::query()->where('transfer_code', $transferCode)->lockForUpdate()->exists()) {
                        throw $exception;
                    }
                }
            }
            if (! $withdrawal instanceof Withdrawal) {
                throw new DomainException('Không thể tạo mã lệnh rút. Vui lòng thử lại.');
            }

            $this->recordLedgerEntry(
                $lockedUser,
                WalletTransaction::TYPE_WITHDRAWAL_HOLD,
                WalletTransaction::BUCKET_AVAILABLE,
                -$amountVnd,
                $withdrawal,
                "Tạm giữ rút tiền mã {$transferCode}",
                $lockedUser,
            );

            $created = true;

            return $withdrawal->fresh();
        }, 3);

        if ($withdrawal instanceof DomainException) {
            throw $withdrawal;
        }
        if ($created) {
            try {
                $this->notifyUserNewWithdrawal($withdrawal);
            } catch (Throwable $exception) {
                Log::warning('Withdrawal customer notification dispatch failed.', ['withdrawal_id' => $withdrawal->id, 'exception_class' => $exception::class]);
            }
            try {
                $this->notifyAdminsNewWithdrawal($withdrawal);
            } catch (Throwable $exception) {
                // The withdrawal and balance hold are already committed.
                Log::warning('Withdrawal notification dispatch failed.', [
                    'withdrawal_id' => $withdrawal->id,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return $withdrawal;
    }

    /**
     * Marks a pending withdrawal as paid (funds were already held on creation).
     */
    public function approveWithdrawal(Withdrawal $withdrawal, User $admin, ?string $adminNote = null): Withdrawal
    {
        /** @var Withdrawal $processed */
        $processed = DB::transaction(function () use ($withdrawal, $admin, $adminNote): Withdrawal {
            /** @var Withdrawal $locked */
            $locked = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Withdrawal::STATUS_PENDING) {
                throw new DomainException('Lệnh rút tiền này đã được xử lý trước đó.');
            }

            $locked->status = Withdrawal::STATUS_PAID;
            $locked->admin_note = $adminNote !== null && trim($adminNote) !== '' ? mb_substr(trim($adminNote), 0, 500) : null;
            $locked->processed_by = $admin->id;
            $locked->processed_at = now();
            $locked->save();

            return $locked->fresh('user');
        });

        if ($processed->user?->telegram_id && AppSetting::current()->shouldTelegramNotifyUserWithdrawal()) {
            $netFmt = number_format((int) $processed->net_amount_vnd, 0, ',', '.');
            $codeEsc = htmlspecialchars($processed->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bankEsc = htmlspecialchars($processed->bankName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            SendTelegramMessageJob::dispatch(
                $processed->user->telegram_id,
                "💸 <b>Lệnh rút tiền đã được chuyển khoản!</b>\n\n"
                ."• Mã giao dịch: <code>{$codeEsc}</code>\n"
                ."• Thực nhận: <b>{$netFmt}đ</b>\n"
                ."• Ngân hàng: {$bankEsc}\n"
                .'Vui lòng kiểm tra tài khoản ngân hàng của bạn.'
            );
        }

        return $processed;
    }

    /**
     * Rejects a pending withdrawal and refunds the full held amount back to available_balance.
     */
    public function rejectWithdrawal(Withdrawal $withdrawal, User $admin, string $reason): Withdrawal
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainException('Vui lòng nhập lý do từ chối lệnh rút tiền.');
        }

        /** @var Withdrawal $processed */
        $processed = DB::transaction(function () use ($withdrawal, $admin, $cleanReason): Withdrawal {
            User::query()->whereKey($withdrawal->user_id)->lockForUpdate()->firstOrFail();

            /** @var Withdrawal $locked */
            $locked = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Withdrawal::STATUS_PENDING) {
                throw new DomainException('Lệnh rút tiền này đã được xử lý trước đó.');
            }

            $locked->status = Withdrawal::STATUS_REJECTED;
            $locked->admin_note = mb_substr($cleanReason, 0, 500);
            $locked->processed_by = $admin->id;
            $locked->processed_at = now();
            $locked->save();

            $this->recordLedgerEntry(
                $locked->user_id,
                WalletTransaction::TYPE_WITHDRAWAL_REFUND,
                WalletTransaction::BUCKET_AVAILABLE,
                (int) $locked->amount_vnd,
                $locked,
                "Hoàn tiền lệnh rút bị từ chối #{$locked->transfer_code}: {$cleanReason}",
                $admin,
            );

            return $locked->fresh('user');
        }, 3);

        if ($processed->user?->telegram_id && AppSetting::current()->shouldTelegramNotifyUserWithdrawal()) {
            $amtFmt = number_format((int) $processed->amount_vnd, 0, ',', '.');
            $codeEsc = htmlspecialchars($processed->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $reasonEsc = htmlspecialchars($cleanReason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            SendTelegramMessageJob::dispatch(
                $processed->user->telegram_id,
                "⚠️ <b>Lệnh rút tiền bị từ chối & đã hoàn số dư</b>\n\n"
                ."• Mã giao dịch: <code>{$codeEsc}</code>\n"
                ."• Số tiền hoàn lại ví Khả dụng: <b>+{$amtFmt}đ</b>\n"
                ."• Lý do: {$reasonEsc}"
            );
        }

        return $processed;
    }

    private function notifyUserNewWithdrawal(Withdrawal $withdrawal): void
    {
        $withdrawal->loadMissing('user');
        if (! $withdrawal->user?->telegram_id || ! AppSetting::current()->shouldTelegramNotifyUserWithdrawal()) {
            return;
        }

        $code = htmlspecialchars($withdrawal->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $amount = number_format((int) $withdrawal->amount_vnd, 0, ',', '.');
        $fee = number_format((int) $withdrawal->fee_vnd, 0, ',', '.');
        $net = number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.');

        SendTelegramMessageJob::dispatch(
            $withdrawal->user->telegram_id,
            "✅ <b>Tạo lệnh rút tiền thành công</b>\n\n"
            ."Mã lệnh: <code>{$code}</code>\n"
            ."Số tiền rút: <b>{$amount}đ</b>\n"
            ."Phí giao dịch: {$fee}đ\n"
            ."Dự kiến nhận: <b>{$net}đ</b>\n"
            ."Trạng thái: <b>Chờ xử lý</b>\n\n"
            .'Hệ thống sẽ thông báo khi giao dịch được xử lý.',
            [[['text' => 'Xem ví tiền', 'url' => route('wallet.index')]]],
        )->afterCommit();
    }

    private function notifyAdminsNewWithdrawal(Withdrawal $withdrawal): void
    {
        app(AdminNotificationService::class)->send(
            'Có yêu cầu rút tiền mới',
            "Mã {$withdrawal->transfer_code} · ".number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.').'đ',
            'warning',
            route('filament.admin.resources.withdrawals.view', ['record' => $withdrawal]),
        );

        if (! AppSetting::current()->shouldTelegramNotifyAdminWithdrawal()) {
            return;
        }

        $admins = User::query()
            ->where('is_admin', true)
            ->whereNotNull('telegram_id')
            ->get(['id', 'telegram_id']);

        if ($admins->isEmpty()) {
            return;
        }

        $withdrawal->loadMissing('user');
        $userName = htmlspecialchars((string) ($withdrawal->user?->name ?? "User #{$withdrawal->user_id}"), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $netFmt = number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.');
        $codeEsc = htmlspecialchars($withdrawal->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $bankEsc = htmlspecialchars($withdrawal->bankName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $message = "🔔 <b>Có lệnh rút tiền mới cần duyệt!</b>\n\n"
            ."• Thành viên: {$userName} (<code>u{$withdrawal->user_id}</code>)\n"
            ."• Mã CK: <code>{$codeEsc}</code>\n"
            ."• Thực chuyển: <b>{$netFmt}đ</b>\n"
            ."• Ngân hàng: {$bankEsc}\n"
            .'Xem thông tin nhận tiền trong trang quản trị.';

        foreach ($admins as $admin) {
            SendTelegramMessageJob::dispatch($admin->telegram_id, $message)->afterCommit();
        }
    }
}

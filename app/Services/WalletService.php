<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Support\VietnamBanks;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class WalletService
{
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

        if (! in_array($bucket, [WalletTransaction::BUCKET_PENDING, WalletTransaction::BUCKET_AVAILABLE], true)) {
            throw new InvalidArgumentException("Loại ví không hợp lệ: {$bucket}");
        }

        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $column = $bucket === WalletTransaction::BUCKET_PENDING ? 'pending_balance' : 'available_balance';

        return DB::transaction(function () use ($userId, $type, $bucket, $column, $amountVnd, $reference, $note, $actor, $operationId): WalletTransaction {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($lockedUser);

            $before = (int) $lockedUser->{$column};
            $after = $before + $amountVnd;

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
        }, 3);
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

        $tx = $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            WalletTransaction::BUCKET_AVAILABLE,
            -$deductAmountVnd,
            $reference,
            $note,
            $actor,
        );

        if ((int) $tx->balance_after < 0) {
            $affectedUserId = (int) $tx->user_id;
            DB::afterCommit(function () use ($affectedUserId): void {
                $this->evaluateRiskAdvisory($affectedUserId, 'clawback_negative');
            });
        }

        return $tx;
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
            throw new DomainException('Số tiền điều chỉnh phải khác 0 đ.');
        }

        return $this->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_ADMIN_ADJUST,
            $bucket,
            $amountVnd,
            null,
            $reason,
            $admin,
        );
    }

    /**
     * Moves a 'ready' order's remaining cashback from pending_balance to available_balance.
     * Idempotent: returns false if order is not ready or already fully unlocked.
     */
    public function unlockOrder(CashbackOrder $order, ?User $admin = null, bool $notifyTelegram = true): bool
    {
        $telegramNotification = null;
        $hintUserId = $order->user_id !== null
            ? (int) $order->user_id
            : (int) (CashbackOrder::query()->whereKey($order->id)->value('user_id') ?? 0);
        $unlocked = false;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $retryUserId = null;
            $telegramNotification = null;

            $unlocked = DB::transaction(function () use ($order, $admin, &$telegramNotification, $notifyTelegram, $hintUserId, &$retryUserId): bool {
                /** @var User|null $lockedUser */
                $lockedUser = $hintUserId > 0 ? User::query()->whereKey($hintUserId)->lockForUpdate()->first() : null;

                /** @var CashbackOrder|null $lockedOrder */
                $lockedOrder = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->first();
                if ($lockedOrder === null || $lockedOrder->user_id === null) {
                    return false;
                }

                if ($lockedOrder->payout_status !== CashbackOrder::PAYOUT_READY) {
                    return false;
                }

                $remaining = (int) $lockedOrder->cashback_amount_vnd - (int) $lockedOrder->unlocked_amount_vnd;
                if ($remaining <= 0) {
                    return false;
                }

                if ($lockedUser === null || (int) $lockedUser->id !== (int) $lockedOrder->user_id) {
                    // Release current locks and retry with the canonical owner ID first to preserve strict parent-before-child lock order.
                    $retryUserId = (int) $lockedOrder->user_id;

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

                $lockedOrder->payout_status = CashbackOrder::PAYOUT_UNLOCKED;
                $lockedOrder->unlocked_amount_vnd = (int) $lockedOrder->cashback_amount_vnd;
                $lockedOrder->unlocked_at = now();
                $lockedOrder->save();

                $lockedUser->refresh();

                if ($notifyTelegram && MemberNotificationOutbox::configured()) {
                    app(MemberNotificationOutbox::class)->emit($lockedUser, 'wallet', $operationId, ['code' => $lockedOrder->order_id, 'amount' => $remaining]);
                } elseif ($notifyTelegram && TelegramRuntime::enabled('order_notifications_enabled') && app(MemberNotificationOutbox::class)->preferences($lockedUser)['wallet'] && $lockedUser->telegram_id) {
                    $telegramNotification = [
                        'chat_id' => $lockedUser->telegram_id,
                        'amount' => $remaining,
                        'order_id' => $lockedOrder->order_id,
                        'available' => (int) $lockedUser->available_balance,
                    ];
                }

                return true;
            }, 3);

            if ($retryUserId === null) {
                break;
            }

            $hintUserId = $retryUserId;
        }

        if ($unlocked && $notifyTelegram && $telegramNotification !== null && AppSetting::current()->shouldTelegramNotifyUserUnlock()) {
            $amtFmt = number_format($telegramNotification['amount'], 0, ',', '.');
            $availFmt = number_format($telegramNotification['available'], 0, ',', '.');
            $orderIdEsc = htmlspecialchars((string) $telegramNotification['order_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            SendTelegramMessageJob::dispatch(
                $telegramNotification['chat_id'],
                "✅ <b>Tiền hoàn đã về ví Khả dụng!</b>\n\n"
                ."• Đơn hàng: <code>{$orderIdEsc}</code>\n"
                ."• Mở khóa: <b>+{$amtFmt} đ</b>\n"
                ."• Số dư khả dụng hiện tại: <b>{$availFmt} đ</b>\n\n"
                .'Gõ /rut để tạo yêu cầu rút tiền về ngân hàng.'
            );
        }

        return $unlocked;
    }

    /**
     * Bulk-unlocks an iterable collection of CashbackOrder models.
     *
     * @param  iterable<CashbackOrder>  $orders
     * @return array{unlocked_count: int, skipped_count: int, total_unlocked_vnd: int}
     */
    public function unlockOrders(iterable $orders, ?User $admin = null, bool $notifyTelegram = true): array
    {
        $unlockedCount = 0;
        $skippedCount = 0;
        $totalUnlockedVnd = 0;

        foreach ($orders as $order) {
            $beforeUnlocked = (int) $order->unlocked_amount_vnd;
            $target = (int) $order->cashback_amount_vnd;
            if ($this->unlockOrder($order, $admin, $notifyTelegram)) {
                $unlockedCount++;
                $totalUnlockedVnd += max(0, $target - $beforeUnlocked);
            } else {
                $skippedCount++;
            }
        }

        return [
            'unlocked_count' => $unlockedCount,
            'skipped_count' => $skippedCount,
            'total_unlocked_vnd' => $totalUnlockedVnd,
        ];
    }

    /**
     * Returns 2-tier withdrawal eligibility and progress bar metrics for UI / Bot.
     *
     * @return array{
     *     can_withdraw: bool,
     *     is_first_withdrawal: bool,
     *     paid_withdrawals_count: int,
     *     min_amount_vnd: int,
     *     fee_vnd: int,
     *     available_balance: int,
     *     has_pending_withdrawal: bool,
     *     is_locked: bool,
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
            ? (int) $settings->first_withdrawal_min_vnd
            : (int) $settings->subsequent_withdrawal_min_vnd;
        $hasPending = $user->withdrawals()->where('status', Withdrawal::STATUS_PENDING)->exists();
        $available = (int) $user->available_balance;
        $fee = max(0, (int) $settings->withdrawal_fee_vnd);
        $minAmount = max(1000, $minAmount, $fee + 1);
        $isLocked = (bool) $user->withdrawal_locked;

        $needsVerification = AuthPolicy::verificationRequired($user);
        $canWithdraw = ! $needsVerification && ! $isLocked
            && ! $hasPending
            && $available > 0
            && $available >= $minAmount
            && ($available - $fee) > 0;

        $shortfall = max(0, $minAmount - $available);
        $progress = $minAmount > 0
            ? (int) min(100, floor(max(0, $available) * 100 / $minAmount))
            : 100;

        return [
            'can_withdraw' => $canWithdraw,
            'is_first_withdrawal' => $isFirst,
            'paid_withdrawals_count' => $paidCount,
            'min_amount_vnd' => $minAmount,
            'fee_vnd' => $fee,
            'available_balance' => $available,
            'has_pending_withdrawal' => $hasPending,
            'is_locked' => $isLocked,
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
            CanonicalAccount::assertActive($lockedUser);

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

            if (! TelegramRuntime::withdrawalAvailable()) {
                throw new DomainException('Chức năng rút tiền đang bảo trì.');
            }
            if (app()->isProduction() && ! app(LedgerIntegrity::class)->matches($lockedUser)) {
                throw new DomainException('Số dư cần đối chiếu. Vui lòng liên hệ hỗ trợ trước khi rút tiền.');
            }
            if (app()->isProduction() && ($authorize === null || $confirmation === null || ! $lockedUser->email || ! $lockedUser->email_verified_at)) {
                throw new DomainException('Cần xác minh email và OTP cho lệnh rút.');
            }
            $settings = AppSetting::query()->orderBy('id')->sharedLock()->firstOrFail();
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
                ? (int) $settings->first_withdrawal_min_vnd
                : (int) $settings->subsequent_withdrawal_min_vnd;

            $feeVnd = max(0, (int) $settings->withdrawal_fee_vnd);
            $minAmount = max(1000, $minAmount, $feeVnd + 1);
            if ($confirmation !== null && ($confirmation['balance'] !== (int) $lockedUser->available_balance || $confirmation['fee'] !== $feeVnd || $confirmation['minimum'] !== $minAmount)) {
                throw new DomainException('Số dư, phí hoặc hạn mức đã thay đổi. Vui lòng kiểm tra lại lệnh rút.');
            }

            if ($amountVnd < $minAmount) {
                $minFmt = number_format($minAmount, 0, ',', '.');
                $tierNote = $paidCount === 0 ? 'lần đầu' : 'các lần tiếp theo';

                throw new DomainException("Số tiền rút tối thiểu ({$tierNote}) là {$minFmt} đ.");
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

            $feeVnd = max(0, (int) $settings->withdrawal_fee_vnd);
            $netAmountVnd = $amountVnd - $feeVnd;
            if ($netAmountVnd <= 0) {
                throw new DomainException('Số tiền thực nhận sau phí rút phải lớn hơn 0 đ.');
            }

            try {
                $authorize?->__invoke($lockedUser);
                if (app()->isProduction() && ! WithdrawalOtpChallenge::query()->where('user_id', $lockedUser->id)->where('idempotency_key', $confirmation['key'])->where('channel', 'email')->whereNotNull('delivered_at')->whereNotNull('consumed_at')->exists()) {
                    throw new DomainException('Cần xác thực OTP email trước khi rút tiền.');
                }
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

            if (MemberNotificationOutbox::configured()) {
                app(MemberNotificationOutbox::class)->emit($lockedUser, 'withdrawal_pending', (string) $withdrawal->id, ['code' => $withdrawal->transfer_code, 'amount' => $amountVnd]);
            }
            $created = true;

            return $withdrawal->fresh();
        }, 3);

        if ($withdrawal instanceof DomainException) {
            throw $withdrawal;
        }
        if ($created) {
            try {
                if (! MemberNotificationOutbox::configured()) {
                    $this->notifyUserNewWithdrawal($withdrawal);
                }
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
            $this->evaluateRiskAdvisory((int) $withdrawal->user_id, 'withdrawal_created');
        }

        return $withdrawal;
    }

    /**
     * Marks a pending withdrawal as paid (funds were already held on creation).
     */
    public function approveWithdrawal(Withdrawal $withdrawal, User $admin, ?string $adminNote = null): Withdrawal
    {
        $hintUserId = (int) ($withdrawal->user_id ?: (Withdrawal::query()->whereKey($withdrawal->id)->value('user_id') ?? 0));
        $processed = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $retryUserId = null;

            /** @var Withdrawal|null $processed */
            $processed = DB::transaction(function () use ($withdrawal, $admin, $adminNote, $hintUserId, &$retryUserId): ?Withdrawal {
                /** @var User|null $lockedUser */
                $lockedUser = $hintUserId > 0 ? User::query()->whereKey($hintUserId)->lockForUpdate()->first() : null;

                /** @var Withdrawal $locked */
                $locked = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== Withdrawal::STATUS_PENDING) {
                    throw new DomainException('Lệnh rút tiền này đã được xử lý trước đó.');
                }

                if ($lockedUser === null || (int) $lockedUser->id !== (int) $locked->user_id) {
                    $retryUserId = (int) $locked->user_id;

                    return null;
                }

                $locked->status = Withdrawal::STATUS_PAID;
                $locked->admin_note = $adminNote !== null && trim($adminNote) !== '' ? mb_substr(trim($adminNote), 0, 500) : null;
                $locked->processed_by = $admin->id;
                $locked->processed_at = now();
                $locked->save();

                if (MemberNotificationOutbox::configured()) {
                    app(MemberNotificationOutbox::class)->emit($lockedUser, 'withdrawal_paid', (string) $locked->id, ['code' => $locked->transfer_code, 'amount' => (int) $locked->net_amount_vnd]);
                }

                return $locked->fresh('user');
            }, 3);

            if ($retryUserId === null) {
                break;
            }

            $hintUserId = $retryUserId;
        }

        if (! $processed instanceof Withdrawal) {
            throw new DomainException('Không thể xác định chủ sở hữu lệnh rút tiền.');
        }

        if (! MemberNotificationOutbox::configured() && $processed->user?->telegram_id && AppSetting::current()->shouldTelegramNotifyUserWithdrawal()) {
            $netFmt = number_format((int) $processed->net_amount_vnd, 0, ',', '.');
            $codeEsc = htmlspecialchars($processed->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bankEsc = htmlspecialchars($processed->bankName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            SendTelegramMessageJob::dispatch(
                $processed->user->telegram_id,
                "💸 <b>Lệnh rút tiền đã được chuyển khoản!</b>\n\n"
                ."• Mã giao dịch: <code>{$codeEsc}</code>\n"
                ."• Thực nhận: <b>{$netFmt} đ</b>\n"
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

        $hintUserId = (int) ($withdrawal->user_id ?: (Withdrawal::query()->whereKey($withdrawal->id)->value('user_id') ?? 0));
        $processed = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $retryUserId = null;

            /** @var Withdrawal|null $processed */
            $processed = DB::transaction(function () use ($withdrawal, $admin, $cleanReason, $hintUserId, &$retryUserId): ?Withdrawal {
                /** @var User|null $lockedUser */
                $lockedUser = $hintUserId > 0 ? User::query()->whereKey($hintUserId)->lockForUpdate()->first() : null;

                /** @var Withdrawal $locked */
                $locked = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== Withdrawal::STATUS_PENDING) {
                    throw new DomainException('Lệnh rút tiền này đã được xử lý trước đó.');
                }

                if ($lockedUser === null || (int) $lockedUser->id !== (int) $locked->user_id) {
                    $retryUserId = (int) $locked->user_id;

                    return null;
                }

                $locked->status = Withdrawal::STATUS_REJECTED;
                $locked->admin_note = mb_substr($cleanReason, 0, 500);
                $locked->processed_by = $admin->id;
                $locked->processed_at = now();
                $locked->save();

                $this->recordLedgerEntry(
                    $lockedUser,
                    WalletTransaction::TYPE_WITHDRAWAL_REFUND,
                    WalletTransaction::BUCKET_AVAILABLE,
                    (int) $locked->amount_vnd,
                    $locked,
                    "Hoàn tiền lệnh rút bị từ chối #{$locked->transfer_code}: {$cleanReason}",
                    $admin,
                );

                if (MemberNotificationOutbox::configured()) {
                    app(MemberNotificationOutbox::class)->emit($lockedUser, 'withdrawal_rejected', (string) $locked->id, ['code' => $locked->transfer_code, 'amount' => (int) $locked->amount_vnd]);
                }

                return $locked->fresh('user');
            }, 3);

            if ($retryUserId === null) {
                break;
            }

            $hintUserId = $retryUserId;
        }

        if (! $processed instanceof Withdrawal) {
            throw new DomainException('Không thể xác định chủ sở hữu lệnh rút tiền.');
        }

        if (! MemberNotificationOutbox::configured() && $processed->user?->telegram_id && AppSetting::current()->shouldTelegramNotifyUserWithdrawal()) {
            $amtFmt = number_format((int) $processed->amount_vnd, 0, ',', '.');
            $codeEsc = htmlspecialchars($processed->transfer_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $reasonEsc = htmlspecialchars($cleanReason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            SendTelegramMessageJob::dispatch(
                $processed->user->telegram_id,
                "⚠️ <b>Lệnh rút tiền bị từ chối & đã hoàn số dư</b>\n\n"
                ."• Mã giao dịch: <code>{$codeEsc}</code>\n"
                ."• Số tiền hoàn lại ví Khả dụng: <b>+{$amtFmt} đ</b>\n"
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
            ."Số tiền rút: <b>{$amount} đ</b>\n"
            ."Phí giao dịch: {$fee} đ\n"
            ."Dự kiến nhận: <b>{$net} đ</b>\n"
            ."Trạng thái: <b>Chờ xử lý</b>\n\n"
            .'Hệ thống sẽ thông báo khi giao dịch được xử lý.',
            [[['text' => 'Xem ví tiền', 'url' => route('wallet.index')]]],
        )->afterCommit();
    }

    private function notifyAdminsNewWithdrawal(Withdrawal $withdrawal): void
    {
        app(AdminNotificationService::class)->send(
            'Có yêu cầu rút tiền mới',
            "Mã {$withdrawal->transfer_code} · ".number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.').' đ',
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
            ."• Thực chuyển: <b>{$netFmt} đ</b>\n"
            ."• Ngân hàng: {$bankEsc}\n"
            .'Xem thông tin nhận tiền trong trang quản trị.';

        foreach ($admins as $admin) {
            SendTelegramMessageJob::dispatch($admin->telegram_id, $message)->afterCommit();
        }
    }

    private function evaluateRiskAdvisory(int $userId, string $trigger): void
    {
        try {
            $freshUser = User::query()->find($userId);
            if ($freshUser === null) {
                return;
            }
            $engine = app(MemberRiskEngine::class);
            if (method_exists($engine, 'evaluateSafely')) {
                $engine->evaluateSafely($freshUser, $trigger);
            } else {
                $engine->evaluateUser($freshUser);
            }
        } catch (Throwable $exception) {
            Log::warning('Advisory risk evaluation failed.', [
                'user_id' => $userId,
                'trigger' => $trigger,
                'exception_class' => $exception::class,
            ]);
        }
    }
}

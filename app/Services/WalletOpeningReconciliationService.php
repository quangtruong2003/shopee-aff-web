<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletOpeningReconciliation;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class WalletOpeningReconciliationService
{
    public const MODE_REVERSE_TEST = 'reverse-test-balance';

    public const MODE_RETAIN_LIABILITY = 'retain-liability';

    public function __construct(
        private readonly WalletService $walletService,
        private readonly LedgerIntegrity $integrity,
    ) {}

    /**
     * Audits or applies a pre-ledger opening-balance reconciliation without mutating historical ledger rows.
     *
     * @return array<string, mixed>
     */
    public function reconcile(
        int $userId,
        string $bucket,
        string $mode,
        int $expectedOpening,
        string $operationId,
        string $actorLabel,
        string $reason,
        ?int $approvedBy = null,
        bool $apply = false,
    ): array {
        if (! Schema::hasTable('wallet_opening_reconciliations')) {
            throw new DomainException('Bảng wallet_opening_reconciliations chưa tồn tại. Hãy chạy migration trước.');
        }

        if (! in_array($bucket, [WalletTransaction::BUCKET_AVAILABLE, WalletTransaction::BUCKET_PENDING], true)) {
            throw new DomainException("Loại ví không hợp lệ: {$bucket}.");
        }

        if (! in_array($mode, [self::MODE_REVERSE_TEST, self::MODE_RETAIN_LIABILITY], true)) {
            throw new DomainException("Chế độ đối soát không hợp lệ: {$mode}.");
        }

        if ($expectedOpening === 0) {
            throw new DomainException('expected_opening phải khác 0.');
        }

        if (! Str::isUuid($operationId)) {
            throw new DomainException('operation_id phải là UUID hợp lệ.');
        }

        $cleanActor = trim($actorLabel);
        $cleanReason = trim($reason);
        if (mb_strlen($cleanActor) < 3 || mb_strlen($cleanActor) > 120) {
            throw new DomainException('actor phải dài từ 3 đến 120 ký tự.');
        }
        if (mb_strlen($cleanReason) < 15 || mb_strlen($cleanReason) > 500) {
            throw new DomainException('reason phải dài từ 15 đến 500 ký tự.');
        }

        $classification = $mode === self::MODE_REVERSE_TEST
            ? WalletOpeningReconciliation::CLASSIFICATION_SYNTHETIC_TEST
            : WalletOpeningReconciliation::CLASSIFICATION_VALID_LIABILITY;
        $disposition = $mode === self::MODE_REVERSE_TEST
            ? WalletOpeningReconciliation::DISPOSITION_REVERSED
            : WalletOpeningReconciliation::DISPOSITION_RETAINED;

        if ($apply && $approvedBy === null) {
            throw new DomainException('Cần truyền --approved-by (ID quản trị viên hợp lệ) khi áp dụng đối soát.');
        }

        $approver = null;
        if ($approvedBy !== null) {
            $approver = User::query()->whereKey($approvedBy)->where('is_admin', true)->first();
            if ($approver === null) {
                throw new DomainException('approved_by phải là quản trị viên hợp lệ.');
            }
        }

        return DB::transaction(function () use (
            $userId,
            $bucket,
            $mode,
            $expectedOpening,
            $operationId,
            $cleanActor,
            $cleanReason,
            $classification,
            $disposition,
            $approver,
            $apply
        ): array {
            /** @var User $user */
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if (class_exists(CanonicalAccount::class)) {
                CanonicalAccount::assertActive($user);
            }

            $existingByOp = WalletOpeningReconciliation::query()
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();

            if ($existingByOp !== null) {
                if ((int) $existingByOp->user_id !== $user->id
                    || $existingByOp->balance_bucket !== $bucket
                    || $existingByOp->classification !== $classification
                    || $existingByOp->disposition !== $disposition
                    || (int) $existingByOp->opening_balance_vnd !== $expectedOpening) {
                    throw new DomainException('operation_id đã được sử dụng với tham số đối soát khác.');
                }

                return [
                    'status' => 'already_reconciled',
                    'apply' => $apply,
                    'user_id' => $user->id,
                    'bucket' => $bucket,
                    'mode' => $mode,
                    'operation_id' => $operationId,
                    'reconciliation_id' => $existingByOp->id,
                    'opening_balance_vnd' => (int) $existingByOp->opening_balance_vnd,
                    'anchor_transaction_id' => (int) $existingByOp->anchor_transaction_id,
                    'reversing_transaction_id' => $existingByOp->reversing_transaction_id !== null ? (int) $existingByOp->reversing_transaction_id : null,
                    'post_balance_vnd' => (int) $user->{$bucket.'_balance'},
                    'ledger_matches' => $this->integrity->matches($user),
                    'global_mismatched_count' => $this->integrity->mismatchedCount(),
                ];
            }

            $existingBucket = WalletOpeningReconciliation::query()
                ->where('user_id', $user->id)
                ->where('balance_bucket', $bucket)
                ->lockForUpdate()
                ->exists();

            if ($existingBucket) {
                throw new DomainException('Tài khoản và loại ví này đã có bản ghi đối soát đầu kỳ.');
            }

            $hasPendingWithdrawal = Withdrawal::query()
                ->where('user_id', $user->id)
                ->where('status', Withdrawal::STATUS_PENDING)
                ->lockForUpdate()
                ->exists();

            if ($hasPendingWithdrawal) {
                throw new DomainException('Không thể đối soát khi thành viên đang có lệnh rút tiền chờ duyệt.');
            }

            $txs = DB::table('wallet_transactions')
                ->where('user_id', $user->id)
                ->where('balance_bucket', $bucket)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'amount_vnd', 'balance_before', 'balance_after']);

            if ($txs->isEmpty()) {
                throw new DomainException('Cần ít nhất một giao dịch sổ cái để gắn mốc số dư đầu kỳ.');
            }

            $firstTx = $txs->first();
            $lastTx = $txs->last();
            $opening = (int) $firstTx->balance_before;

            if ($opening === 0) {
                throw new DomainException('Giao dịch đầu tiên bắt đầu từ 0; không có số dư tiền sổ cái cần neo.');
            }

            if ($opening !== $expectedOpening) {
                throw new DomainException("Số dư đầu kỳ thực tế ({$opening}) không khớp expected_opening ({$expectedOpening}).");
            }

            $running = $opening;
            $ledgerNetBefore = 0;
            foreach ($txs as $tx) {
                if ((int) $tx->balance_before !== $running || (int) $tx->balance_after !== $running + (int) $tx->amount_vnd) {
                    throw new DomainException("Phát hiện đứt chuỗi sổ cái tại giao dịch #{$tx->id}; không thể neo số dư đầu kỳ.");
                }
                $running = (int) $tx->balance_after;
                $ledgerNetBefore += (int) $tx->amount_vnd;
            }

            $preBalance = (int) $user->{$bucket.'_balance'};
            if ($running !== $preBalance || ($preBalance - $ledgerNetBefore) !== $opening) {
                throw new DomainException('Số dư hiện tại không khớp chuỗi giao dịch từ số dư đầu kỳ.');
            }

            if ($mode === self::MODE_REVERSE_TEST && ($opening <= 0 || $preBalance < $opening)) {
                throw new DomainException('Không thể thu hồi số dư thử nghiệm vì số dư hiện tại nhỏ hơn số dư đầu kỳ.');
            }

            $postBalance = $mode === self::MODE_REVERSE_TEST ? $preBalance - $opening : $preBalance;
            $ledgerNetAfter = $mode === self::MODE_REVERSE_TEST ? $ledgerNetBefore - $opening : $ledgerNetBefore;
            $conservationDelta = ($opening + $ledgerNetAfter) - $postBalance;

            if (! $apply) {
                return [
                    'status' => 'dry_run',
                    'apply' => false,
                    'user_id' => $user->id,
                    'bucket' => $bucket,
                    'mode' => $mode,
                    'classification' => $classification,
                    'disposition' => $disposition,
                    'operation_id' => $operationId,
                    'opening_balance_vnd' => $opening,
                    'anchor_transaction_id' => (int) $firstTx->id,
                    'last_transaction_id' => (int) $lastTx->id,
                    'tx_count_before' => $txs->count(),
                    'pre_balance_vnd' => $preBalance,
                    'post_balance_vnd' => $postBalance,
                    'ledger_net_before_vnd' => $ledgerNetBefore,
                    'ledger_net_after_vnd' => $ledgerNetAfter,
                    'conservation_delta_vnd' => $conservationDelta,
                ];
            }

            $reversingTx = null;
            if ($mode === self::MODE_REVERSE_TEST) {
                $reversingTx = $this->walletService->recordLedgerEntry(
                    $user,
                    WalletTransaction::TYPE_ADMIN_ADJUST,
                    $bucket,
                    -$opening,
                    null,
                    'Đối soát thu hồi số dư thử nghiệm tiền sổ cái: '.$cleanReason,
                    $approver,
                    $operationId,
                );
            }

            $now = now();
            $evidence = [
                'pre_balance_vnd' => $preBalance,
                'post_balance_vnd' => $postBalance,
                'tx_count_before' => $txs->count(),
                'tx_count_after' => $txs->count() + ($reversingTx !== null ? 1 : 0),
                'first_tx_id' => (int) $firstTx->id,
                'last_tx_id_after' => $reversingTx !== null ? (int) $reversingTx->id : (int) $lastTx->id,
                'ledger_net_before_vnd' => $ledgerNetBefore,
                'ledger_net_after_vnd' => $ledgerNetAfter,
                'conservation_delta_vnd' => $conservationDelta,
            ];

            $reconciliation = WalletOpeningReconciliation::create([
                'user_id' => $user->id,
                'balance_bucket' => $bucket,
                'opening_balance_vnd' => $opening,
                'anchor_transaction_id' => (int) $firstTx->id,
                'classification' => $classification,
                'disposition' => $disposition,
                'reversing_transaction_id' => $reversingTx?->id,
                'operation_id' => $operationId,
                'reason' => $cleanReason,
                'approved_by' => $approver?->id,
                'actor_label' => $cleanActor,
                'approved_at' => $now,
                'evidence_json' => $evidence,
                'created_at' => $now,
            ]);

            if ($approver !== null && Schema::hasTable('telegram_operations_audit')) {
                DB::table('telegram_operations_audit')->insert([
                    'actor_id' => $approver->id,
                    'action' => 'wallet_opening_reconciled',
                    'subject' => "user:{$user->id}:{$bucket}",
                    'reason' => mb_substr("{$mode} | {$cleanActor} | {$cleanReason}", 0, 500),
                    'created_at' => $now,
                ]);
            }

            $freshUser = $user->fresh();
            if ((int) $freshUser->{$bucket.'_balance'} !== $postBalance || ! $this->integrity->matchesBucket($freshUser, $bucket)) {
                throw new DomainException('Kiểm tra bảo toàn sổ cái sau đối soát không đạt. Đã hoàn tác giao dịch.');
            }

            return [
                'status' => 'reconciled',
                'apply' => true,
                'user_id' => $user->id,
                'bucket' => $bucket,
                'mode' => $mode,
                'classification' => $classification,
                'disposition' => $disposition,
                'operation_id' => $operationId,
                'reconciliation_id' => $reconciliation->id,
                'opening_balance_vnd' => $opening,
                'anchor_transaction_id' => (int) $firstTx->id,
                'reversing_transaction_id' => $reversingTx?->id,
                'pre_balance_vnd' => $preBalance,
                'post_balance_vnd' => (int) $freshUser->{$bucket.'_balance'},
                'conservation_delta_vnd' => $conservationDelta,
                'bucket_ledger_matches' => true,
                'ledger_matches' => $this->integrity->matches($freshUser),
                'global_mismatched_count' => $this->integrity->mismatchedCount(),
            ];
        }, 3);
    }
}

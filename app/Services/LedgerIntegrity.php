<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletOpeningReconciliation;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LedgerIntegrity
{
    // Caller holds the member row lock for financial mutations. Financial
    // rows remain immutable; discrepancies must be reviewed, never repaired here.
    public function matches(User $user): bool
    {
        $hasReconciliationTable = Schema::hasTable('wallet_opening_reconciliations');

        foreach (['available', 'pending'] as $bucket) {
            if (! $this->matchesBucketInternal($user, $bucket, $hasReconciliationTable)) {
                return false;
            }
        }

        return true;
    }

    public function matchesBucket(User $user, string $bucket): bool
    {
        if (! in_array($bucket, ['available', 'pending'], true)) {
            return false;
        }

        return $this->matchesBucketInternal($user, $bucket, Schema::hasTable('wallet_opening_reconciliations'));
    }

    private function matchesBucketInternal(User $user, string $bucket, bool $hasReconciliationTable): bool
    {
        $anchor = $hasReconciliationTable
            ? DB::table('wallet_opening_reconciliations')
                ->where('user_id', $user->id)
                ->where('balance_bucket', $bucket)
                ->first()
            : null;

        if ($anchor !== null) {
            if (! $this->anchorStructureValid($user, $bucket, $anchor)) {
                return false;
            }
            $running = (int) $anchor->opening_balance_vnd;
        } else {
            $running = 0;
        }

        $sawFirst = false;
        $entries = DB::table('wallet_transactions')
            ->where('user_id', $user->id)
            ->where('balance_bucket', $bucket)
            ->select('id', 'amount_vnd', 'balance_before', 'balance_after')
            ->lazyById(500);

        foreach ($entries as $entry) {
            if (! $sawFirst) {
                $sawFirst = true;
                if ($anchor !== null && ((int) $entry->id !== (int) $anchor->anchor_transaction_id || (int) $entry->balance_before !== (int) $anchor->opening_balance_vnd)) {
                    return false;
                }
            }
            if ((int) $entry->balance_before !== $running || (int) $entry->balance_after !== $running + (int) $entry->amount_vnd) {
                return false;
            }
            $running = (int) $entry->balance_after;
        }

        if ($anchor !== null && ! $sawFirst) {
            return false;
        }

        return $running === (int) $user->{$bucket.'_balance'};
    }

    public function mismatchedCount(): int
    {
        // Aggregate-only preflight; never print member identities or balances.
        $hasReconciliationTable = Schema::hasTable('wallet_opening_reconciliations');
        $mismatchedIds = [];

        if ($hasReconciliationTable) {
            $rows = DB::select("SELECT u.id FROM users u
                LEFT JOIN (
                    SELECT user_id,
                        SUM(CASE WHEN balance_bucket='available' THEN amount_vnd ELSE 0 END) AS av,
                        SUM(CASE WHEN balance_bucket='pending' THEN amount_vnd ELSE 0 END) AS pe
                    FROM wallet_transactions
                    GROUP BY user_id
                ) l ON l.user_id = u.id
                LEFT JOIN (
                    SELECT user_id,
                        SUM(CASE WHEN balance_bucket='available' THEN opening_balance_vnd ELSE 0 END) AS av,
                        SUM(CASE WHEN balance_bucket='pending' THEN opening_balance_vnd ELSE 0 END) AS pe
                    FROM wallet_opening_reconciliations
                    GROUP BY user_id
                ) a ON a.user_id = u.id
                WHERE u.available_balance <> (COALESCE(a.av, 0) + COALESCE(l.av, 0))
                   OR u.pending_balance <> (COALESCE(a.pe, 0) + COALESCE(l.pe, 0))");
        } else {
            $rows = DB::select("SELECT u.id FROM users u
                LEFT JOIN (
                    SELECT user_id,
                        SUM(CASE WHEN balance_bucket='available' THEN amount_vnd ELSE 0 END) AS av,
                        SUM(CASE WHEN balance_bucket='pending' THEN amount_vnd ELSE 0 END) AS pe
                    FROM wallet_transactions
                    GROUP BY user_id
                ) l ON l.user_id = u.id
                WHERE u.available_balance <> COALESCE(l.av, 0)
                   OR u.pending_balance <> COALESCE(l.pe, 0)");
        }

        foreach ($rows as $row) {
            $mismatchedIds[(int) $row->id] = true;
        }

        // Pass 2: verify full running-balance chain continuity for every user with ledger or anchor records.
        User::query()
            ->where(function ($query) use ($hasReconciliationTable): void {
                $query->whereExists(function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('wallet_transactions')
                        ->whereColumn('wallet_transactions.user_id', 'users.id');
                });
                if ($hasReconciliationTable) {
                    $query->orWhereExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('wallet_opening_reconciliations')
                            ->whereColumn('wallet_opening_reconciliations.user_id', 'users.id');
                    });
                }
            })
            ->select(['id', 'available_balance', 'pending_balance'])
            ->chunkById(200, function ($users) use (&$mismatchedIds): void {
                foreach ($users as $user) {
                    $userId = (int) $user->id;
                    if (isset($mismatchedIds[$userId])) {
                        continue;
                    }
                    if (! $this->matches($user)) {
                        $mismatchedIds[$userId] = true;
                    }
                }
            });

        return count($mismatchedIds);
    }

    private function anchorStructureValid(User $user, string $bucket, object $anchor): bool
    {
        $opening = (int) $anchor->opening_balance_vnd;
        if ($opening === 0) {
            return false;
        }

        if ($anchor->disposition === WalletOpeningReconciliation::DISPOSITION_REVERSED) {
            if ($anchor->reversing_transaction_id === null) {
                return false;
            }
            $reversing = DB::table('wallet_transactions')
                ->where('id', $anchor->reversing_transaction_id)
                ->where('user_id', $user->id)
                ->where('balance_bucket', $bucket)
                ->first(['id', 'type', 'amount_vnd', 'operation_id']);

            return $reversing !== null
                && (int) $reversing->id > (int) $anchor->anchor_transaction_id
                && (string) $reversing->type === WalletTransaction::TYPE_ADMIN_ADJUST
                && (int) $reversing->amount_vnd === -$opening
                && (string) $reversing->operation_id === (string) $anchor->operation_id;
        }

        if ($anchor->disposition === WalletOpeningReconciliation::DISPOSITION_RETAINED) {
            return $anchor->reversing_transaction_id === null;
        }

        return false;
    }
}

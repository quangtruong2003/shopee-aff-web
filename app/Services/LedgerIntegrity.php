<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class LedgerIntegrity
{
    // Caller holds the member row lock for financial mutations. Financial
    // rows remain immutable; discrepancies must be reviewed, never repaired here.
    public function matches(User $user): bool
    {
        foreach (['available', 'pending'] as $bucket) {
            $running = 0;
            $entries = DB::table('wallet_transactions')->where('user_id', $user->id)
                ->where('balance_bucket', $bucket)->select('id', 'amount_vnd', 'balance_before', 'balance_after')->lazyById(500);
            foreach ($entries as $entry) {
                if ((int) $entry->balance_before !== $running || (int) $entry->balance_after !== $running + (int) $entry->amount_vnd) {
                    return false;
                }
                $running = (int) $entry->balance_after;
            }
            if ($running !== (int) $user->{$bucket.'_balance'}) {
                return false;
            }
        }

        return true;
    }

    public function mismatchedCount(): int
    {
        // Aggregate-only preflight; never print member identities or balances.
        return (int) DB::selectOne("SELECT COUNT(*) AS n FROM users u LEFT JOIN (
            SELECT user_id, SUM(CASE WHEN balance_bucket='available' THEN amount_vnd ELSE 0 END) AS av,
            SUM(CASE WHEN balance_bucket='pending' THEN amount_vnd ELSE 0 END) AS pe FROM wallet_transactions GROUP BY user_id
        ) l ON l.user_id=u.id WHERE u.available_balance<>COALESCE(l.av,0) OR u.pending_balance<>COALESCE(l.pe,0)")->n;
    }
}

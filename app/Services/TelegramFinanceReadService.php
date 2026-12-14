<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Support\VietnamBanks;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class TelegramFinanceReadService
{
    public function __construct(private OrderHistoryService $orders, private WalletHistoryService $history) {}

    public function wallet(User $user): array
    {
        // One SQL statement gives balances and the pending withdrawal total
        // from the same database snapshot, without caching financial values.
        $current = $this->history->balanceSnapshot($user);

        return [
            'balances' => ['available' => (int) $current->available_balance, 'pending' => (int) $current->pending_balance, 'held' => (int) $current->held_balance],
            'bank' => $current->hasBankInfo() ? ['name' => VietnamBanks::labelFor($current->bank_code), 'number' => WalletHistoryService::mask($current->bank_account_number)] : null,
            'last_reconciled_at' => $this->lastReconciledAt(),
        ];
    }

    public function orders(User $user, Request $request, int $perPage = 10): array
    {
        return DB::transaction(function () use ($user, $request, $perPage): array {
            $filters = $this->orders->filters($request);
            $counts = $this->orders->counts($user);
            $page = $this->orders->groups($user, $filters)->paginate($perPage, ['*'], 'page', max(1, $request->integer('page', 1)));
            $items = $this->orders->items($user, $page->pluck('order_id')->all());
            $groups = $page->getCollection()->map(function ($group) use ($items): array {
                $rows = $items->get($group->order_id, collect());
                $statuses = $rows->pluck('payout_status')->unique()->values();
                $first = $rows->first();

                return [
                    'order_id' => $group->order_id, 'item_count' => $rows->count(),
                    'name' => $first?->item_name ?: 'Sản phẩm Shopee',
                    'statuses' => $statuses->map(fn ($status) => ['status' => $status, 'label' => OrderHistoryService::TABS[$status] ?? 'Chưa xác định'])->all(),
                    'cashback' => (int) $rows->sum('cashback_amount_vnd'),
                    'remaining' => (int) $rows->sum('remaining'),
                    'ordered_at' => $rows->max('ordered_at')?->toIso8601String(),
                ];
            })->values()->all();

            return [
                ...$this->page($page, $groups), 'counts' => $counts, 'summary' => $this->orders->summary($user, $counts),
                'last_reconciled_at' => $this->lastReconciledAt(),
            ];
        });
    }

    public function order(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $rows = $this->orders->items($user, [$code], true)->get($code);
            abort_if(! $rows || $rows->isEmpty(), 404);

            return [
                'order_id' => $code,
                'items' => $rows->map(fn (CashbackOrder $item): array => [
                    'id' => $item->id, 'name' => $item->item_name ?: 'Sản phẩm Shopee',
                    'status' => $item->payout_status, 'status_label' => OrderHistoryService::TABS[$item->payout_status] ?? 'Chưa xác định',
                    'order_amount' => (int) $item->order_amount_vnd, 'cashback' => (int) $item->cashback_amount_vnd,
                    'remaining' => (int) $item->remaining, 'unlocked' => (int) $item->unlocked_amount_vnd,
                    'credited_total' => $item->credited_total, 'deducted_total' => $item->deducted_total,
                    'ordered_at' => $item->ordered_at?->toIso8601String(), 'unlocked_at' => $item->unlocked_at?->toIso8601String(),
                ])->values()->all(),
                'last_reconciled_at' => $this->lastReconciledAt(),
            ];
        });
    }

    public function ledger(User $user, Request $request): array
    {
        return DB::transaction(function () use ($user, $request): array {
            $filters = $this->history->filters($request);
            $data = $this->history->history($user, $filters);
            if ($filters['tab'] === 'withdrawals') {
                $page = $data['withdrawals'];

                return $this->page($page, $page->getCollection()->map(fn (Withdrawal $row) => $this->withdrawalData($row))->all());
            }

            $page = $data['transactions'];
            $items = $page->getCollection()->map(function (WalletTransaction $tx) use ($data): array {
                $paired = ($tx->operation_id !== null && in_array($tx->operation_id, $data['pairIds'], true)) || in_array($tx->id, $data['legacyIds'], true);

                return $this->transactionData($tx, $data['references'][$tx->id] ?? null, $paired);
            })->all();

            return $this->page($page, $items);
        });
    }

    public function transaction(User $user, int $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $data = $this->history->detail($user, $id);

            return [
                'item' => $this->transactionData($data['transaction'], $data['references'][$id] ?? null, $data['entries']->count() > 1),
                'entries' => $data['entries']->map(fn (WalletTransaction $tx) => $this->transactionData($tx, $data['references'][$tx->id] ?? null, false))->values()->all(),
            ];
        });
    }

    public function withdrawal(User $user, int $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $row = $user->withdrawals()->findOrFail($id);
            $refund = WalletTransaction::query()->whereIn('user_id', CanonicalAccount::ledgerOwners($user))->where('reference_type', $row->getMorphClass())->where('reference_id', $row->id)
                ->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)->sum('amount_vnd');

            return ['item' => $this->withdrawalData($row), 'refund' => (int) $refund];
        });
    }

    private function transactionData(WalletTransaction $tx, ?string $reference, bool $paired): array
    {
        // Notes and internal actor/reference identifiers are intentionally not serialized.
        return [
            'id' => $tx->id, 'type' => $tx->type, 'label' => WalletHistoryService::TYPES[$tx->type] ?? 'Giao dịch ví',
            'wallet_member' => 'u'.$tx->user_id,
            'bucket' => $tx->balance_bucket, 'amount' => (int) $tx->amount_vnd,
            'before' => (int) $tx->balance_before, 'after' => (int) $tx->balance_after,
            'is_transfer' => $paired, 'reference' => $reference, 'created_at' => $tx->created_at?->toIso8601String(),
        ];
    }

    private function withdrawalData(Withdrawal $row): array
    {
        return [
            'id' => $row->id, 'code' => $row->transfer_code, 'status' => $row->status,
            'label' => WalletHistoryService::STATUSES[$row->status] ?? 'Chưa xác định',
            'amount' => (int) $row->amount_vnd, 'fee' => (int) $row->fee_vnd, 'net' => (int) $row->net_amount_vnd,
            'bank' => $row->bankName(), 'number' => WalletHistoryService::mask($row->bank_account_number),
            'created_at' => $row->created_at?->toIso8601String(), 'processed_at' => $row->processed_at?->toIso8601String(),
        ];
    }

    private function lastReconciledAt(): ?string
    {
        return AppSetting::query()->orderBy('id')->first(['last_reconciled_at'])?->last_reconciled_at?->toIso8601String();
    }

    private function page(LengthAwarePaginator $page, array $items): array
    {
        return ['items' => $items, 'page' => $page->currentPage(), 'total' => $page->total(), 'has_more' => $page->hasMorePages()];
    }
}

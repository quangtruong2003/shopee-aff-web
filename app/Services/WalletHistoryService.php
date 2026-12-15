<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WalletHistoryService
{
    public const TYPES = ['all' => 'Tất cả giao dịch', 'pending_add' => 'Ghi nhận tiền hoàn', 'pending_adjust' => 'Điều chỉnh tiền chờ duyệt', 'unlock_to_available' => 'Cộng tiền hoàn khả dụng', 'clawback_deduct' => 'Thu hồi tiền hoàn', 'withdrawal_hold' => 'Tạm giữ lệnh rút', 'withdrawal_refund' => 'Hoàn lại tiền rút', 'admin_adjust' => 'Điều chỉnh số dư', 'account_merge' => 'Chuyển số dư hợp nhất tài khoản'];

    public const STATUSES = ['all' => 'Tất cả trạng thái', 'pending' => 'Chờ duyệt', 'paid' => 'Đã chuyển khoản', 'rejected' => 'Đã từ chối'];

    public function balanceSnapshot(User $user): User
    {
        return User::query()->whereKey($user->id)->whereNull('merged_into_user_id')
            ->withSum(['withdrawals as held_balance' => fn ($q) => $q->where('status', Withdrawal::STATUS_PENDING)], 'amount_vnd')
            ->firstOrFail();
    }

    public function filters(Request $request): array
    {
        $string = fn (string $key, string $default = ''): string => is_string($request->query($key)) ? trim($request->query($key)) : $default;
        $pick = fn (string $key, array $choices, string $default = 'all'): string => in_array($string($key), $choices, true) ? $string($key) : $default;
        $date = static function (string $value): ?string {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                return null;
            }
            [$year, $month, $day] = array_map('intval', explode('-', $value));

            return $year >= 1970 && $year <= 2100 && checkdate($month, $day, $year) ? $value : null;
        };
        $range = $pick('range', ['all', '7', '30', '90', 'custom']);
        $from = $range === 'custom' ? $date($string('from')) : null;
        $to = $range === 'custom' ? $date($string('to')) : null;
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return ['tab' => $pick('tab', ['ledger', 'withdrawals'], 'ledger'), 'q' => mb_substr($string('q'), 0, 100), 'type' => $pick('type', array_keys(self::TYPES)), 'bucket' => $pick('bucket', ['all', 'available', 'pending']), 'status' => $pick('status', array_keys(self::STATUSES)), 'range' => $range, 'from' => $from, 'to' => $to];
    }

    /**
     * @param  list<int>|null  $owners
     */
    public function query(User $user, array $filters, ?array $owners = null): Builder
    {
        $withdrawals = $filters['tab'] === 'withdrawals';
        $query = $withdrawals ? Withdrawal::query() : WalletTransaction::query();
        $withdrawals ? $query->where('user_id', $user->id) : $query->whereIn('user_id', $owners ?? CanonicalAccount::ledgerOwners($user));
        if ($withdrawals && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (! $withdrawals) {
            if ($filters['type'] !== 'all') {
                $query->where('type', $filters['type']);
            }
            if ($filters['bucket'] !== 'all') {
                $query->where('balance_bucket', $filters['bucket']);
            }
        }
        if ($filters['q'] !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['q'])).'%';
            if ($withdrawals) {
                $query->whereRaw("LOWER(transfer_code) LIKE ? ESCAPE '!'", [$pattern]);
            } else {
                $orderIds = CashbackOrder::query()->where('user_id', $user->id)->whereRaw("LOWER(order_id) LIKE ? ESCAPE '!'", [$pattern])->select('id');
                $withdrawIds = Withdrawal::query()->where('user_id', $user->id)->whereRaw("LOWER(transfer_code) LIKE ? ESCAPE '!'", [$pattern])->select('id');
                $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('reference_type', (new CashbackOrder)->getMorphClass())->whereIn('reference_id', $orderIds))->orWhere(fn (Builder $q) => $q->where('reference_type', (new Withdrawal)->getMorphClass())->whereIn('reference_id', $withdrawIds)));
            }
        }
        $zone = 'Asia/Ho_Chi_Minh';
        $today = now($zone)->startOfDay();
        $from = $filters['range'] === 'custom' ? $filters['from'] : (in_array($filters['range'], ['7', '30', '90'], true) ? $today->copy()->subDays((int) $filters['range'] - 1)->toDateString() : null);
        $to = $filters['range'] === 'custom' ? $filters['to'] : ($from ? $today->toDateString() : null);
        if ($from) {
            $query->where('created_at', '>=', Carbon::parse($from, $zone)->startOfDay()->timezone(config('app.timezone', 'UTC')));
        }
        if ($to) {
            $query->where('created_at', '<', Carbon::parse($to, $zone)->addDay()->startOfDay()->timezone(config('app.timezone', 'UTC')));
        }

        return $query;
    }

    public function pairs(Builder $query): Builder
    {
        return (clone $query)->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)->whereNotNull('operation_id')
            ->select('operation_id')->selectRaw('MAX(id) AS last_id')->groupBy('operation_id')
            ->havingRaw("COUNT(*) = 2 AND COUNT(DISTINCT balance_bucket) = 2 AND SUM(amount_vnd) = 0 AND SUM(CASE WHEN balance_bucket = 'available' AND amount_vnd > 0 THEN 1 ELSE 0 END) = 1 AND SUM(CASE WHEN balance_bucket = 'pending' AND amount_vnd < 0 THEN 1 ELSE 0 END) = 1 AND COUNT(DISTINCT reference_type) = 1 AND COUNT(DISTINCT reference_id) = 1");
    }

    private function legacyPairs(Builder $query): Builder
    {
        return (clone $query)->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->whereNull('operation_id')->whereNotNull('reference_type')->whereNotNull('reference_id')
            ->whereNotNull('created_at')
            ->select(['reference_type', 'reference_id', 'created_at', 'created_by'])
            ->selectRaw('MIN(id) AS first_id, MAX(id) AS last_id')
            ->groupBy('reference_type', 'reference_id', 'created_at', 'created_by')
            ->havingRaw("COUNT(*) = 2 AND MAX(id) - MIN(id) = 1 AND SUM(amount_vnd) = 0 AND SUM(CASE WHEN balance_before + amount_vnd = balance_after THEN 1 ELSE 0 END) = 2 AND SUM(CASE WHEN balance_bucket = 'pending' AND amount_vnd < 0 AND note LIKE 'Mở khóa hoàn tiền đơn #% sang ví Khả dụng' THEN 1 ELSE 0 END) = 1 AND SUM(CASE WHEN balance_bucket = 'available' AND amount_vnd > 0 AND note LIKE 'Nhận hoàn tiền khả dụng đơn #%' THEN 1 ELSE 0 END) = 1");
    }

    public function history(User $user, array $filters): array
    {
        $perPage = AppSetting::current()->effectiveWalletPerPage();
        $owners = $filters['tab'] === 'withdrawals' ? null : CanonicalAccount::ledgerOwners($user);
        $baseQuery = $this->query($user, $filters, $owners);
        $query = clone $baseQuery;
        $params = array_filter($filters, fn ($v) => $v !== null && $v !== '');
        if ($filters['tab'] === 'withdrawals') {
            return ['withdrawals' => $query->latest('id')->paginate($perPage, ['*'], 'withdrawal_page')->appends($params)];
        }
        $hasLegacy = false;
        if ($filters['bucket'] === 'all') {
            $pairs = $this->pairs($baseQuery);
            $query->where(fn (Builder $q) => $q->whereNull('operation_id')->orWhereNotIn('operation_id', (clone $pairs)->select('operation_id'))->orWhereIn('id', (clone $pairs)->select([])->selectRaw('MAX(id)')));
            $hasLegacy = (clone $baseQuery)
                ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
                ->whereNull('operation_id')
                ->exists();
            if ($hasLegacy) {
                $legacy = $this->legacyPairs($baseQuery);
                $query->whereNotIn('id', $legacy->select([])->selectRaw('MIN(id)'));
            }
        }
        $transactions = $query->latest('id')->paginate($perPage, ['*'], 'ledger_page')->appends($params);
        $pageItems = $transactions->getCollection();
        $pageOpIds = $filters['bucket'] === 'all'
            ? $pageItems->pluck('operation_id')->filter()->unique()->values()->all()
            : [];
        $pairIds = $pageOpIds !== []
            ? $this->pairs(clone $baseQuery)->whereIn('operation_id', $pageOpIds)->pluck('operation_id')->all()
            : [];
        $legacyCandidates = $hasLegacy && $filters['bucket'] === 'all'
            ? $pageItems->filter(fn (WalletTransaction $tx): bool => $tx->type === WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE && $tx->operation_id === null)->modelKeys()
            : [];
        $legacyIds = $legacyCandidates !== []
            ? $this->legacyPairs(clone $baseQuery)->havingRaw('MAX(id) IN ('.implode(',', array_fill(0, count($legacyCandidates), '?')).')', $legacyCandidates)->get()->pluck('last_id')->map(fn ($id) => (int) $id)->all()
            : [];
        $refs = $this->references($user, $pageItems);

        return ['transactions' => $transactions, 'pairIds' => $pairIds, 'legacyIds' => $legacyIds, 'references' => $refs];
    }

    public function references(User $user, Collection $transactions): array
    {
        $orderType = (new CashbackOrder)->getMorphClass();
        $withdrawType = (new Withdrawal)->getMorphClass();
        $orders = CashbackOrder::query()->where('user_id', $user->id)->whereIn('id', $transactions->where('reference_type', $orderType)->pluck('reference_id'))->pluck('order_id', 'id');
        $withdrawals = Withdrawal::query()->where('user_id', $user->id)->whereIn('id', $transactions->where('reference_type', $withdrawType)->pluck('reference_id'))->pluck('transfer_code', 'id');
        $refs = [];
        foreach ($transactions as $tx) {
            $refs[$tx->id] = match ($tx->reference_type) {
                $orderType => $orders->get($tx->reference_id),
                $withdrawType => $withdrawals->get($tx->reference_id),
                default => null,
            };
        }

        return $refs;
    }

    public function detail(User $user, int $id): array
    {
        $base = WalletTransaction::query()->whereIn('user_id', CanonicalAccount::ledgerOwners($user));
        $tx = (clone $base)->findOrFail($id);
        $entries = collect([$tx]);
        if ($tx->type === WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE && $tx->operation_id && $this->pairs(clone $base)->where('operation_id', $tx->operation_id)->exists()) {
            $entries = (clone $base)->where('operation_id', $tx->operation_id)->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)->orderBy('id')->get();
        } elseif ($tx->type === WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE && ! $tx->operation_id) {
            $pair = $this->legacyPairs(clone $base)->where('reference_type', $tx->reference_type)->where('reference_id', $tx->reference_id)->where('created_at', $tx->getRawOriginal('created_at'))->where('created_by', $tx->created_by)->first();
            if ($pair && in_array($tx->id, [(int) $pair->first_id, (int) $pair->last_id], true)) {
                $entries = (clone $base)->whereIn('id', [$pair->first_id, $pair->last_id])->orderBy('id')->get();
            }
        }

        return ['transaction' => $tx, 'entries' => $entries, 'references' => $this->references($user, $entries), 'reason' => $this->userFacingReason($user, $tx)];
    }

    private function userFacingReason(User $user, WalletTransaction $transaction): ?string
    {
        if ($transaction->type === WalletTransaction::TYPE_WITHDRAWAL_REFUND) {
            return $this->withdrawalRefundReason($user, $transaction);
        }

        if ($transaction->type === WalletTransaction::TYPE_PENDING_ADJUST) {
            return $this->pendingAdjustmentReason($user, $transaction);
        }

        if ($transaction->type === WalletTransaction::TYPE_CLAWBACK_DEDUCT) {
            return $this->clawbackReason($user, $transaction);
        }

        return null;
    }

    private function pendingAdjustmentReason(User $user, WalletTransaction $transaction): string
    {
        $genericReason = 'Tiền chờ duyệt được điều chỉnh theo kết quả đối soát.';
        if ($transaction->note === null) {
            return $genericReason;
        }

        $order = $this->referencedOrder($user, $transaction);
        if ($order === null) {
            return $genericReason;
        }

        if ($transaction->amount_vnd < 0 && $transaction->note === "Hủy hoàn tiền chờ duyệt đơn #{$order->order_id}") {
            return 'Đơn đã hủy hoặc không đủ điều kiện hoàn tiền.';
        }

        if ($transaction->amount_vnd < 0 && $transaction->note === "Điều chỉnh chờ duyệt do clawback đơn #{$order->order_id}") {
            return 'Shopee đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.';
        }

        if ($transaction->note === "Cập nhật hoa hồng đơn #{$order->order_id} (chênh lệch)") {
            return 'Tiền chờ duyệt được cập nhật theo chênh lệch hoa hồng của đơn.';
        }

        return $genericReason;
    }

    private function clawbackReason(User $user, WalletTransaction $transaction): string
    {
        $genericReason = 'Tiền hoàn được thu hồi theo kết quả đối soát đơn hàng.';
        $order = $this->referencedOrder($user, $transaction);
        if ($order !== null && $transaction->note === "Truy thu (Clawback) đơn #{$order->order_id} sau khi Shopee điều chỉnh/hủy") {
            return 'Shopee đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.';
        }

        return $genericReason;
    }

    private function referencedOrder(User $user, WalletTransaction $transaction): ?CashbackOrder
    {
        if ($transaction->reference_type !== (new CashbackOrder)->getMorphClass() || $transaction->reference_id === null) {
            return null;
        }

        return CashbackOrder::query()->where('user_id', $user->id)->find($transaction->reference_id);
    }

    private function withdrawalRefundReason(User $user, WalletTransaction $transaction): ?string
    {
        $hasReference = $transaction->reference_type !== null || $transaction->reference_id !== null;
        $withdrawal = $transaction->reference_type === (new Withdrawal)->getMorphClass() && $transaction->reference_id !== null
            ? Withdrawal::query()->where('user_id', $user->id)->find($transaction->reference_id)
            : null;

        if (($hasReference && $withdrawal === null) || ($withdrawal !== null && $withdrawal->status !== Withdrawal::STATUS_REJECTED)) {
            return null;
        }

        $reason = trim((string) ($withdrawal?->admin_note ?? ''));
        if ($reason !== '') {
            return $reason;
        }

        $note = $transaction->note;
        $prefix = 'Hoàn tiền lệnh rút bị từ chối #';
        if ($note === null || ! str_starts_with($note, $prefix)) {
            return null;
        }

        $separator = strpos($note, ': ', strlen($prefix));
        if ($separator === false) {
            return null;
        }

        $transferCode = substr($note, strlen($prefix), $separator - strlen($prefix));
        if ($transferCode === '' || ($withdrawal !== null && $withdrawal->transfer_code !== $transferCode)) {
            return null;
        }

        $reason = trim(substr($note, $separator + 2));

        return $reason !== '' ? $reason : null;
    }

    public static function mask(?string $number): string
    {
        $length = mb_strlen((string) $number);

        return $length <= 4 ? '••••' : '•••• '.mb_substr((string) $number, -4);
    }
}

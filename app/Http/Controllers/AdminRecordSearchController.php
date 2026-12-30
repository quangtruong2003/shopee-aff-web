<?php

namespace App\Http\Controllers;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminRecordSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // Non-string input (e.g. query[]) is treated as an empty query.
        $rawQuery = $request->input('query', '');
        $query = trim(is_string($rawQuery) ? $rawQuery : '');
        $isNumeric = $this->isExactIdQuery($query);
        // Positive integer queries are exact-ID lookups, so a single digit must
        // still search; the 2-char floor only guards the prefix scans.
        if (mb_strlen($query) < 2 && ! $isNumeric) {
            return $this->respond([]);
        }

        $query = mb_substr($query, 0, 64);
        $isNumeric = $this->isExactIdQuery($query);
        // Escape LIKE wildcards so user input matches literally. '!' is the
        // escape character (same convention as WalletHistoryService) because
        // SQLite has no default LIKE escape character without ESCAPE clause.
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
        $escapedUpper = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtoupper($query, 'UTF-8'));

        // Panel guard is canonical here: Filament::auth() resolves the
        // current panel's guard ('admin' for this panel).
        $user = Filament::auth()->user();
        if (! $user instanceof User) {
            return $this->respond([]);
        }

        $results = [];
        if ($user->can('viewAny', CashbackOrder::class)) {
            $orders = CashbackOrder::query()
                ->with('user:id,name,email')
                ->when(
                    $isNumeric,
                    fn ($q) => $q->whereKey((int) $query),
                    fn ($q) => $q->where(function ($match) use ($escaped): void {
                        $match->whereRaw("order_id LIKE ? ESCAPE '!'", [$escaped.'%'])
                            ->orWhereRaw("item_id LIKE ? ESCAPE '!'", [$escaped.'%'])
                            ->orWhereRaw("LOWER(item_name) LIKE ? ESCAPE '!'", ['%'.mb_strtolower($escaped).'%']);
                    }),
                )
                ->orderBy('id', 'desc')
                ->limit(12)
                ->get()
                ->filter(fn (CashbackOrder $order): bool => $user->can('view', $order));

            foreach ($orders as $order) {
                $owner = $order->user
                    ? trim($order->user->name.' (u'.$order->user_id.')')
                    : 'Khách vãng lai';
                $itemName = trim((string) $order->item_name);
                $results[] = [
                    'type' => 'cashback_order',
                    'id' => $order->id,
                    'title' => ($order->order_id ?? '#'.$order->id).($itemName !== '' ? ' · '.$itemName : ''),
                    'subtitle' => $owner.' · '.implode(' · ', array_filter([
                        $order->item_id ? 'SP #'.$order->item_id : null,
                        'dòng #'.$order->id,
                    ])),
                    'status' => $order->payoutStatusLabel(),
                    'url' => CashbackOrderResource::getUrl('view', ['record' => $order->id]),
                ];
            }
        }

        if ($user->can('viewAny', User::class)) {
            $users = User::query()
                ->when(
                    $isNumeric,
                    fn ($q) => $q->where(fn ($w) => $w
                        ->whereKey((int) $query)
                        ->orWhere('referral_code', mb_strtoupper($query, 'UTF-8'))),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->whereRaw("email LIKE ? ESCAPE '!'", [$escaped.'%'])
                        ->orWhereRaw($this->normalizedNameExpression('name')." LIKE ? ESCAPE '!'", [$this->normalizeSearchNeedle($query).'%'])
                        ->orWhereRaw("referral_code LIKE ? ESCAPE '!'", [$escapedUpper.'%'])),
                )
                ->limit(5)
                ->get();

            foreach ($users as $found) {
                if (! $user->can('view', $found)) {
                    continue;
                }

                $results[] = [
                    'type' => 'user',
                    'id' => $found->id,
                    'title' => $found->name,
                    'subtitle' => $found->email ?: ($found->referral_code ? 'Mã GT: '.$found->referral_code : null),
                    'status' => $found->is_admin ? 'Quản trị viên' : null,
                    'url' => UserResource::getUrl('edit', ['record' => $found->id]),
                ];
            }
        }

        if ($user->can('viewAny', Withdrawal::class)) {
            $withdrawals = Withdrawal::query()
                ->with('user:id,name')
                ->when($isNumeric, fn ($q) => $q->whereKey((int) $query), fn ($q) => $q->whereRaw("transfer_code LIKE ? ESCAPE '!'", [$escaped.'%']))
                ->limit(5)
                ->get()
                ->filter(fn (Withdrawal $withdrawal): bool => $user->can('view', $withdrawal));

            foreach ($withdrawals as $withdrawal) {
                $amount = number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.').'đ';
                $subtitle = $withdrawal->user
                    ? trim($withdrawal->user->name.' · '.$amount, ' ·')
                    : $amount;

                $results[] = [
                    'type' => 'withdrawal',
                    'id' => $withdrawal->id,
                    'title' => $withdrawal->transfer_code ?? '#'.$withdrawal->id,
                    'subtitle' => $subtitle,
                    'status' => $withdrawal->statusLabel(),
                    'url' => WithdrawalResource::getUrl('view', ['record' => $withdrawal->id]),
                ];
            }
        }

        if ($user->can('viewAny', VipSubscription::class)) {
            $vipSubscriptions = VipSubscription::query()
                ->with(['user:id,name', 'plan:id,name'])
                ->when(
                    $isNumeric,
                    fn ($q) => $q->whereKey((int) $query),
                    fn ($q) => $q->whereNotNull('transfer_code')
                        ->whereRaw("transfer_code LIKE ? ESCAPE '!'", [$escapedUpper.'%']),
                )
                ->limit(5)
                ->get()
                ->filter(fn (VipSubscription $subscription): bool => $user->can('view', $subscription));

            foreach ($vipSubscriptions as $subscription) {
                $amount = number_format((int) $subscription->paid_amount_vnd, 0, ',', '.').'đ';
                $subtitle = implode(' · ', array_filter([
                    $subscription->user?->name,
                    $subscription->plan?->name,
                    $amount,
                ]));

                $results[] = [
                    'type' => 'vip_subscription',
                    'id' => $subscription->id,
                    'title' => $subscription->transfer_code ?: '#'.$subscription->id,
                    'subtitle' => $subtitle !== '' ? $subtitle : null,
                    'status' => $subscription->statusLabel(),
                    'url' => VipSubscriptionResource::getUrl('view', ['record' => $subscription->id]),
                ];
            }
        }

        if ($isNumeric && $user->can('viewAny', WalletTransaction::class)) {
            $transactions = WalletTransaction::query()
                ->whereKey((int) $query)
                ->limit(5)
                ->get()
                ->filter(fn (WalletTransaction $transaction): bool => $user->can('view', $transaction));

            foreach ($transactions as $transaction) {
                $results[] = [
                    'type' => 'wallet_transaction',
                    'id' => $transaction->id,
                    'title' => '#'.$transaction->id,
                    'subtitle' => number_format((int) $transaction->amount_vnd, 0, ',', '.').'đ',
                    'status' => $transaction->typeLabel(),
                    'url' => WalletTransactionResource::getUrl('view', ['record' => $transaction->id]),
                ];
            }
        }

        return $this->respond($results);
    }

    private function normalizeSearchNeedle(string $value): string
    {
        $value = mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value), 'UTF-8');

        return strtr($value, [
            'à' => 'a', 'á' => 'a', 'ạ' => 'a', 'ả' => 'a', 'ã' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ặ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ậ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẹ' => 'e', 'ẻ' => 'e', 'ẽ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ệ' => 'e', 'ể' => 'e', 'ễ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ị' => 'i', 'ỉ' => 'i', 'ĩ' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ọ' => 'o', 'ỏ' => 'o', 'õ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ộ' => 'o', 'ổ' => 'o', 'ỗ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ợ' => 'o', 'ở' => 'o', 'ỡ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ụ' => 'u', 'ủ' => 'u', 'ũ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ự' => 'u', 'ử' => 'u', 'ữ' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỵ' => 'y', 'ỷ' => 'y', 'ỹ' => 'y',
            'đ' => 'd',
        ]);
    }

    private function normalizedNameExpression(string $column): string
    {
        $expression = "LOWER({$column})";
        $pairs = [
            'à' => 'a', 'á' => 'a', 'ạ' => 'a', 'ả' => 'a', 'ã' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ặ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ậ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẹ' => 'e', 'ẻ' => 'e', 'ẽ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ệ' => 'e', 'ể' => 'e', 'ễ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ị' => 'i', 'ỉ' => 'i', 'ĩ' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ọ' => 'o', 'ỏ' => 'o', 'õ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ộ' => 'o', 'ổ' => 'o', 'ỗ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ợ' => 'o', 'ở' => 'o', 'ỡ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ụ' => 'u', 'ủ' => 'u', 'ũ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ự' => 'u', 'ử' => 'u', 'ữ' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỵ' => 'y', 'ỷ' => 'y', 'ỹ' => 'y',
            'đ' => 'd',
        ];

        foreach ($pairs as $accented => $plain) {
            $expression = "REPLACE({$expression}, '{$accented}', '{$plain}')";
        }

        return $expression;
    }

    private function isExactIdQuery(string $query): bool
    {
        return ctype_digit($query) && strlen($query) <= 18;
    }

    /**
     * @param  array<int, array{type: string, id: int|string, title: string, subtitle: ?string, status: ?string, url: string}>  $results
     */
    private function respond(array $results): JsonResponse
    {
        return response()->json(['results' => $results])
            ->header('Cache-Control', 'private, no-store');
    }
}

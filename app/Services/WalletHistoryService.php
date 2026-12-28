<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\MissionClaim;
use App\Models\PromoRedemption;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\UserCheckin;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WalletHistoryService
{
    public const TYPES = [
        'all' => 'Tất cả giao dịch',
        'pending_add' => 'Ghi nhận tiền hoàn',
        'pending_adjust' => 'Điều chỉnh tiền chờ duyệt',
        'unlock_to_available' => 'Cộng tiền hoàn khả dụng',
        'clawback_deduct' => 'Thu hồi tiền hoàn',
        'withdrawal_hold' => 'Tạm giữ lệnh rút',
        'withdrawal_refund' => 'Hoàn lại tiền rút',
        'admin_adjust' => 'Điều chỉnh số dư',
        'referral_pending_add' => 'Hoa hồng giới thiệu (chờ duyệt)',
        'referral_pending_adjust' => 'Điều chỉnh hoa hồng giới thiệu',
        'referral_unlock_to_available' => 'Hoa hồng giới thiệu khả dụng',
        'referral_clawback_deduct' => 'Thu hồi hoa hồng giới thiệu',
        'promo_bonus_credit' => 'Thưởng khuyến mãi / nhiệm vụ',
        'promo_bonus_reverse' => 'Thu hồi thưởng khuyến mãi',
        'wallet_credit_spend' => 'Quy đổi số dư nâng cấp VIP',
    ];

    public const STATUSES = ['all' => 'Tất cả trạng thái', 'pending' => 'Chờ duyệt', 'paid' => 'Đã chuyển khoản', 'rejected' => 'Đã từ chối'];

    /**
     * Returns transaction filter types visible to a member: always includes the core cashback
     * filter keys, and appends referral/promo/VIP keys only when their feature flag is enabled
     * or the user already has at least one ledger transaction of that type.
     *
     * @return array<string, string>
     */
    public function availableTypesFor(?User $user = null, ?AppSetting $settings = null): array
    {
        $cfg = $settings ?? AppSetting::current();

        $coreKeys = [
            'all',
            WalletTransaction::TYPE_PENDING_ADD,
            WalletTransaction::TYPE_PENDING_ADJUST,
            WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            WalletTransaction::TYPE_WITHDRAWAL_REFUND,
            WalletTransaction::TYPE_ADMIN_ADJUST,
        ];

        $referralEnabled = $cfg->isReferralEnabled();
        $promoEnabled = $cfg->isPromoCodesEnabled()
            || $cfg->isFlashDealsEnabled()
            || $cfg->isMissionsEnabled()
            || $cfg->isVipEnabled()
            || ($referralEnabled && $cfg->isReferralActivationBonusEnabled());
        $vipWalletEnabled = $cfg->isVipEnabled() && $cfg->isVipWalletConversionEnabled();

        $optionalFlags = [
            WalletTransaction::TYPE_REFERRAL_PENDING_ADD => $referralEnabled,
            WalletTransaction::TYPE_REFERRAL_PENDING_ADJUST => $referralEnabled,
            WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE => $referralEnabled,
            WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT => $referralEnabled,
            WalletTransaction::TYPE_PROMO_BONUS_CREDIT => $promoEnabled,
            WalletTransaction::TYPE_PROMO_BONUS_REVERSE => $promoEnabled,
            WalletTransaction::TYPE_WALLET_CREDIT_SPEND => $vipWalletEnabled,
        ];

        $disabledOptionalKeys = [];
        foreach ($optionalFlags as $key => $enabled) {
            if (! $enabled) {
                $disabledOptionalKeys[] = $key;
            }
        }

        $userOwnedOptionalTypes = [];
        if ($user !== null && $disabledOptionalKeys !== []) {
            $userOwnedOptionalTypes = array_flip(
                WalletTransaction::query()
                    ->where('user_id', $user->id)
                    ->whereIn('type', $disabledOptionalKeys)
                    ->distinct()
                    ->pluck('type')
                    ->all(),
            );
        }

        $available = [];
        foreach (self::TYPES as $key => $label) {
            if (in_array($key, $coreKeys, true)) {
                $available[$key] = $label;

                continue;
            }

            if (($optionalFlags[$key] ?? false) || isset($userOwnedOptionalTypes[$key])) {
                $available[$key] = $label;
            }
        }

        return $available;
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

    public function query(User $user, array $filters): Builder
    {
        $withdrawals = $filters['tab'] === 'withdrawals';
        $query = $withdrawals ? Withdrawal::query() : WalletTransaction::query();
        $query->where('user_id', $user->id);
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
        return (clone $query)
            ->whereIn('type', [
                WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
                WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE,
            ])
            ->whereNotNull('operation_id')
            ->select('operation_id')->selectRaw('MAX(id) AS last_id')->groupBy('operation_id')
            ->havingRaw("COUNT(*) = 2 AND COUNT(DISTINCT type) = 1 AND COUNT(DISTINCT balance_bucket) = 2 AND SUM(amount_vnd) = 0 AND SUM(CASE WHEN balance_bucket = 'available' AND amount_vnd > 0 THEN 1 ELSE 0 END) = 1 AND SUM(CASE WHEN balance_bucket = 'pending' AND amount_vnd < 0 THEN 1 ELSE 0 END) = 1 AND COUNT(DISTINCT COALESCE(reference_type, '')) = 1 AND COUNT(DISTINCT COALESCE(reference_id, 0)) = 1");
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
        $query = $this->query($user, $filters);
        $params = array_filter($filters, fn ($v) => $v !== null && $v !== '');
        if ($filters['tab'] === 'withdrawals') {
            return ['withdrawals' => $query->latest('id')->paginate($perPage, ['*'], 'withdrawal_page')->appends($params)];
        }
        if ($filters['bucket'] === 'all') {
            $pairs = $this->pairs($query);
            $legacy = $this->legacyPairs($query);
            $query->where(fn (Builder $q) => $q->whereNull('operation_id')->orWhereNotIn('operation_id', (clone $pairs)->select('operation_id'))->orWhereIn('id', (clone $pairs)->select([])->selectRaw('MAX(id)')))
                ->whereNotIn('id', $legacy->select([])->selectRaw('MIN(id)'));
        }
        $transactions = $query->latest('id')->paginate($perPage, ['*'], 'ledger_page')->appends($params);
        $pairIds = $filters['bucket'] === 'all' ? $this->pairs($this->query($user, $filters))->whereIn('operation_id', $transactions->getCollection()->pluck('operation_id')->filter()->all())->pluck('operation_id')->all() : [];
        $legacyIds = $filters['bucket'] === 'all' ? $this->legacyPairs($this->query($user, $filters))->havingRaw('MAX(id) IN ('.implode(',', array_fill(0, max(1, $transactions->count()), '?')).')', $transactions->count() ? $transactions->getCollection()->modelKeys() : [0])->get()->pluck('last_id')->map(fn ($id) => (int) $id)->all() : [];
        $refs = $this->references($user, $transactions->getCollection());

        return ['transactions' => $transactions, 'pairIds' => $pairIds, 'legacyIds' => $legacyIds, 'references' => $refs];
    }

    public function references(User $user, Collection $transactions): array
    {
        $orderType = (new CashbackOrder)->getMorphClass();
        $withdrawType = (new Withdrawal)->getMorphClass();
        $referralCommType = (new ReferralCommission)->getMorphClass();
        $vipSubType = (new VipSubscription)->getMorphClass();
        $promoRedeemType = (new PromoRedemption)->getMorphClass();
        $missionClaimType = (new MissionClaim)->getMorphClass();
        $checkinType = (new UserCheckin)->getMorphClass();

        $orderIds = $transactions->where('reference_type', $orderType)->pluck('reference_id')->filter()->unique()->values();
        $withdrawIds = $transactions->where('reference_type', $withdrawType)->pluck('reference_id')->filter()->unique()->values();
        $referralCommIds = $transactions->where('reference_type', $referralCommType)->pluck('reference_id')->filter()->unique()->values();
        $vipSubIds = $transactions->where('reference_type', $vipSubType)->pluck('reference_id')->filter()->unique()->values();
        $promoRedeemIds = $transactions->where('reference_type', $promoRedeemType)->pluck('reference_id')->filter()->unique()->values();
        $missionClaimIds = $transactions->where('reference_type', $missionClaimType)->pluck('reference_id')->filter()->unique()->values();
        $checkinIds = $transactions->where('reference_type', $checkinType)->pluck('reference_id')->filter()->unique()->values();

        $orders = $orderIds->isNotEmpty()
            ? CashbackOrder::query()->where('user_id', $user->id)->whereIn('id', $orderIds)->pluck('order_id', 'id')
            : collect();
        $withdrawals = $withdrawIds->isNotEmpty()
            ? Withdrawal::query()->where('user_id', $user->id)->whereIn('id', $withdrawIds)->pluck('transfer_code', 'id')
            : collect();
        $referralComms = $referralCommIds->isNotEmpty()
            ? ReferralCommission::query()->where('referrer_id', $user->id)->whereIn('id', $referralCommIds)->get(['id', 'source_type'])
                ->mapWithKeys(static fn (ReferralCommission $comm): array => [$comm->id => "REF-{$comm->id}"])
            : collect();
        $vipSubs = $vipSubIds->isNotEmpty()
            ? VipSubscription::query()->where('user_id', $user->id)->whereIn('id', $vipSubIds)->get(['id', 'transfer_code'])
                ->mapWithKeys(static fn (VipSubscription $sub): array => [$sub->id => $sub->transfer_code ?: "VIP-{$sub->id}"])
            : collect();
        $promoRedemptions = $promoRedeemIds->isNotEmpty()
            ? PromoRedemption::query()->with('promoCode:id,code')->where('user_id', $user->id)->whereIn('id', $promoRedeemIds)->get(['id', 'promo_code_id'])
                ->mapWithKeys(static fn (PromoRedemption $redemption): array => [$redemption->id => $redemption->promoCode?->code ?: "PROMO-{$redemption->id}"])
            : collect();
        $missionClaims = $missionClaimIds->isNotEmpty()
            ? MissionClaim::query()->with('mission:id,title')->where('user_id', $user->id)->whereIn('id', $missionClaimIds)->get(['id', 'mission_id'])
                ->mapWithKeys(static fn (MissionClaim $claim): array => [$claim->id => $claim->mission?->title ?: "NV-{$claim->id}"])
            : collect();
        $checkins = $checkinIds->isNotEmpty()
            ? UserCheckin::query()->where('user_id', $user->id)->whereIn('id', $checkinIds)->get(['id', 'checkin_date'])
                ->mapWithKeys(static fn (UserCheckin $checkin): array => [$checkin->id => 'Điểm danh '.($checkin->checkin_date?->format('d/m/Y') ?? "#{$checkin->id}")])
            : collect();

        $refs = [];
        foreach ($transactions as $tx) {
            $refs[$tx->id] = match ($tx->reference_type) {
                $orderType => $orders->get($tx->reference_id),
                $withdrawType => $withdrawals->get($tx->reference_id),
                $referralCommType => $referralComms->get($tx->reference_id),
                $vipSubType => $vipSubs->get($tx->reference_id),
                $promoRedeemType => $promoRedemptions->get($tx->reference_id),
                $missionClaimType => $missionClaims->get($tx->reference_id),
                $checkinType => $checkins->get($tx->reference_id),
                default => null,
            };
        }

        return $refs;
    }

    public function detail(User $user, int $id): array
    {
        $base = WalletTransaction::query()->where('user_id', $user->id);
        $tx = (clone $base)->findOrFail($id);
        $entries = collect([$tx]);
        $isPairedUnlock = in_array($tx->type, [
            WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE,
        ], true);

        if ($isPairedUnlock && $tx->operation_id && $this->pairs(clone $base)->where('operation_id', $tx->operation_id)->exists()) {
            $entries = (clone $base)->where('operation_id', $tx->operation_id)->where('type', $tx->type)->orderBy('id')->get();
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
            return 'Sàn đối tác đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.';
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
            return 'Sàn đối tác đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.';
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

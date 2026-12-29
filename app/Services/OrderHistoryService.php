<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class OrderHistoryService
{
    public const TABS = ['all' => 'Tất cả', 'pending' => 'Dự kiến', 'ready' => 'Chờ xác nhận hoa hồng', 'unlocked' => 'Đã cộng ví', 'cancelled' => 'Đã hủy', 'clawback' => 'Thu hồi'];

    /**
     * Explicit buyer-safe CashbackOrder column whitelist (excludes commissions, rate %, sub1..sub5, raw_row_json).
     *
     * @var list<string>
     */
    private const BUYER_ORDER_COLUMNS = [
        'id',
        'order_id',
        'shop_id',
        'item_id',
        'item_name',
        'item_image_url',
        'quantity',
        'payout_status',
        'shopee_status',
        'shopee_item_status',
        'order_amount_vnd',
        'cashback_amount_vnd',
        'unlocked_amount_vnd',
        'boost_amount_vnd',
        'boost_source',
        'commission_certainty',
        'commission_certainty_reason',
        'has_clawback',
        'invalid_reason',
        'clicked_at',
        'ordered_at',
        'completed_at',
        'unlocked_at',
        'last_synced_at',
    ];

    /**
     * Explicit buyer-safe CashbackOrderEvent column whitelist (excludes gross/mcn/net commissions and internal actors).
     *
     * @var list<string>
     */
    private const BUYER_EVENT_COLUMNS = [
        'id',
        'cashback_order_id',
        'event_type',
        'from_shopee_status',
        'to_shopee_status',
        'from_item_status',
        'to_item_status',
        'from_payout_status',
        'to_payout_status',
        'cashback_amount_vnd',
        'cashback_delta_vnd',
        'unlocked_amount_vnd',
        'boost_amount_vnd',
        'note',
        'occurred_at',
    ];

    /**
     * Explicit buyer-safe ConvertedLink column whitelist (excludes attribution_code, sub_id, snapshot rate, IP).
     *
     * @var list<string>
     */
    private const BUYER_AWAITING_LINK_COLUMNS = [
        'id',
        'item_id',
        'shop_id',
        'product_name',
        'product_image',
        'product_price_vnd',
        'affiliate_link',
        'source',
        'created_at',
    ];

    private const REMAINING = 'CASE WHEN cashback_amount_vnd > unlocked_amount_vnd THEN cashback_amount_vnd - unlocked_amount_vnd ELSE 0 END';

    public function filters(Request $request): array
    {
        $string = static fn (string $key, string $default = ''): string => is_string($request->query($key)) ? trim($request->query($key)) : $default;
        $status = strtolower($string('status', 'all'));
        $sort = $string('sort', 'new');
        $range = $string('range', 'all');
        $date = static function (string $value): ?string {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                return null;
            }

            [$year, $month, $day] = array_map('intval', explode('-', $value));

            return checkdate($month, $day, $year) && $year >= 1970 && $year <= 2100 ? $value : null;
        };
        $from = $date($string('from'));
        $to = $date($string('to'));
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'status' => isset(self::TABS[$status]) ? $status : 'all',
            'q' => mb_substr($string('q'), 0, 100),
            'sort' => in_array($sort, ['new', 'old', 'high', 'low'], true) ? $sort : 'new',
            'range' => in_array($range, ['all', '7', '30', '90', 'custom'], true) ? $range : 'all',
            'from' => $range === 'custom' ? $from : null,
            'to' => $range === 'custom' ? $to : null,
        ];
    }

    public function base(User $user): Builder
    {
        return CashbackOrder::query()->where('user_id', $user->id);
    }

    public function groups(User $user, array $filters): Builder
    {
        $matching = $this->base($user)->select('order_id');
        if ($filters['status'] !== 'all') {
            // The account popover "pending balance" link uses status=pending; include ready orders because
            // both buckets are already reserved in pending_balance until wallet unlock.
            $matching->whereIn('payout_status', $filters['status'] === CashbackOrder::PAYOUT_PENDING
                ? [CashbackOrder::PAYOUT_PENDING, CashbackOrder::PAYOUT_READY]
                : [$filters['status']]);
        }
        if ($filters['q'] !== '') {
            $needle = Str::lower(Str::ascii($filters['q']));
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%';
            $connection = $matching->getModel()->getConnection();
            $driver = $connection->getDriverName();
            if ($driver === 'sqlite') {
                $connection->getPdo()->sqliteCreateFunction('order_search_fold', static fn ($value): string => Str::lower(Str::ascii((string) $value)), 1);
                $name = 'order_search_fold(item_name)';
                $code = 'order_search_fold(order_id)';
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Unicode collation ignores most accents but MariaDB distinguishes đ from d.
                $name = "REPLACE(LOWER(item_name), 'đ', 'd') COLLATE utf8mb4_unicode_ci";
                $code = "REPLACE(LOWER(order_id), 'đ', 'd') COLLATE utf8mb4_unicode_ci";
            } else {
                $name = 'LOWER(item_name)';
                $code = 'LOWER(order_id)';
            }
            $matching->where(fn (Builder $query) => $query->whereRaw("$code LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("$name LIKE ? ESCAPE '!'", [$pattern]));
        }
        $zone = 'Asia/Ho_Chi_Minh';
        $databaseZone = config('app.timezone', 'UTC');
        $today = now($zone)->startOfDay();
        $from = $filters['range'] === 'custom' ? $filters['from'] : (in_array($filters['range'], ['7', '30', '90'], true) ? $today->copy()->subDays((int) $filters['range'] - 1)->toDateString() : null);
        $to = $filters['range'] === 'custom' ? $filters['to'] : ($from ? $today->toDateString() : null);
        if ($from) {
            $matching->where('ordered_at', '>=', Carbon::parse($from, $zone)->startOfDay()->timezone($databaseZone));
        }
        if ($to) {
            $matching->where('ordered_at', '<', Carbon::parse($to, $zone)->addDay()->startOfDay()->timezone($databaseZone));
        }

        $groups = $this->base($user)->whereIn('order_id', $matching)
            ->select('order_id')->selectRaw('MAX(ordered_at) AS latest_ordered_at, MAX(id) AS latest_id, SUM(cashback_amount_vnd) AS current_cashback')
            ->groupBy('order_id');
        if ($filters['q'] !== '') {
            $groups->orderByRaw('CASE WHEN LOWER(order_id) = ? THEN 0 ELSE 1 END', [mb_strtolower($filters['q'])]);
        }
        match ($filters['sort']) {
            'old' => $groups->orderByRaw('CASE WHEN MAX(ordered_at) IS NULL THEN 1 ELSE 0 END')->orderBy('latest_ordered_at'),
            'high' => $groups->orderByDesc('current_cashback')->orderByDesc('latest_ordered_at'),
            'low' => $groups->orderBy('current_cashback')->orderByDesc('latest_ordered_at'),
            default => $groups->orderByDesc('latest_ordered_at'),
        };

        return $groups->orderByDesc('latest_id');
    }

    public function counts(User $user): array
    {
        $counts = $this->base($user)->select('payout_status')->selectRaw('COUNT(DISTINCT order_id) AS aggregate')->groupBy('payout_status')->pluck('aggregate', 'payout_status')->map(fn ($value) => (int) $value)->all();
        $counts['pending'] = (int) $this->base($user)
            ->whereIn('payout_status', [CashbackOrder::PAYOUT_PENDING, CashbackOrder::PAYOUT_READY])
            ->distinct()
            ->count('order_id');
        $counts['all'] = $this->base($user)->distinct()->count('order_id');

        return $counts;
    }

    public function summary(User $user, array $counts): array
    {
        $row = $this->base($user)->selectRaw("COUNT(*) AS items, SUM(CASE WHEN payout_status = 'pending' THEN ".self::REMAINING." ELSE 0 END) AS pending, SUM(CASE WHEN payout_status = 'ready' THEN ".self::REMAINING.' ELSE 0 END) AS ready, SUM(unlocked_amount_vnd) AS recorded_unlocked')->first();
        $ledger = $this->ledger($user)->whereIn('reference_id', $this->base($user)->select('id'))->sum('amount_vnd');

        return ['orders' => $counts['all'], 'items' => (int) $row->items, 'pending' => (int) $row->pending, 'ready' => (int) $row->ready, 'net' => (int) $ledger, 'ledger_mismatch' => (int) $row->recorded_unlocked !== (int) $ledger];
    }

    private function ledger(User $user): Builder
    {
        return WalletTransaction::query()->where('user_id', $user->id)
            ->where('reference_type', (new CashbackOrder)->getMorphClass())
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->whereIn('type', [WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE, WalletTransaction::TYPE_CLAWBACK_DEDUCT]);
    }

    public function items(User $user, array $ids, bool $withLedger = false, ?bool $withEvents = null): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $loadEvents = $withEvents ?? $withLedger;

        $query = $this->base($user)
            ->whereIn('order_id', $ids)
            ->select(self::BUYER_ORDER_COLUMNS)
            ->orderBy('id');

        if ($loadEvents) {
            $query->with(['events' => static function ($eventQuery): void {
                $eventQuery->select(self::BUYER_EVENT_COLUMNS);
            }]);
        }

        $items = $query->get();
        $imageMeta = app(OrderImageResolver::class)->resolveWithSourceForOrders($items, $user->id);
        $ledger = $withLedger ? $this->ledger($user)->whereIn('reference_id', $items->modelKeys())
            ->select('reference_id')->selectRaw("SUM(CASE WHEN type = 'unlock_to_available' THEN amount_vnd ELSE 0 END) AS credited, SUM(CASE WHEN type = 'clawback_deduct' THEN -amount_vnd ELSE 0 END) AS deducted, SUM(CASE WHEN type = 'clawback_deduct' THEN 1 ELSE 0 END) AS deductions")
            ->groupBy('reference_id')->get()->keyBy('reference_id') : collect();
        foreach ($items as $item) {
            $entry = $ledger->get($item->id);
            $meta = $imageMeta[(int) $item->id] ?? null;
            $item->setAttribute('display_image_url', $meta['url'] ?? null);
            $item->setAttribute('display_image_source', $meta['source'] ?? null);
            if (! filled($item->shop_id) && filled($meta['shop_id'] ?? null)) {
                $item->setAttribute('shop_id', (string) $meta['shop_id']);
            }
            $item->setAttribute('remaining', in_array($item->payout_status, ['pending', 'ready', 'unlocked'], true) ? max(0, (int) $item->cashback_amount_vnd - (int) $item->unlocked_amount_vnd) : 0);
            $item->setAttribute('credited_total', $entry ? (int) $entry->credited : null);
            $item->setAttribute('deducted_total', $entry && $entry->deductions > 0 ? (int) $entry->deducted : null);
            $item->setAttribute(
                'buyer_events',
                $loadEvents
                    ? $item->events->map(static fn (CashbackOrderEvent $event): array => $event->toBuyerSummary())->values()->all()
                    : []
            );
        }

        return $items->groupBy('order_id');
    }

    /**
     * Returns recent buyer-safe converted links that do not yet have a linked CashbackOrder.
     *
     * @return Collection<int, ConvertedLink>
     */
    public function awaitingLinks(User $user, int $days = 7, int $limit = 8): Collection
    {
        return ConvertedLink::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays(max(1, $days)))
            ->whereDoesntHave('cashbackOrders')
            ->select(self::BUYER_AWAITING_LINK_COLUMNS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Builds buyer-safe order sync cadence and freshness metadata (excludes internal provider/error diagnostics).
     *
     * @return array{
     *   enabled: bool,
     *   canAutoSync: bool,
     *   intervalMinutes: int,
     *   intervalLabel: string,
     *   shortInterval: string,
     *   cadenceText: string,
     *   lastSyncAt: ?Carbon
     * }
     */
    public function syncMeta(AppSetting $settings): array
    {
        $enabled = $settings->isShopeeOrderSyncEnabled();
        $canAutoSync = $settings->canAutoSyncShopeeOrders();
        $intervalMinutes = $settings->effectiveShopeeOrderSyncIntervalMinutes();
        $shortInterval = match ($intervalMinutes) {
            5 => '5 phút',
            15 => '15 phút',
            30 => '30 phút',
            60 => '1 giờ',
            120 => '2 giờ',
            180 => '3 giờ',
            360 => '6 giờ',
            720 => '12 giờ',
            1440 => '24 giờ',
            default => '6 giờ',
        };

        return [
            'enabled' => $enabled,
            'canAutoSync' => $canAutoSync,
            'intervalMinutes' => $intervalMinutes,
            'intervalLabel' => $settings->shopeeOrderSyncIntervalLabel(),
            'shortInterval' => $shortInterval,
            'cadenceText' => 'Tự động đồng bộ mỗi '.$shortInterval,
            'lastSyncAt' => $settings->addlivetag_last_conversion_sync_at ?? $settings->last_reconciled_at,
        ];
    }

    public function csvCell(?string $value): string
    {
        $value = (string) $value;

        if (preg_match('/^-?\d+(?:\.\d+)?$/D', $value) === 1) {
            return $value;
        }

        return preg_match('/^[\s\x00-\x1f\x{FEFF}]*[=+@＝＋－＠-]|^[\t\r\n]/u', $value) ? "'".$value : $value;
    }
}

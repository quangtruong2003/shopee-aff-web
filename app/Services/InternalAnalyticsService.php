<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class InternalAnalyticsService
{
    public const PAGES = ['converter.index' => 'converter', 'seo.check-price' => 'check_price', 'seo.check-cashback' => 'check_cashback', 'deals.index' => 'deals', 'vouchers.index' => 'vouchers', 'vouchers.category' => 'vouchers', 'articles.index' => 'guides', 'articles.category' => 'guides', 'articles.show' => 'guides', 'seo.price.index' => 'prices', 'seo.price.show' => 'prices', 'seo.about' => 'information', 'seo.contact' => 'information', 'seo.privacy' => 'information', 'seo.terms' => 'information', 'seo.cashback-policy' => 'information'];

    public const CLICKS = ['converter', 'deals', 'history'];

    public const LABELS = ['converter' => 'Đổi link', 'check_price' => 'Check giá', 'check_cashback' => 'Check hoàn tiền', 'deals' => 'Săn deal', 'vouchers' => 'Voucher', 'guides' => 'Hướng dẫn', 'prices' => 'Lịch sử giá', 'information' => 'Thông tin', 'history' => 'Lịch sử link'];

    public const TOKEN_TTL_SECONDS = 43200;

    private const RANGE_FIRST_MAX_DAYS = 90;

    public function eligible(Request $request): bool
    {
        return AppSetting::current()->isInternalAnalyticsEnabled() && ! $request->user()?->is_admin
            && ! preg_match('/bot|crawler|spider|headless|preview|curl|wget/i', (string) $request->userAgent())
            && ! preg_match('/prefetch|prerender/i', $request->header('Sec-Purpose', '').' '.$request->header('Purpose', ''));
    }

    public function requestBinding(Request $request): string
    {
        return 'ip:'.(string) $request->ip();
    }

    public function issueToken(string $binding): string
    {
        $expires = now()->addSeconds(self::TOKEN_TTL_SECONDS)->getTimestamp();

        return $expires.'.'.hash_hmac('sha256', 'internal-analytics|'.$binding.'|'.$expires, $this->tokenKey());
    }

    public function verifyToken(string $binding, mixed $token): bool
    {
        if (! is_string($token) || preg_match('/^(\d{10})\.([a-f0-9]{64})$/D', $token, $matches) !== 1) {
            return false;
        }

        $expires = (int) $matches[1];
        $now = now()->getTimestamp();
        if ($expires < $now || $expires > $now + self::TOKEN_TTL_SECONDS + 60) {
            return false;
        }

        $expected = hash_hmac('sha256', 'internal-analytics|'.$binding.'|'.$expires, $this->tokenKey());

        return hash_equals($expected, $matches[2]);
    }

    private function tokenKey(): string
    {
        $key = (string) config('app.key');

        return $key !== '' ? $key : 'internal-analytics-token';
    }

    public function record(Request $request, string $metric, string $dimension): void
    {
        if (! $this->eligible($request) || ! in_array($dimension, match ($metric) {
            'page_view' => array_values(self::PAGES),'affiliate_click' => self::CLICKS,default => []
        }, true)) {
            return;
        }
        try {
            $key = ['period' => now('Asia/Ho_Chi_Minh')->toDateString(), 'metric' => $metric, 'dimension' => $dimension];
            DB::table('analytics_daily')->insertOrIgnore($key + ['count' => 0]);
            DB::table('analytics_daily')->where($key)->increment('count');
        } catch (Throwable) {
            Log::warning('Internal aggregate counter unavailable.');
        }
    }

    public function rollup(): void
    {
        $now = CarbonImmutable::now('Asia/Ho_Chi_Minh');
        $cutoff = $now->startOfMonth()->subMonthsNoOverflow(24)->toDateString();
        DB::transaction(function () use ($cutoff, $now): void {
            // Only finalized months are rolled up. Repeating the job replaces, never adds, totals.
            $rows = DB::table('analytics_daily')->where('period', '<', $cutoff)->get();
            $groups = [];
            foreach ($rows as $row) {
                $period = substr($row->period, 0, 7).'-01';
                $key = $period.'|'.$row->metric.'|'.$row->dimension;
                $groups[$key] ??= ['period' => $period, 'metric' => $row->metric, 'dimension' => $row->dimension, 'count' => 0];
                $groups[$key]['count'] += (int) $row->count;
            }
            foreach (array_chunk(array_values($groups), 200) as $chunk) {
                DB::table('analytics_monthly')->upsert($chunk, ['period', 'metric', 'dimension'], ['count']);
            }
            DB::table('analytics_daily')->where('period', '<', $cutoff)->delete();
            DB::table('analytics_monthly')->where('period', '<', $now->startOfMonth()->subYears(5)->toDateString())->delete();
        });
    }

    public function monthlyReport(): Collection
    {
        $archive = DB::table('analytics_monthly')->selectRaw('SUBSTR(period,1,7) AS month_key, metric, SUM(count) AS total')->groupByRaw('SUBSTR(period,1,7), metric');
        $daily = DB::table('analytics_daily')->selectRaw('SUBSTR(period,1,7) AS month_key, metric, SUM(count) AS total')->groupByRaw('SUBSTR(period,1,7), metric');

        return DB::query()->fromSub($archive->unionAll($daily), 'months')->select('month_key', 'metric')->selectRaw('SUM(total) AS total')->groupBy('month_key', 'metric')->orderByDesc('month_key')->get()->groupBy('month_key');
    }

    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from->startOfDay()->setTimezone(config('app.timezone'));
        $end = $to->addDay()->startOfDay()->setTimezone(config('app.timezone'));
        $rows = DB::table('analytics_daily')->whereBetween('period', [$from->toDateString(), $to->toDateString()])->get();
        $links = DB::table('converted_links as links')->leftJoin('users', 'users.id', '=', 'links.user_id')->where(fn ($q) => $q->whereNull('links.user_id')->orWhere('users.is_admin', false))->where('links.created_at', '>=', $start)->where('links.created_at', '<', $end);
        $members = DB::table('users')->where('is_admin', false)->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $orders = DB::table('cashback_orders')->join('users', 'users.id', '=', 'cashback_orders.user_id')->where('users.is_admin', false)->whereNotNull('cashback_orders.order_id')->where('cashback_orders.order_id', '<>', '');
        $paidOrders = (clone $orders)->join('wallet_transactions as credit', function (JoinClause $join): void {
            $this->joinEligibleCredit($join, 'cashback_orders', 'credit');
        });

        // Date-only calendar length is independent of the two Carbon instances' timezones/DST.
        // Keep the original historical aggregation for broad or invalid intervals.
        $rangeDays = (int) CarbonImmutable::parse($from->toDateString(), 'UTC')
            ->diffInDays(CarbonImmutable::parse($to->toDateString(), 'UTC'), false) + 1;

        if ($rangeDays >= 1 && $rangeDays <= self::RANGE_FIRST_MAX_DAYS && $start->lt($end)) {
            $recorded = $this->countRangeFirstOrders($orders, $start, $end, false);
            $paid = $this->countRangeFirstOrders($paidOrders, $start, $end, true);
        } else {
            $recorded = DB::query()->fromSub((clone $orders)->select('cashback_orders.user_id', 'cashback_orders.order_id')->selectRaw('MIN(cashback_orders.created_at) AS first_seen')->groupBy('cashback_orders.user_id', 'cashback_orders.order_id'), 'orders')->where('first_seen', '>=', $start)->where('first_seen', '<', $end)->count();
            $paidOrders = $paidOrders->select('cashback_orders.user_id', 'cashback_orders.order_id')->selectRaw('MIN(credit.created_at) AS first_paid')->groupBy('cashback_orders.user_id', 'cashback_orders.order_id');
            $paid = DB::query()->fromSub($paidOrders, 'orders')->where('first_paid', '>=', $start)->where('first_paid', '<', $end)->count();
        }
        $credited = DB::table('wallet_transactions')->join('users', 'users.id', '=', 'wallet_transactions.user_id')->where('users.is_admin', false)->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)->where('amount_vnd', '>', 0)->where('wallet_transactions.created_at', '>=', $start)->where('wallet_transactions.created_at', '<', $end)->sum('amount_vnd');
        $sources = (clone $links)->select('source')->selectRaw('COUNT(*) AS total')->groupBy('source')->pluck('total', 'source')->all();
        $days = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            $days[$date] = ['views' => 0, 'clicks' => 0, 'links' => 0, 'registrations' => 0];
        }
        $pages = [];
        foreach ($rows as $row) {
            if ($row->metric === 'page_view') {
                $days[$row->period]['views'] += (int) $row->count;
                $pages[$row->dimension] = ($pages[$row->dimension] ?? 0) + (int) $row->count;
            } elseif ($row->metric === 'affiliate_click') {
                $days[$row->period]['clicks'] += (int) $row->count;
            }
        }
        foreach ((clone $links)->selectRaw('DATE(links.created_at) AS day, COUNT(*) AS total')->groupByRaw('DATE(links.created_at)')->get() as $row) {
            if (isset($days[$row->day])) {
                $days[$row->day]['links'] = (int) $row->total;
            }
        }
        $memberRows = (clone $members)->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')->groupByRaw('DATE(created_at)')->get();
        foreach ($memberRows as $row) {
            if (isset($days[$row->day])) {
                $days[$row->day]['registrations'] = (int) $row->total;
            }
        }
        arsort($pages);

        return ['views' => (int) $rows->where('metric', 'page_view')->sum('count'), 'clicks' => (int) $rows->where('metric', 'affiliate_click')->sum('count'), 'registrations' => (int) $memberRows->sum('total'), 'links' => array_sum($sources), 'orders' => $recorded, 'paid' => $paid, 'credited' => (int) $credited, 'sources' => $sources, 'pages' => $pages, 'days' => $days];
    }

    private function joinEligibleCredit(JoinClause $join, string $orderTable, string $creditTable): void
    {
        $join->on($creditTable.'.reference_id', '=', $orderTable.'.id')
            ->on($creditTable.'.user_id', '=', $orderTable.'.user_id')
            ->where($creditTable.'.reference_type', (new CashbackOrder)->getMorphClass())
            ->where($creditTable.'.type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->where($creditTable.'.balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where($creditTable.'.amount_vnd', '>', 0);
    }

    /**
     * First eligible occurrence in [start, end) for each non-admin owner/order.
     * A prior eligible occurrence on ANY item of that same owner/order excludes it.
     */
    private function countRangeFirstOrders(Builder $orders, CarbonImmutable $start, CarbonImmutable $end, bool $paid): int
    {
        $dateColumn = $paid ? 'credit.created_at' : 'cashback_orders.created_at';

        // Reviewer experiment only: range distinct before joining member row; no optimizer setting.
        $candidates = DB::table('cashback_orders')
            ->whereNotNull('cashback_orders.user_id')
            ->whereNotNull('cashback_orders.order_id')
            ->where('cashback_orders.order_id', '<>', '');

        if ($paid) {
            $candidates->join('wallet_transactions as credit', function (JoinClause $join): void {
                $this->joinEligibleCredit($join, 'cashback_orders', 'credit');
            });
        }
        $candidates->where($dateColumn, '>=', $start)
            ->where($dateColumn, '<', $end)
            ->select('cashback_orders.user_id', 'cashback_orders.order_id')
            ->distinct();

        // Scalar 1 (LIMIT 1) versus NULL is exactly existence and blocks native NOT IN
        // history materialization; prior uses owner+order index and reference lookup.
        $prior = DB::table('cashback_orders as prior_order')->selectRaw('1')
            ->whereColumn('prior_order.user_id', 'candidate_orders.user_id')
            ->whereColumn('prior_order.order_id', 'candidate_orders.order_id');
        if ($paid) {
            $prior->join('wallet_transactions as prior_credit', function (JoinClause $join): void {
                $this->joinEligibleCredit($join, 'prior_order', 'prior_credit');
            })->where('prior_credit.created_at', '<', $start);
        } else {
            $prior->where('prior_order.created_at', '<', $start);
        }
        $prior->limit(1);

        return DB::query()->fromSub($candidates, 'candidate_orders')
            ->join('users', 'users.id', '=', 'candidate_orders.user_id')
            ->where('users.is_admin', false)
            ->whereRaw('('.$prior->toSql().') IS NULL', $prior->getBindings())
            ->count();
    }
}

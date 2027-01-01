<?php

namespace Tests\Feature;

use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\InternalAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InternalAnalyticsRangeScalarParityTest extends TestCase
{
    use RefreshDatabase;

    private function createOrder(?int $owner, string $orderId, ?string $created, string $serial): int
    {
        return DB::table('cashback_orders')->insertGetId([
            'user_id' => $owner, 'unique_item_key' => 'qa-parity-'.$serial,
            'order_id' => $orderId, 'shopee_status' => 'completed',
            'created_at' => $created, 'updated_at' => $created, 'ordered_at' => $created,
            'order_amount_vnd' => 10000, 'net_commission_vnd' => 1000,
            'cashback_amount_vnd' => 500, 'boost_amount_vnd' => 0, 'payout_status' => 'pending',
        ]);
    }

    private function credit(int $order, int $user, ?string $created, int $amount = 100, ?string $type = null, ?string $bucket = null, ?string $refType = null): void
    {
        DB::table('wallet_transactions')->insert([
            'user_id' => $user, 'type' => $type ?? WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => $bucket ?? WalletTransaction::BUCKET_AVAILABLE, 'amount_vnd' => $amount,
            'balance_before' => 0, 'balance_after' => 100,
            'reference_type' => $refType ?? (new CashbackOrder)->getMorphClass(), 'reference_id' => $order,
            'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function seedAdversarialReport(): void
    {
        $before = '2026-12-24 23:59:59';
        $start = '2026-12-25 00:00:00';
        $later = '2026-12-30 08:00:00';
        $end = '2027-01-01 00:00:00';
        $oldMember = User::factory()->create(['is_admin' => false, 'created_at' => $before]);
        $other = User::factory()->create(['is_admin' => false, 'created_at' => $start]);
        $third = User::factory()->create(['is_admin' => false, 'created_at' => $later]);
        $admin = User::factory()->create(['is_admin' => true, 'created_at' => $start]);

        // Same external order across owners; old eligible item on the first owner excludes only that owner.
        $old = $this->createOrder($oldMember->id, 'SHARED', $before, 'shared-old');
        $new = $this->createOrder($oldMember->id, 'SHARED', $start, 'shared-new');
        $different = $this->createOrder($other->id, 'SHARED', $start, 'different-owner');
        $this->credit($old, $oldMember->id, $before);
        $this->credit($new, $oldMember->id, $start);
        $this->credit($different, $oldMember->id, $before); // wrong owner
        $this->credit($different, $other->id, $start);
        $this->credit($different, $other->id, $start); // duplicate eligible reference
        $this->credit($different, $other->id, $later);

        // Earlier ineligible credits must not exclude an in-range valid first payment.
        $ineligible = $this->createOrder($third->id, 'ELIGIBILITY', $before, 'ineligible');
        $eligible = $this->createOrder($third->id, 'ELIGIBILITY', $start, 'eligible');
        $this->credit($ineligible, $third->id, $before, -100);
        $this->credit($ineligible, $third->id, $before, 100, 'qa_wrong_type');
        $this->credit($ineligible, $third->id, $before, 100, null, 'pending');
        $this->credit($ineligible, $third->id, $before, 100, null, null, 'qa_wrong_reference_type');
        $this->credit($ineligible, $third->id, null);
        $this->credit($eligible, $third->id, $start);

        // SQL collation determines actual order identity, not PHP lowercasing or literal key equality.
        foreach ([['Case-Order', $before], ['case-order', $start], ['Case-Order ', $later]] as $i => [$key,$at]) {
            $item = $this->createOrder($other->id, $key, $at, 'case-'.$i);
            $this->credit($item, $other->id, $at);
        }

        // SQL MIN ignores NULL timestamps; nullable user/empty (schema order_id is non-null); admin excluded.
        $nullDate = $this->createOrder($other->id, 'NULL-TIME', null, 'null-date');
        $this->credit($nullDate, $other->id, null);
        $withDate = $this->createOrder($other->id, 'NULL-TIME', $start, 'with-date');
        $this->credit($withDate, $other->id, $start);
        $excludedEnd = $this->createOrder($third->id, 'EXACT-END', $end, 'exact-end');
        $this->credit($excludedEnd, $third->id, $end);
        $empty = $this->createOrder($other->id, '', $start, 'empty');
        $this->credit($empty, $other->id, $start);
        $guest = $this->createOrder(null, 'GUEST', $start, 'guest');
        $adminOrder = $this->createOrder($admin->id, 'ADMIN', $start, 'admin');
        $this->credit($adminOrder, $admin->id, $start);

        // Current schema permits case/accent/trailing variants. Let native SQL define source grouping exactly.
        foreach (['web', 'WEB', 'web ', 'télegram', 'telegram', 'TELEGRAM', 'tg', 'TG'] as $i => $source) {
            $created = '2026-12-'.str_pad((string) (25 + $i % 6), 2, '0', STR_PAD_LEFT).' 09:00:00';
            DB::table('converted_links')->insert([
                'user_id' => $i % 2 === 0 ? $other->id : null,
                'affiliate_id' => 'fixture', 'shop_id' => 'fixture', 'item_id' => 'fixture',
                'raw_input' => 'fixture', 'clean_landing_url' => 'fixture', 'affiliate_link' => 'fixture',
                'source' => $source, 'country' => 'vn', 'created_at' => $created, 'updated_at' => $created,
            ]);
        }
        DB::table('converted_links')->insert([
            'user_id' => $admin->id, 'affiliate_id' => 'fixture', 'shop_id' => 'fixture', 'item_id' => 'fixture',
            'raw_input' => 'fixture', 'clean_landing_url' => 'fixture', 'affiliate_link' => 'fixture',
            'source' => 'web', 'country' => 'vn', 'created_at' => $start, 'updated_at' => $start,
        ]);
        DB::table('analytics_daily')->insert([
            ['period' => '2026-12-24', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 3],
            ['period' => '2026-12-25', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 5],
            ['period' => '2026-12-25', 'metric' => 'page_view', 'dimension' => 'deals', 'count' => 11],
            ['period' => '2026-12-31', 'metric' => 'affiliate_click', 'dimension' => 'converter', 'count' => 7],
            ['period' => '2027-01-01', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 13],
        ]);
        DB::table('analytics_monthly')->insert(['period' => '2026-11-01', 'metric' => 'page_view', 'dimension' => 'converter', 'count' => 17]);
    }

    private function assertCanonicalJsonParity(CarbonImmutable $from, CarbonImmutable $to): void
    {
        $service = app(InternalAnalyticsService::class);
        $days = (int) CarbonImmutable::parse($from->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($to->toDateString(), 'UTC'), false) + 1;
        $priorFrom = $from->subDays($days);
        $priorTo = $from->subDay();
        $expected = [$this->historicalOracleReport($from, $to), $this->historicalOracleReport($priorFrom, $priorTo), $this->historicalOracleMonthly()->toArray()];
        $actual = [$service->report($from, $to), $service->report($priorFrom, $priorTo), $service->monthlyReport()->toArray()];
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE;
        // Compare canonical serialized values/types/order, not independent stdClass object identity.
        $this->assertSame(json_encode($expected, $flags), json_encode($actual, $flags), $from->toIso8601String().' .. '.$to->toIso8601String());
    }

    public function test_empty_calendar_range_report_has_exact_baseline_values(): void
    {
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        $day = CarbonImmutable::parse('2026-12-31', 'Asia/Ho_Chi_Minh');
        $this->assertCanonicalJsonParity($day, $day);
    }

    public function test_owner_order_credit_source_collation_boundaries_and_cutoff_match_historical_oracle(): void
    {
        $this->seedAdversarialReport();
        $end = CarbonImmutable::parse('2026-12-31', 'Asia/Ho_Chi_Minh');
        foreach (['Asia/Ho_Chi_Minh', 'UTC'] as $storageZone) {
            config(['app.timezone' => $storageZone]);
            foreach ([1, 7, 30, 89, 90, 91, 366] as $days) {
                $this->assertCanonicalJsonParity($end->subDays($days - 1), $end);
            }
        }
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        $this->assertCanonicalJsonParity(CarbonImmutable::parse('2026-12-25', 'UTC'), CarbonImmutable::parse('2026-12-31', 'UTC'));
        config(['app.timezone' => 'UTC']);
        $this->assertCanonicalJsonParity(CarbonImmutable::parse('2026-03-07', 'America/New_York'), CarbonImmutable::parse('2026-03-09', 'America/New_York'));
    }

    public function test_short_range_uses_anti_exists_but_91_day_range_keeps_original_grouping_and_native_plan_compiles(): void
    {
        $this->seedAdversarialReport();
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        $end = CarbonImmutable::parse('2026-12-31', 'Asia/Ho_Chi_Minh');
        $service = app(InternalAnalyticsService::class);
        foreach ([90, 91] as $days) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $service->report($end->subDays($days - 1), $end);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $candidate = array_values(array_filter($queries, fn ($q) => str_contains(strtolower($q['query']), 'candidate_orders') && str_contains(strtolower($q['query']), 'limit 1) is null')));
            $minimum = array_values(array_filter($queries, fn ($q) => str_contains(strtolower($q['query']), 'first_seen') || str_contains(strtolower($q['query']), 'first_paid')));
            $this->assertCount($days === 90 ? 2 : 0, $candidate);
            $this->assertCount($days === 91 ? 2 : 0, $minimum);

            // Actual native CI MariaDB execution and EXPLAIN. Do not assert a speed or a particular plan on a tiny fixture.
            if (in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true)) {
                foreach (array_merge($candidate, $minimum) as $q) {
                    $plan = DB::select('EXPLAIN FORMAT=JSON '.$q['query'], $q['bindings']);
                    $this->assertNotEmpty($plan);
                    $json = array_values((array) $plan[0])[0];
                    $this->assertIsArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
                }
            }
        }
    }

    private function historicalOracleMonthly(): Collection
    {
        $archive = DB::table('analytics_monthly')->selectRaw('SUBSTR(period,1,7) AS month_key, metric, SUM(count) AS total')->groupByRaw('SUBSTR(period,1,7), metric');
        $daily = DB::table('analytics_daily')->selectRaw('SUBSTR(period,1,7) AS month_key, metric, SUM(count) AS total')->groupByRaw('SUBSTR(period,1,7), metric');

        return DB::query()->fromSub($archive->unionAll($daily), 'months')->select('month_key', 'metric')->selectRaw('SUM(total) AS total')->groupBy('month_key', 'metric')->orderByDesc('month_key')->get()->groupBy('month_key');
    }

    private function historicalOracleReport(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from->startOfDay()->setTimezone(config('app.timezone'));
        $end = $to->addDay()->startOfDay()->setTimezone(config('app.timezone'));
        $rows = DB::table('analytics_daily')->whereBetween('period', [$from->toDateString(), $to->toDateString()])->get();
        $links = DB::table('converted_links as links')->leftJoin('users', 'users.id', '=', 'links.user_id')->where(fn ($q) => $q->whereNull('links.user_id')->orWhere('users.is_admin', false))->where('links.created_at', '>=', $start)->where('links.created_at', '<', $end);
        $members = DB::table('users')->where('is_admin', false)->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $orders = DB::table('cashback_orders')->join('users', 'users.id', '=', 'cashback_orders.user_id')->where('users.is_admin', false)->whereNotNull('cashback_orders.order_id')->where('cashback_orders.order_id', '<>', '');
        $recorded = DB::query()->fromSub((clone $orders)->select('cashback_orders.user_id', 'cashback_orders.order_id')->selectRaw('MIN(cashback_orders.created_at) AS first_seen')->groupBy('cashback_orders.user_id', 'cashback_orders.order_id'), 'orders')->where('first_seen', '>=', $start)->where('first_seen', '<', $end)->count();
        $paidOrders = (clone $orders)->join('wallet_transactions as credit', function ($join): void {
            $join->on('credit.reference_id', '=', 'cashback_orders.id')->on('credit.user_id', '=', 'cashback_orders.user_id')
                ->where('credit.reference_type', (new CashbackOrder)->getMorphClass())
                ->where('credit.type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)->where('credit.balance_bucket', WalletTransaction::BUCKET_AVAILABLE)->where('credit.amount_vnd', '>', 0);
        })->select('cashback_orders.user_id', 'cashback_orders.order_id')->selectRaw('MIN(credit.created_at) AS first_paid')->groupBy('cashback_orders.user_id', 'cashback_orders.order_id');
        $paid = DB::query()->fromSub($paidOrders, 'orders')->where('first_paid', '>=', $start)->where('first_paid', '<', $end)->count();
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
        foreach ((clone $members)->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')->groupByRaw('DATE(created_at)')->get() as $row) {
            if (isset($days[$row->day])) {
                $days[$row->day]['registrations'] = (int) $row->total;
            }
        }
        arsort($pages);

        return ['views' => (int) $rows->where('metric', 'page_view')->sum('count'), 'clicks' => (int) $rows->where('metric', 'affiliate_click')->sum('count'), 'registrations' => $members->count(), 'links' => array_sum($sources), 'orders' => $recorded, 'paid' => $paid, 'credited' => (int) $credited, 'sources' => $sources, 'pages' => $pages, 'days' => $days];
    }
}

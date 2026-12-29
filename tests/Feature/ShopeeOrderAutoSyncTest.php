<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeOpenApiConversionClient;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ShopeeOrderAutoSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        Cache::forget(AddLiveTagClient::CONVERSION_COOLDOWN_CACHE_KEY);
        Cache::forget(ShopeeOpenApiConversionClient::COOLDOWN_CACHE_KEY);
    }

    public function test_default_order_sync_settings_use_6h_cron_support_custom_intervals_and_preserve_telemetry(): void
    {
        $setting = AppSetting::current(fresh: true);

        $this->assertTrue($setting->isShopeeOrderSyncEnabled());
        $this->assertSame(360, $setting->effectiveShopeeOrderSyncIntervalMinutes());
        $this->assertSame('0 */6 * * *', $setting->shopeeOrderSyncCronExpression());
        $this->assertSame('6 giờ (Mặc định)', $setting->shopeeOrderSyncIntervalLabel());
        $this->assertSame('auto', $setting->effectiveShopeeOrderSyncProvider());
        $this->assertSame(7, $setting->effectiveShopeeOrderSyncLookbackDays());
        $this->assertSame(30, $setting->effectiveShopeeOrderSyncReconcileDays());
        $this->assertFalse($setting->canAutoSyncShopeeOrders());
        $this->assertFalse($setting->shouldRunScheduledOrderSync());

        // Verify exact AppSetting contracts remain intact
        $this->assertCount(12, AppSetting::sectionKeys());
        $this->assertCount(8, AppSetting::secretAttributes());
        $this->assertCount(7, AppSetting::singletonSecretAttributes());

        $expectedCrons = [
            5 => '*/5 * * * *',
            15 => '*/15 * * * *',
            30 => '*/30 * * * *',
            60 => '0 * * * *',
            120 => '0 */2 * * *',
            180 => '0 */3 * * *',
            360 => '0 */6 * * *',
            720 => '0 */12 * * *',
            1440 => '0 0 * * *',
        ];

        foreach ($expectedCrons as $minutes => $cron) {
            $setting->applySectionPayload('shopee', [
                'shopee_order_sync_interval_minutes' => $minutes,
            ]);
            $reloaded = AppSetting::current(fresh: true);
            $this->assertSame($minutes, $reloaded->effectiveShopeeOrderSyncIntervalMinutes());
            $this->assertSame($cron, $reloaded->shopeeOrderSyncCronExpression());
        }

        // Invalid interval falls back to default 360 (6h)
        $setting->applySectionPayload('shopee', [
            'shopee_order_sync_interval_minutes' => 999,
            'shopee_order_sync_provider' => 'shopee_open_api',
            'shopee_order_sync_lookback_days' => 14,
            'shopee_order_sync_reconcile_days' => 45,
        ]);
        $reloaded = AppSetting::current(fresh: true);
        $this->assertSame(360, $reloaded->effectiveShopeeOrderSyncIntervalMinutes());
        $this->assertSame('shopee_open_api', $reloaded->effectiveShopeeOrderSyncProvider());
        $this->assertSame(14, $reloaded->effectiveShopeeOrderSyncLookbackDays());
        $this->assertSame(45, $reloaded->effectiveShopeeOrderSyncReconcileDays());

        // Telemetry caps at 10 recent runs and survives section save & section reset
        for ($i = 1; $i <= 12; $i++) {
            $reloaded->recordOrderSyncTelemetry(
                status: 'ok',
                source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                summary: ['run' => $i],
                markReconciled: true,
            );
        }

        $withTelemetry = AppSetting::current(fresh: true);
        $telemetry = $withTelemetry->orderSyncTelemetry();
        $this->assertSame('ok', $telemetry['last_status']);
        $this->assertSame(12, $telemetry['last_summary']['run']);
        $this->assertCount(10, $telemetry['recent_runs']);
        $this->assertSame(12, $telemetry['recent_runs'][0]['summary']['run']);
        $this->assertSame(3, $telemetry['recent_runs'][9]['summary']['run']);

        // Save shopee section & reset shopee section -> telemetry MUST NOT be wiped
        $withTelemetry->applySectionPayload('shopee', [
            'shopee_order_sync_enabled' => false,
            'shopee_order_sync_interval_minutes' => 60,
        ]);
        $afterSave = AppSetting::current(fresh: true);
        $this->assertFalse($afterSave->isShopeeOrderSyncEnabled());
        $this->assertSame('ok', $afterSave->orderSyncTelemetry()['last_status']);
        $this->assertCount(10, $afterSave->orderSyncTelemetry()['recent_runs']);

        $afterSave->resetSectionToDefaults('shopee');
        $afterReset = AppSetting::current(fresh: true);
        $this->assertTrue($afterReset->isShopeeOrderSyncEnabled());
        $this->assertSame(360, $afterReset->effectiveShopeeOrderSyncIntervalMinutes());
        $this->assertSame('ok', $afterReset->orderSyncTelemetry()['last_status']);
        $this->assertCount(10, $afterReset->orderSyncTelemetry()['recent_runs']);
    }

    public function test_unpaid_paid_incomplete_and_fraud_statuses_never_unlock_prematurely_and_csv_preserves_details(): void
    {
        Queue::fake();
        $member = User::factory()->create();

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);

        /** @var ShopeeReportImportService $import */
        $import = app(ShopeeReportImportService::class);

        $this->assertSame('pending', $import->normalizeStatus('Unpaid'));
        $this->assertSame('pending', $import->normalizeStatus('Paid'));
        $this->assertSame('pending', $import->normalizeStatus('Đã thanh toán'));
        $this->assertSame('pending', $import->normalizeStatus('Chưa hoàn thành'));
        $this->assertSame('pending', $import->normalizeStatus('Incomplete'));
        $this->assertSame('pending', $import->normalizeStatus('Unverified'));
        $this->assertSame('completed', $import->normalizeStatus('Completed'));
        $this->assertSame('completed', $import->normalizeStatus('Đã hoàn thành'));
        $this->assertSame('cancelled', $import->normalizeStatus('Completed', null, 'FRAUD'));
        $this->assertSame('cancelled', $import->normalizeStatus('Completed', 'Cancelled'));
        $this->assertSame('completed', $import->normalizeStatus('Completed', 'Completed', 'UNVERIFIED'));

        $csvContent = implode("\n", [
            'Order ID,Item ID,Model ID,Item Name,Quantity,Order Status,Item Status,Fraud Status,Invalid Reason,Buyer Type,Purchase Value,Total Commission,MCN Fee,Net Commission,Sub_id1,Click Time,Purchase Time,Complete Time',
            "ORD_UNPAID,101,M1,SP Unpaid,2,Unpaid,Unpaid,, ,NEW,200000,25000,5000,20000,{$member->attribution_code},2026-12-01 09:00:00,2026-12-01 10:00:00,",
            "ORD_PAID,102,M2,SP Paid,1,Đã thanh toán,Đang xử lý,,,EXISTING,300000,35000,5000,30000,{$member->attribution_code},2026-12-01 11:00:00,2026-12-01 12:00:00,",
            "ORD_FRAUD,103,M3,SP Fraud,1,Completed,Completed,FRAUD,Đơn gian lận,NEW,150000,20000,0,20000,{$member->attribution_code},2026-12-01 12:00:00,2026-12-01 12:30:00,2026-12-05 15:00:00",
            "ORD_DONE,104,M4,SP Done,3,Completed,Completed,VERIFIED,,EXISTING,500000,60000,10000,50000,{$member->attribution_code},2026-12-01 13:00:00,2026-12-01 13:30:00,2026-12-06 16:00:00",
        ]);

        $tmpPath = tempnam(sys_get_temp_dir(), 'shopee_sync_test_');
        $this->assertNotFalse($tmpPath);
        file_put_contents($tmpPath, $csvContent);

        try {
            $batch = $import->commit($tmpPath, null, 'shopee-report.csv');
        } finally {
            @unlink($tmpPath);
        }

        $this->assertSame(4, $batch->inserted_rows);
        $this->assertSame(1, $batch->cancelled_rows);

        $member->refresh();
        // Pending = Unpaid (14,000) + Paid (21,000) = 35,000; Available = Done (35,000); Fraud = 0
        $this->assertSame(35000, (int) $member->pending_balance);
        $this->assertSame(35000, (int) $member->available_balance);

        $unpaidOrder = CashbackOrder::query()->where('order_id', 'ORD_UNPAID')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $unpaidOrder->payout_status);
        $this->assertSame('unpaid', $unpaidOrder->shopeeStatusCode());
        $this->assertSame('Chưa thanh toán', $unpaidOrder->shopeeStatusLabel());
        $this->assertSame('neutral', $unpaidOrder->shopeeStatusTone());
        $this->assertSame('Chưa thanh toán', $unpaidOrder->itemStatusLabel());
        $this->assertSame(25000, $unpaidOrder->gross_commission_vnd);
        $this->assertSame(5000, $unpaidOrder->mcn_fee_vnd);
        $this->assertSame(20000, $unpaidOrder->net_commission_vnd);
        $this->assertSame(2, $unpaidOrder->quantity);
        $this->assertSame('NEW', $unpaidOrder->buyer_type);
        $this->assertSame(CashbackOrderEvent::SOURCE_CSV, $unpaidOrder->sync_source);
        $this->assertNotNull($unpaidOrder->clicked_at);
        $this->assertNotNull($unpaidOrder->last_synced_at);

        $paidOrder = CashbackOrder::query()->where('order_id', 'ORD_PAID')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $paidOrder->payout_status);
        $this->assertSame('paid', $paidOrder->shopeeStatusCode());
        $this->assertSame('Đã thanh toán (chờ hoàn tất)', $paidOrder->shopeeStatusLabel());
        $this->assertSame('info', $paidOrder->shopeeStatusTone());

        $fraudOrder = CashbackOrder::query()->where('order_id', 'ORD_FRAUD')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_CANCELLED, $fraudOrder->payout_status);
        $this->assertSame('Đơn gian lận', $fraudOrder->invalid_reason);
        $this->assertSame(0, $fraudOrder->cashback_amount_vnd);

        $doneOrder = CashbackOrder::query()->where('order_id', 'ORD_DONE')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $doneOrder->payout_status);
        $this->assertSame('completed', $doneOrder->shopeeStatusCode());
        $this->assertSame('success', $doneOrder->shopeeStatusTone());
        $this->assertNotNull($doneOrder->completed_at);

        // Cross-source dedupe in dryRunParsed(): API row without model_id matches CSV row with M1
        $dryCross = $import->dryRunParsed([
            'filename' => 'api-dedupe-check',
            'detected_columns' => [],
            'rows' => [[
                'line_number' => 1,
                'unique_item_key' => 'ORD_UNPAID:101:nomodel',
                'order_id' => 'ORD_UNPAID',
                'item_id' => '101',
                'model_id' => '',
                'item_name' => 'SP Unpaid',
                'shopee_status' => 'Paid',
                'item_status' => null,
                'order_amount_vnd' => 200000,
                'net_commission_float' => 20000.0,
                'net_commission_vnd' => 20000,
                'sub1' => $member->attribution_code,
                'sub2' => null,
                'sub3' => null,
                'sub4' => null,
                'sub5' => null,
                'ordered_at' => null,
                'raw_row' => [],
            ]],
        ]);

        $this->assertSame(0, $dryCross['inserted_rows']);
        $this->assertSame(1, $dryCross['updated_rows']);
    }

    public function test_order_event_timeline_tracks_insert_paid_completed_unlock_clawback_and_hides_commissions(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);

        /** @var ShopeeReportImportService $import */
        $import = app(ShopeeReportImportService::class);
        /** @var WalletService $wallet */
        $wallet = app(WalletService::class);

        $makeRow = static fn (string $status, int $netVnd, ?string $reason = null): array => [
            'filename' => 'timeline-sync',
            'detected_columns' => [],
            'rows' => [[
                'line_number' => 1,
                'unique_item_key' => 'ORD_LIFE_01:555:nomodel',
                'order_id' => 'ORD_LIFE_01',
                'item_id' => '555',
                'model_id' => '',
                'item_name' => 'Tai nghe Bluetooth',
                'shopee_status' => $status,
                'item_status' => $status,
                'invalid_reason' => $reason,
                'order_amount_vnd' => 400000,
                'gross_commission_vnd' => $netVnd > 0 ? $netVnd + 5000 : 0,
                'mcn_fee_vnd' => $netVnd > 0 ? 5000 : 0,
                'net_commission_float' => (float) $netVnd,
                'net_commission_vnd' => $netVnd,
                'sub1' => $member->attribution_code,
                'sub2' => 'cb',
                'sub3' => 'web',
                'sub4' => null,
                'sub5' => null,
                'ordered_at' => now()->subDays(3),
                'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                'raw_row' => ['status' => $status],
            ]],
        ];

        // 1. Insert as Unpaid
        $import->commitParsed($makeRow('Unpaid', 30000));
        // 2. Transition to Paid (still pending)
        $import->commitParsed($makeRow('Paid', 30000));
        // 3. Transition to Completed (ready)
        $import->commitParsed($makeRow('Completed', 30000));

        $order = CashbackOrder::query()->where('order_id', 'ORD_LIFE_01')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);

        // 4. Already auto-unlocked; repeat unlock stays idempotent.
        $this->assertFalse($wallet->unlockOrder($order, $admin, notifyTelegram: false));

        // 5. Post-unlock clawback
        $import->commitParsed($makeRow('Cancelled', 0, 'Người mua trả hàng hoàn tiền'));

        $order->refresh();
        $events = $order->events()->get();

        $this->assertSame(
            [
                CashbackOrderEvent::TYPE_SYNCED,
                CashbackOrderEvent::TYPE_STATUS_CHANGED,
                CashbackOrderEvent::TYPE_STATUS_CHANGED,
                CashbackOrderEvent::TYPE_UNLOCKED,
                CashbackOrderEvent::TYPE_CLAWBACK,
            ],
            $events->pluck('event_type')->all(),
        );

        foreach ($events as $event) {
            $summary = $event->toBuyerSummary();
            $this->assertArrayNotHasKey('gross_commission_vnd', $summary);
            $this->assertArrayNotHasKey('mcn_fee_vnd', $summary);
            $this->assertArrayNotHasKey('net_commission_vnd', $summary);
            $this->assertStringNotContainsString('35000', (string) ($summary['note'] ?? ''));
            $this->assertStringNotContainsString('30000', (string) ($summary['note'] ?? ''));
            $this->assertStringNotContainsString('70%', (string) ($summary['note'] ?? ''));
        }

        // Also test attribution approval records a buyer-safe event
        $reviewOrder = CashbackOrder::create([
            'unique_item_key' => 'ORD_REV_01:777:nomodel',
            'user_id' => null,
            'attribution_review' => true,
            'order_id' => 'ORD_REV_01',
            'item_id' => '777',
            'item_name' => 'Đơn chờ đối soát',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 0,
            'cashback_amount_vnd' => 0,
            'unlocked_amount_vnd' => 0,
        ]);

        $import->approveAttributionReview($reviewOrder, $member, $admin, 'Xác nhận thủ công mã nội bộ 70% hoa hồng');
        $reviewEvent = $reviewOrder->events()->first();
        $this->assertNotNull($reviewEvent);
        $this->assertSame(CashbackOrderEvent::TYPE_ATTRIBUTION_APPROVED, $reviewEvent->event_type);
        $this->assertStringNotContainsString('70%', (string) $reviewEvent->note);
    }

    public function test_zero_row_sync_returns_empty_success_updates_freshness_and_skips_admin_warning(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_EMPTY_KEY',
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response([
                'ok' => true,
                'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => 0],
                'summary' => ['orders' => 0, 'gmv' => 0, 'estimated_total_commission' => 0],
                'data' => [],
            ], 200),
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $res = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-07']);

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['empty']);
        $this->assertNull($res['batch']);
        $this->assertNull($res['error']);

        $fresh = AppSetting::current(fresh: true);
        $this->assertNotNull($fresh->last_reconciled_at);
        $this->assertNotNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertSame('empty', $fresh->orderSyncTelemetry()['last_status']);

        // CLI primary command & shopee:sync-orders alias both exit 0 with zero admin warning notifications
        $this->artisan('addlivetag:sync-conversions', ['--from' => '2026-12-01', '--to' => '2026-12-07'])
            ->assertExitCode(0);
        $this->artisan('shopee:sync-orders', ['--from' => '2026-12-01', '--to' => '2026-12-07'])
            ->assertExitCode(0);

        $this->assertSame(0, $admin->notifications()->count());
    }

    public function test_cookie_expired_and_rate_limit_failures_record_error_telemetry_and_notify_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_ERR_KEY',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::sequence()
                ->push(['ok' => false, 'error' => 'cookie_expired'], 400)
                ->push(['ok' => false, 'error' => 'rate_limited'], 429, ['Retry-After' => '45']),
        ]);

        $this->artisan('addlivetag:sync-conversions', ['--from' => '2026-12-01', '--to' => '2026-12-07'])
            ->assertExitCode(1);

        $telemetry = AppSetting::current(fresh: true)->orderSyncTelemetry();
        $this->assertSame('error', $telemetry['last_status']);
        $this->assertSame('cookie_expired', $telemetry['last_error_code']);
        $this->assertStringContainsString('Cookie affiliate', (string) $telemetry['last_error']);

        $this->assertSame(1, $admin->notifications()->count());
        $notifData = $admin->notifications()->first()?->data ?? [];
        $this->assertStringContainsString('cookie_expired', (string) ($notifData['body'] ?? ''));

        // Next call hits 429 -> sets cooldown and short-circuits subsequent call without extra HTTP hit
        $client = app(AddLiveTagClient::class);
        $rateLimited = $client->fetchConversions(['from' => '2026-12-01', 'to' => '2026-12-07']);
        $this->assertFalse($rateLimited['ok']);
        $this->assertSame('rate_limited', $rateLimited['error_code']);
        $this->assertGreaterThan(0, $client->conversionCooldownRemainingSeconds());

        $cachedCooldown = $client->fetchConversions(['from' => '2026-12-01', 'to' => '2026-12-07']);
        $this->assertFalse($cachedCooldown['ok']);
        $this->assertSame('rate_limited', $cachedCooldown['error_code']);
        Http::assertSentCount(2);
    }

    public function test_addlivetag_sub_id2_to_5_fallback_and_pagination_without_meta_total(): void
    {
        Queue::fake();
        $member = User::factory()->create();
        $convertedLink = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17335480149',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=x',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 85,
        ]);
        $convertedLink->update([
            'sub_id' => "{$member->attribution_code}-cb-web-{$convertedLink->attribution_code}-promo5",
        ]);
        $convertedLink->refresh();

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
            'shopee_data_api_key' => 'ALT_SUB_KEY',
        ]);

        $page1Items = [];
        for ($i = 1; $i <= 200; $i++) {
            $page1Items[] = [
                'order_sn' => 'ORD_PG1_'.$i,
                'item_id' => '200',
                'item_name' => 'SP Page 1 #'.$i,
                'order_value' => '100000',
                'commission' => '10000',
                'mcn_fee' => '0',
                'status_code' => 'pending',
                'purchase_time' => 1796870400,
            ];
        }
        $page2Items = [[
            'order_sn' => 'ORD_SUB4_LINKED',
            'item_id' => '200',
            'model_id' => 'MOD_99',
            'item_name' => 'SP Fallback Sub4',
            'qty' => 2,
            'order_value' => '200000',
            'commission' => '25000',
            'mcn_fee' => '5000',
            'status_code' => 'paid',
            'item_status' => 'Paid',
            'buyer_type' => 'NEW',
            'utm' => '',
            'sub_id1' => $member->attribution_code,
            'sub_id2' => 'cb',
            'sub_id3' => 'web',
            'sub_id4' => $convertedLink->attribution_code,
            'sub_id5' => 'promo5',
            'click_time' => 1796860000,
            'purchase_time' => 1796870400,
            'complete_time' => 0,
        ]];

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => function (Request $request) use ($page1Items, $page2Items) {
                $page = (int) ($request->data()['page'] ?? 1);
                if ($page === 1) {
                    return Http::response([
                        'ok' => true,
                        'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200], // meta.total intentionally absent
                        'summary' => ['orders' => 200],
                        'data' => $page1Items,
                    ], 200);
                }

                return Http::response([
                    'ok' => true,
                    'meta' => ['type' => 'items', 'page' => 2, 'page_size' => 200],
                    'summary' => ['orders' => 1],
                    'data' => $page2Items,
                ], 200);
            },
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $res = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-10']);

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['fetched_pages']);
        $this->assertSame(201, $res['batch']->inserted_rows);

        $linkedOrder = CashbackOrder::query()->where('order_id', 'ORD_SUB4_LINKED')->firstOrFail();
        $this->assertSame($convertedLink->id, $linkedOrder->converted_link_id);
        $this->assertSame(85, $linkedOrder->cashback_rate_percent);
        $this->assertSame(17000, $linkedOrder->cashback_amount_vnd); // floor(20000 * 85 / 100)
        $this->assertSame('Paid', $linkedOrder->shopee_status);
        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $linkedOrder->payout_status);
        $this->assertSame('MOD_99', $linkedOrder->model_id);
        $this->assertSame(25000, $linkedOrder->gross_commission_vnd);
        $this->assertSame(5000, $linkedOrder->mcn_fee_vnd);
        $this->assertSame(2, $linkedOrder->quantity);
        $this->assertSame('promo5', $linkedOrder->sub5);
        $this->assertNotNull($linkedOrder->clicked_at);
    }

    public function test_addlivetag_chunks_long_lookback_windows_and_enforces_commit_lock(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_CHUNK_KEY',
        ]);

        $seenRanges = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => function (Request $request) use (&$seenRanges) {
                $seenRanges[] = [$request->data()['from'], $request->data()['to']];

                return Http::response([
                    'ok' => true,
                    'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => 0],
                    'summary' => [],
                    'data' => [],
                ], 200);
            },
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $chunkRes = $sync->dryRun(['from' => '2026-11-01', 'to' => '2026-12-05']);

        $this->assertTrue($chunkRes['ok']);
        $this->assertSame([
            ['2026-11-01', '2026-11-15'],
            ['2026-11-16', '2026-11-30'],
            ['2026-12-01', '2026-12-05'],
        ], $seenRanges);

        // Overlap Cache::lock prevents concurrent commits without sending any HTTP request
        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $lockedRes = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-05']);
            $this->assertFalse($lockedRes['ok']);
            $this->assertSame('locked', $lockedRes['error_code']);
        } finally {
            $lock->release();
        }
        Http::assertSentCount(3);
    }

    public function test_shopee_open_api_conversion_report_sync_and_auto_provider_fallback(): void
    {
        Queue::fake();
        $member = User::factory()->create();

        // Only Open API configured -> auto mode falls back cleanly to shopee_open_api
        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
            'shopee_data_api_key' => null,
            'shopee_open_api_app_id' => '173999888',
            'shopee_open_api_secret' => 'OPEN_API_SECRET_XYZ',
        ]);

        $settings = AppSetting::current(fresh: true);
        $sync = app(AddLiveTagConversionSyncService::class);
        $this->assertTrue($settings->canAutoSyncShopeeOrders());
        $this->assertSame('shopee_open_api', $sync->resolveProvider([], $settings));

        $capturedAuthHeaders = [];
        $capturedBodies = [];

        Http::preventStrayRequests();
        Http::fake([
            'https://open-api.affiliate.shopee.vn/graphql' => function (Request $request) use ($member, &$capturedAuthHeaders, &$capturedBodies) {
                $capturedAuthHeaders[] = (string) $request->header('Authorization')[0];
                $body = (string) $request->body();
                $capturedBodies[] = $body;

                if (! str_contains($body, 'SCROLL_PAGE_2')) {
                    return Http::response([
                        'data' => [
                            'conversionReport' => [
                                'nodes' => [[
                                    'conversionId' => 'CONV_01',
                                    'clickTime' => 1796860000,
                                    'purchaseTime' => 1796870400,
                                    'conversionStatus' => 'PENDING',
                                    'buyerType' => 'NEW',
                                    'utmContent' => "{$member->attribution_code}-cb-web",
                                    'totalCommission' => '30000',
                                    'mcnManagementFee' => '6000',
                                    'orders' => [[
                                        'orderId' => 'OAPI_PAID_01',
                                        'orderStatus' => 'PAID',
                                        'completeTime' => 0,
                                        'actualAmount' => '300000',
                                        'items' => [[
                                            'itemId' => '8001',
                                            'modelId' => 'M8001',
                                            'itemName' => 'SP Open API Paid',
                                            'itemPrice' => '300000',
                                            'qty' => 1,
                                            'itemStatus' => 'PENDING',
                                            'fraudStatus' => 'UNVERIFIED',
                                            'itemTotalCommission' => '30000',
                                        ]],
                                    ]],
                                ]],
                                'pageInfo' => [
                                    'limit' => 500,
                                    'hasNextPage' => true,
                                    'scrollId' => 'SCROLL_PAGE_2',
                                ],
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'data' => [
                        'conversionReport' => [
                            'nodes' => [[
                                'conversionId' => 'CONV_02',
                                'clickTime' => 1796861000,
                                'purchaseTime' => 1796875000,
                                'conversionStatus' => 'COMPLETED',
                                'buyerType' => 'EXISTING',
                                'utmContent' => "{$member->attribution_code}-cb-web",
                                'totalCommission' => '50000',
                                'mcnManagementFee' => '10000',
                                'orders' => [[
                                    'orderId' => 'OAPI_DONE_02',
                                    'orderStatus' => 'COMPLETED',
                                    'completeTime' => 1796950000,
                                    'actualAmount' => '500000',
                                    'items' => [[
                                        'itemId' => '8002',
                                        'modelId' => 'M8002',
                                        'itemName' => 'SP Open API Done',
                                        'itemPrice' => '500000',
                                        'qty' => 1,
                                        'itemStatus' => 'COMPLETED',
                                        'fraudStatus' => 'VERIFIED',
                                        'itemTotalCommission' => '50000',
                                    ]],
                                ]],
                            ]],
                            'pageInfo' => [
                                'limit' => 500,
                                'hasNextPage' => false,
                                'scrollId' => '',
                            ],
                        ],
                    ],
                ], 200);
            },
        ]);

        $res = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-10']);

        $this->assertTrue($res['ok']);
        $this->assertSame(CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API, $res['provider']);
        $this->assertSame(2, $res['fetched_pages']);
        $this->assertSame(2, $res['batch']->inserted_rows);
        $this->assertCount(2, $capturedAuthHeaders);
        $this->assertMatchesRegularExpression('/^SHA256 Credential=173999888, Timestamp=\d+, Signature=[a-f0-9]{64}$/', $capturedAuthHeaders[0]);
        $page1Query = (string) (json_decode($capturedBodies[0], true)['query'] ?? '');
        $page2Query = (string) (json_decode($capturedBodies[1], true)['query'] ?? '');
        $this->assertStringContainsString('conversionReport(', $page1Query);
        $this->assertStringContainsString('scrollId: "SCROLL_PAGE_2"', $page2Query);

        $member->refresh();
        // Paid order: net 24,000 -> 70% = 16,800 pending; Done order: net 40,000 -> 70% = 28,000 unlocked
        $this->assertSame(16800, (int) $member->pending_balance);
        $this->assertSame(28000, (int) $member->available_balance);

        $this->assertDatabaseHas('cashback_orders', [
            'order_id' => 'OAPI_PAID_01',
            'sync_source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'shopee_status' => 'Paid',
            'gross_commission_vnd' => 30000,
            'mcn_fee_vnd' => 6000,
            'net_commission_vnd' => 24000,
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        $this->assertDatabaseHas('cashback_orders', [
            'order_id' => 'OAPI_DONE_02',
            'sync_source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'shopee_status' => 'Completed',
            'gross_commission_vnd' => 50000,
            'mcn_fee_vnd' => 10000,
            'net_commission_vnd' => 40000,
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
        ]);

        // When BOTH AddLiveTag primary key and Open API are configured, auto mode prefers AddLiveTag
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_PRIMARY']);
        $this->assertSame('addlivetag', $sync->resolveProvider([], AppSetting::current(fresh: true)));
    }

    public function test_shopee_open_api_graphql_permission_error_is_classified_distinctly(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => null,
            'shopee_open_api_app_id' => '173999888',
            'shopee_open_api_secret' => 'OPEN_API_SECRET_XYZ',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://open-api.affiliate.shopee.vn/graphql' => Http::response([
                'errors' => [[
                    'message' => 'App has no permission to access conversionReport',
                    'extensions' => ['code' => 10035],
                ]],
            ], 200),
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $permErr = $sync->commit(['from' => '2026-12-01', 'to' => '2026-12-05']);

        $this->assertFalse($permErr['ok']);
        $this->assertSame('permission_denied', $permErr['error_code']);
        $this->assertSame('permission_denied', AppSetting::current(fresh: true)->orderSyncTelemetry()['last_error_code']);
    }

    public function test_scheduled_commands_are_registered_and_respect_disabled_toggle(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());

        $regular = $events->first(
            fn ($event): bool => str_contains((string) $event->command, 'addlivetag:sync-conversions --scheduled')
                && ! str_contains((string) $event->command, '--deep')
                && ! str_contains((string) $event->command, '--all')
        );
        $deep = $events->first(
            fn ($event): bool => str_contains((string) $event->command, 'addlivetag:sync-conversions --scheduled --deep')
        );
        $initial = $events->first(
            fn ($event): bool => str_contains((string) $event->command, 'addlivetag:sync-conversions --scheduled --all')
        );

        $this->assertNotNull($regular, 'Regular scheduled order sync event should be registered.');
        $this->assertNotNull($deep, 'Daily deep reconciliation sync event should be registered.');
        $this->assertNotNull($initial, 'Initial full-history backfill sync event should be registered.');
        $this->assertSame('0 */6 * * *', $regular->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $regular->timezone);
        $this->assertSame('45 3 * * *', $deep->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $deep->timezone);
        $this->assertSame('*/5 * * * *', $initial->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $initial->timezone);

        // When disabled, `--scheduled` exits 0 without firing any HTTP request
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_KEY']);
        AppSetting::current(fresh: true)->applySectionPayload('shopee', ['shopee_order_sync_enabled' => false]);

        Http::preventStrayRequests();
        $this->artisan('addlivetag:sync-conversions', ['--scheduled' => true])
            ->assertExitCode(0);
    }
}

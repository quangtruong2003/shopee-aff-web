<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportShopeeReport;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeBrowserConversionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LgWorkerOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenFile = '';

    protected function tearDown(): void
    {
        if ($this->tokenFile !== '' && is_file($this->tokenFile)) {
            @unlink($this->tokenFile);
        }

        parent::tearDown();
    }

    private function provisionLgTokenAndAccount(string $affiliateId = '17335480149'): AffiliateAccount
    {
        $this->tokenFile = tempnam(sys_get_temp_dir(), 'lg-token-');
        file_put_contents($this->tokenFile, str_repeat('a', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $this->tokenFile);

        return AffiliateAccount::create([
            'name' => 'Main LG Account',
            'affiliate_id' => $affiliateId,
            'is_active' => true,
        ]);
    }

    public function test_auto_provider_prefers_lg_worker_when_provisioned_and_falls_back_otherwise(): void
    {
        $settings = AppSetting::current(fresh: true);
        $settings->update(['shopee_data_api_key' => 'primary-key-test']);
        $sync = app(AddLiveTagConversionSyncService::class);

        // Without local LG token, auto mode uses AddLiveTag.
        config()->set('shopee.browser_shortlink.lg_token_path', sys_get_temp_dir().'/missing-lg-token-'.uniqid());
        $this->assertSame('addlivetag', $sync->resolveProvider([], $settings->fresh()));

        // Once LG token + active affiliate account exist, auto mode prefers lg_worker.
        $this->provisionLgTokenAndAccount();
        $this->assertTrue($settings->fresh()->canAutoSyncShopeeOrders('lg_worker'));
        $this->assertSame('lg_worker', $sync->resolveProvider([], $settings->fresh()));
    }

    public function test_first_scheduled_sync_runs_full_history_via_lg_worker_then_switches_to_normal_lookback(): void
    {
        $this->provisionLgTokenAndAccount('17335480149');
        $settings = AppSetting::current(fresh: true);
        $settings->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);

        $member = User::factory()->create();
        $link = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17335480149',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/Abc123',
            'sub_id' => "{$member->attribution_code}-cb-web-placeholder",
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);
        $link->update(['sub_id' => "{$member->attribution_code}-cb-web-{$link->attribution_code}"]);

        $capturedPayloads = [];
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => function ($request) use (&$capturedPayloads, $member, $link) {
                $capturedPayloads[] = $request->data();

                return Http::response([
                    'ok' => true,
                    'affiliate_id' => '17335480149',
                    'mode' => 'rest_v3',
                    'fetched_pages' => 2,
                    'total_available' => 3,
                    'truncated' => false,
                    'summary' => ['orders' => 3, 'gmv' => 300000, 'estimated_total_commission' => 30000],
                    'items' => [
                        [
                            'order_sn' => 'LG_ORD_1',
                            'item_id' => '200',
                            'model_id' => 'M1',
                            'item_name' => 'Sản phẩm lịch sử 1',
                            'qty' => 1,
                            'order_value' => 100000,
                            'commission' => 12000,
                            'mcn_fee' => 2000,
                            'net_commission' => 10000,
                            'status' => 'Completed',
                            'item_status' => 'Completed',
                            'utm' => "{$member->attribution_code}-cb-web-{$link->attribution_code}",
                            'purchase_time' => now()->subDays(90)->timestamp,
                            'complete_time' => now()->subDays(80)->timestamp,
                        ],
                        [
                            'order_sn' => 'LG_ORD_2',
                            'item_id' => '201',
                            'model_id' => '',
                            'item_name' => 'Sản phẩm chưa gắn link 2',
                            'qty' => 2,
                            'order_value' => 150000,
                            'commission' => 15000,
                            'mcn_fee' => 0,
                            'net_commission' => 15000,
                            'status' => 'Pending',
                            'utm' => '',
                            'purchase_time' => now()->subDays(45)->timestamp,
                        ],
                        [
                            'order_sn' => 'LG_ORD_3',
                            'item_id' => '202',
                            'model_id' => '',
                            'item_name' => 'Sản phẩm chưa thanh toán 3',
                            'qty' => 1,
                            'order_value' => 50000,
                            'commission' => 5000,
                            'mcn_fee' => 0,
                            'net_commission' => 5000,
                            'status' => 'Unpaid',
                            'utm' => '',
                            'purchase_time' => now()->subDays(2)->timestamp,
                        ],
                    ],
                ], 200);
            },
        ]);

        $this->assertFalse(AppSetting::current(fresh: true)->hasCompletedInitialOrderSync());

        // 1st scheduled run must auto-trigger full history (`all_time: true`, ~365-day span).
        $this->artisan('addlivetag:sync-conversions --scheduled')
            ->assertExitCode(0);

        $this->assertCount(1, $capturedPayloads);
        $this->assertTrue((bool) ($capturedPayloads[0]['all_time'] ?? false));
        $spanDaysFirst = (int) round(($capturedPayloads[0]['to_ts'] - $capturedPayloads[0]['from_ts']) / 86400);
        $this->assertGreaterThanOrEqual(360, $spanDaysFirst);

        $this->assertTrue(AppSetting::current(fresh: true)->hasCompletedInitialOrderSync());
        $this->assertSame(3, CashbackOrder::query()->count());

        $ord1 = CashbackOrder::query()->where('order_id', 'LG_ORD_1')->firstOrFail();
        $this->assertSame($member->id, $ord1->user_id);
        $this->assertSame(CashbackOrderEvent::SOURCE_LG_WORKER, $ord1->sync_source);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $ord1->payout_status);
        $this->assertSame(7000, $ord1->cashback_amount_vnd);
        $this->assertSame(12000, $ord1->gross_commission_vnd);
        $this->assertSame(2000, $ord1->mcn_fee_vnd);
        $this->assertSame(1, $ord1->events()->count());

        $ord3 = CashbackOrder::query()->where('order_id', 'LG_ORD_3')->firstOrFail();
        $this->assertSame('Unpaid', $ord3->shopee_status);
        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $ord3->payout_status);

        // 2nd scheduled run uses regular 7-day lookback (`all_time: false`).
        $this->artisan('addlivetag:sync-conversions --scheduled')
            ->assertExitCode(0);

        $this->assertCount(2, $capturedPayloads);
        $this->assertFalse((bool) ($capturedPayloads[1]['all_time'] ?? false));
        $spanDaysSecond = (int) round(($capturedPayloads[1]['to_ts'] - $capturedPayloads[1]['from_ts']) / 86400);
        $this->assertLessThanOrEqual(9, $spanDaysSecond);
    }

    public function test_truncated_lg_worker_sync_resumes_from_stored_cursor_until_backfill_completes(): void
    {
        $this->provisionLgTokenAndAccount('17335480149');
        AppSetting::current(fresh: true)->update([
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        $payloads = [];
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => function ($request) use (&$payloads) {
                $data = $request->data();
                $payloads[] = $data;
                $hasCursor = is_array($data['cursor'] ?? null);

                if (! $hasCursor) {
                    return Http::response([
                        'ok' => true,
                        'affiliate_id' => '17335480149',
                        'mode' => 'rest_v3',
                        'fetched_pages' => 20,
                        'total_available' => 1200,
                        'truncated' => true,
                        'cursor' => [
                            'from_ts' => $data['from_ts'],
                            'to_ts' => $data['to_ts'],
                            'windows' => [[
                                'start' => $data['from_ts'],
                                'end' => $data['to_ts'],
                                'page' => 21,
                            ]],
                        ],
                        'summary' => ['orders' => 1, 'gmv' => 100000, 'estimated_total_commission' => 10000],
                        'items' => [[
                            'order_sn' => 'LG_CURSOR_1',
                            'item_id' => '700',
                            'item_name' => 'Trang đầu tiên',
                            'qty' => 1,
                            'order_value' => 100000,
                            'commission' => 10000,
                            'mcn_fee' => 0,
                            'net_commission' => 10000,
                            'status' => 'Completed',
                            'purchase_time' => now()->subDays(60)->timestamp,
                        ]],
                    ], 200);
                }

                $this->assertSame(21, $data['cursor']['windows'][0]['page']);

                return Http::response([
                    'ok' => true,
                    'affiliate_id' => '17335480149',
                    'mode' => 'rest_v3',
                    'fetched_pages' => 3,
                    'total_available' => 1200,
                    'truncated' => false,
                    'cursor' => null,
                    'summary' => ['orders' => 1, 'gmv' => 50000, 'estimated_total_commission' => 5000],
                    'items' => [[
                        'order_sn' => 'LG_CURSOR_2',
                        'item_id' => '701',
                        'item_name' => 'Trang tiếp theo',
                        'qty' => 1,
                        'order_value' => 50000,
                        'commission' => 5000,
                        'mcn_fee' => 0,
                        'net_commission' => 5000,
                        'status' => 'Completed',
                        'purchase_time' => now()->subDays(90)->timestamp,
                    ]],
                ], 200);
            },
        ]);

        $this->artisan('addlivetag:sync-conversions', ['--all' => true])->assertExitCode(0);

        $this->assertCount(1, $payloads);
        $this->assertArrayNotHasKey('cursor', $payloads[0]);
        $first = AppSetting::current(fresh: true);
        $this->assertFalse($first->hasCompletedInitialOrderSync());
        $this->assertNull($first->last_reconciled_at);
        $this->assertNull($first->addlivetag_last_conversion_sync_at);
        $this->assertIsArray($first->extra('_order_sync_lg_conversion_cursor'));
        $this->assertTrue(CashbackOrder::query()->where('order_id', 'LG_CURSOR_1')->exists());

        $this->artisan('addlivetag:sync-conversions', ['--all' => true])->assertExitCode(0);

        $this->assertCount(2, $payloads);
        $this->assertIsArray($payloads[1]['cursor'] ?? null);
        $this->assertSame(21, $payloads[1]['cursor']['windows'][0]['page']);
        $second = AppSetting::current(fresh: true);
        $this->assertTrue($second->hasCompletedInitialOrderSync());
        $this->assertNotNull($second->last_reconciled_at);
        $this->assertNotNull($second->addlivetag_last_conversion_sync_at);
        $this->assertNull($second->extra('_order_sync_lg_conversion_cursor'));
        $this->assertTrue(CashbackOrder::query()->where('order_id', 'LG_CURSOR_2')->exists());
    }

    public function test_lg_worker_login_required_records_structured_error_telemetry(): void
    {
        $this->provisionLgTokenAndAccount('17335480149');
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => Http::response([
                'ok' => false,
                'status' => 'login_required',
                'error_code' => 'login_required',
                'error' => 'LG Shopee session expired.',
            ], 503),
        ]);

        $this->artisan('addlivetag:sync-conversions --scheduled')
            ->assertExitCode(1);

        $settings = AppSetting::current(fresh: true);
        $this->assertFalse($settings->hasCompletedInitialOrderSync());
        $telemetry = $settings->orderSyncTelemetry();
        $this->assertSame('error', $telemetry['last_status']);
        $this->assertSame(CashbackOrderEvent::SOURCE_LG_WORKER, $telemetry['last_source']);
        $this->assertSame('login_required', $telemetry['last_error_code']);
    }

    public function test_import_shopee_report_supports_all_time_lg_worker_dry_run(): void
    {
        $this->provisionLgTokenAndAccount('17335480149');
        $admin = User::factory()->create(['is_admin' => true]);

        $captured = null;
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => function ($request) use (&$captured) {
                $captured = $request->data();

                return Http::response([
                    'ok' => true,
                    'affiliate_id' => '17335480149',
                    'mode' => 'rest_v3',
                    'fetched_pages' => 1,
                    'total_available' => 1,
                    'truncated' => false,
                    'summary' => ['orders' => 1, 'gmv' => 50000, 'estimated_total_commission' => 5000],
                    'items' => [[
                        'order_sn' => 'LG_ALL_TIME_1',
                        'item_id' => '555',
                        'item_name' => 'Đơn lịch sử cũ',
                        'qty' => 1,
                        'order_value' => 50000,
                        'commission' => 5000,
                        'mcn_fee' => 0,
                        'net_commission' => 5000,
                        'status' => 'Completed',
                        'purchase_time' => now()->subDays(180)->timestamp,
                    ]],
                ], 200);
            },
        ]);

        $this->actingAs($admin);

        Livewire::test(ImportShopeeReport::class)
            ->set('activeMode', 'api')
            ->set('syncAllTime', true)
            ->call('runApiSyncDryRun')
            ->assertSet('preview.total_rows', 1)
            ->assertSet('preview.inserted_rows', 1);

        $this->assertNotNull($captured);
        $this->assertTrue((bool) ($captured['all_time'] ?? false));
        $spanDays = (int) round(($captured['to_ts'] - $captured['from_ts']) / 86400);
        $this->assertGreaterThanOrEqual(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS - 1, $spanDays);
    }
}

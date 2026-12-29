<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportShopeeReport;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ReferralService;
use App\Services\SeoHealthMonitor;
use App\Services\ShopeeBrowserConversionClient;
use App\Services\ShopeeOpenApiConversionClient;
use App\Services\ShopeeReportImportService;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Lock;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class SyncHardeningTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        Cache::forget(AddLiveTagClient::CONVERSION_COOLDOWN_CACHE_KEY);
        Cache::forget(ShopeeOpenApiConversionClient::COOLDOWN_CACHE_KEY);
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);
    }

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

    private function addLiveTagResponse(array $items, int $total): array
    {
        return [
            'ok' => true,
            'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => $total],
            'summary' => ['orders' => count($items), 'gmv' => 0, 'estimated_total_commission' => 0],
            'data' => $items,
        ];
    }

    private function addLiveTagItem(string $orderId, string $status = 'Completed'): array
    {
        return [
            'order_sn' => $orderId,
            'item_id' => '99001',
            'model_id' => '',
            'item_name' => 'Sản phẩm đồng bộ '.$orderId,
            'qty' => 1,
            'order_value' => '100000',
            'commission' => '10000',
            'mcn_fee' => '0',
            'status_code' => $status,
            'purchase_time' => 1796870400,
        ];
    }

    public function test_open_api_prefers_net_commission_and_caps_gross_before_mcn(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => null,
            'shopee_open_api_app_id' => '173999888',
            'shopee_open_api_secret' => 'OPEN_API_SECRET_XYZ',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://open-api.affiliate.shopee.vn/graphql' => Http::response([
                'data' => [
                    'conversionReport' => [
                        'nodes' => [
                            [
                                'conversionId' => 'CONV_NET_1',
                                'clickTime' => 1796860000,
                                'purchaseTime' => 1796870400,
                                'conversionStatus' => 'COMPLETED',
                                'buyerType' => 'NEW',
                                'utmContent' => 'member-cb-web',
                                'totalCommission' => '50000',
                                'shopeeCommissionCapped' => '40000',
                                'mcnManagementFee' => '5000',
                                'netCommission' => '36000',
                                'orders' => [[
                                    'orderId' => 'OAPI_NET_1',
                                    'orderStatus' => 'COMPLETED',
                                    'completeTime' => 1796950000,
                                    'actualAmount' => '500000',
                                    'items' => [[
                                        'itemId' => '8101',
                                        'modelId' => 'M1',
                                        'itemName' => 'SP net',
                                        'itemPrice' => '500000',
                                        'qty' => 1,
                                        'itemStatus' => 'COMPLETED',
                                        'fraudStatus' => 'VERIFIED',
                                        'itemTotalCommission' => '50000',
                                        'itemShopeeCommissionCapped' => '40000',
                                        'itemNetCommission' => '36000',
                                    ]],
                                ]],
                            ],
                            [
                                'conversionId' => 'CONV_CAP_2',
                                'clickTime' => 1796860000,
                                'purchaseTime' => 1796870400,
                                'conversionStatus' => 'PENDING',
                                'buyerType' => 'NEW',
                                'utmContent' => 'member-cb-web',
                                'totalCommission' => '50000',
                                'shopeeCommissionCapped' => '40000',
                                'mcnManagementFee' => '5000',
                                'orders' => [[
                                    'orderId' => 'OAPI_CAP_2',
                                    'orderStatus' => 'PENDING',
                                    'completeTime' => 0,
                                    'actualAmount' => '500000',
                                    'items' => [[
                                        'itemId' => '8102',
                                        'modelId' => 'M2',
                                        'itemName' => 'SP capped',
                                        'itemPrice' => '500000',
                                        'qty' => 1,
                                        'itemStatus' => 'PENDING',
                                        'fraudStatus' => 'UNVERIFIED',
                                        'itemTotalCommission' => '50000',
                                        'itemShopeeCommissionCapped' => '40000',
                                    ]],
                                ]],
                            ],
                        ],
                        'pageInfo' => ['limit' => 500, 'hasNextPage' => false, 'scrollId' => ''],
                    ],
                ],
            ], 200),
        ]);

        $res = app(ShopeeOpenApiConversionClient::class)->fetchNormalizedConversions([
            'from' => '2026-12-01',
            'to' => '2026-12-10',
        ]);

        $this->assertTrue($res['ok']);
        $rows = collect($res['parsed']['rows'])->keyBy('order_id');

        // Explicit totalCommission is not truncated by the Shopee-only cap; net wins and fee is derived once.
        $this->assertSame(50000, $rows['OAPI_NET_1']['gross_commission_vnd']);
        $this->assertSame(36000, $rows['OAPI_NET_1']['net_commission_vnd']);
        $this->assertSame(14000, $rows['OAPI_NET_1']['mcn_fee_vnd']);

        // Without an explicit net, total 50,000 minus MCN fee 5,000 yields 45,000 (Xtra is never cut by Shopee cap).
        $this->assertSame(50000, $rows['OAPI_CAP_2']['gross_commission_vnd']);
        $this->assertSame(45000, $rows['OAPI_CAP_2']['net_commission_vnd']);
        $this->assertSame(5000, $rows['OAPI_CAP_2']['mcn_fee_vnd']);
    }

    public function test_truncated_or_filtered_sync_never_marks_backfill_or_reconciled(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_HARDENING_KEY',
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => function ($request) {
                $page = (int) ($request->data()['page'] ?? 1);

                return Http::response($this->addLiveTagResponse(
                    [$this->addLiveTagItem('TRUNC_PAGE_'.$page, 'pending')],
                    6000,
                ), 200);
            },
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $truncated = $sync->commit([
            'from' => '2026-12-01',
            'to' => '2026-12-01',
            'all_time' => true,
        ]);

        $this->assertTrue($truncated['ok']);
        $this->assertTrue($truncated['truncated']);
        $this->assertTrue($truncated['partial']);
        $this->assertSame(25, $truncated['fetched_pages']);

        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertTrue((bool) ($fresh->orderSyncTelemetry()['last_summary']['truncated'] ?? false));
        $this->assertTrue((bool) ($fresh->orderSyncTelemetry()['last_summary']['partial'] ?? false));

        // Narrowing filters must also avoid marking reconciled/backfill even when all_time is set.
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response(
                $this->addLiveTagResponse([$this->addLiveTagItem('FILTERED_ONE', 'pending')], 1),
                200,
            ),
        ]);

        $filtered = $sync->commit([
            'from' => '2026-12-01',
            'to' => '2026-12-02',
            'all_time' => true,
            'status' => 'pending',
        ]);

        $this->assertTrue($filtered['ok']);
        $this->assertTrue($filtered['partial']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertTrue((bool) ($fresh->orderSyncTelemetry()['last_summary']['partial'] ?? false));
    }

    public function test_narrow_history_range_or_account_filter_never_marks_backfill_or_reconciled(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_NARROW_KEY',
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response(
                $this->addLiveTagResponse([$this->addLiveTagItem('NARROW_ONE', 'pending')], 1),
                200,
            ),
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);

        $narrowRange = $sync->commit([
            'from' => '2026-12-01',
            'to' => '2026-12-01',
            'all_time' => true,
        ]);
        $this->assertTrue($narrowRange['ok']);
        $this->assertTrue($narrowRange['partial']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);

        $fullFrom = now('Asia/Ho_Chi_Minh')->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d');
        $fullTo = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $accountFiltered = $sync->commit([
            'from' => $fullFrom,
            'to' => $fullTo,
            'all_time' => true,
            'account_id' => '17335480149',
        ]);
        $this->assertTrue($accountFiltered['ok']);
        $this->assertTrue($accountFiltered['partial']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
    }

    public function test_all_rows_failed_sync_never_marks_reconciled_or_backfill(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_ALL_ROWS_FAILED_KEY',
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        $invalidItem = $this->addLiveTagItem('', 'Completed');
        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response(
                $this->addLiveTagResponse([$invalidItem], 1),
                200,
            ),
        ]);

        $res = app(AddLiveTagConversionSyncService::class)->commit([
            'from' => now('Asia/Ho_Chi_Minh')->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d'),
            'to' => now('Asia/Ho_Chi_Minh')->format('Y-m-d'),
            'all_time' => true,
        ]);

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['partial']);
        $batch = $res['batch'];
        $this->assertNotNull($batch);
        $this->assertGreaterThan(0, (int) $batch->total_rows);
        $this->assertSame((int) $batch->total_rows, (int) $batch->skipped_rows);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertTrue((bool) ($fresh->orderSyncTelemetry()['last_summary']['partial'] ?? false));
    }

    public function test_failed_sync_never_marks_reconciled_or_backfill(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => 'ALT_ERROR_NOMARK_KEY',
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response([
                'ok' => false,
                'error' => 'cookie_expired',
            ], 400),
        ]);

        $res = app(AddLiveTagConversionSyncService::class)->commit([
            'from' => now('Asia/Ho_Chi_Minh')->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d'),
            'to' => now('Asia/Ho_Chi_Minh')->format('Y-m-d'),
            'all_time' => true,
        ]);

        $this->assertFalse($res['ok']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertSame('error', $fresh->orderSyncTelemetry()['last_status']);
    }

    public function test_lg_worker_truncated_response_does_not_complete_initial_backfill(): void
    {
        $this->provisionLgTokenAndAccount();
        AppSetting::current(fresh: true)->update([
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => Http::response([
                'ok' => true,
                'affiliate_id' => '17335480149',
                'mode' => 'rest_v3',
                'fetched_pages' => 20,
                'total_available' => 1200,
                'truncated' => true,
                'partial_error' => 'Chạm giới hạn số trang mỗi cửa sổ.',
                'summary' => ['orders' => 1, 'gmv' => 100000, 'estimated_total_commission' => 10000],
                'items' => [[
                    'order_sn' => 'LG_TRUNC_1',
                    'item_id' => '200',
                    'item_name' => 'Sản phẩm bị cắt',
                    'qty' => 1,
                    'order_value' => 100000,
                    'commission' => 10000,
                    'mcn_fee' => 0,
                    'net_commission' => 10000,
                    'status' => 'Completed',
                    'purchase_time' => now()->subDays(120)->timestamp,
                ]],
            ], 200),
        ]);

        $res = app(AddLiveTagConversionSyncService::class)->commit([
            'from' => now()->subDays(365)->format('Y-m-d'),
            'to' => now()->format('Y-m-d'),
            'all_time' => true,
        ]);

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['truncated']);
        $this->assertTrue($res['partial']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertFalse($fresh->hasCompletedInitialOrderSync());
        $this->assertNull($fresh->last_reconciled_at);
        $this->assertNull($fresh->addlivetag_last_conversion_sync_at);
        $this->assertTrue((bool) ($fresh->orderSyncTelemetry()['last_summary']['truncated'] ?? false));
    }

    public function test_scheduled_command_skips_quietly_when_sync_lock_is_held(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_LOCK_CMD_KEY']);

        Http::preventStrayRequests();

        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('addlivetag:sync-conversions', ['--all' => true])
                ->assertExitCode(0);
        } finally {
            $lock->release();
        }

        $this->assertSame(0, $admin->notifications()->count());
        Http::assertNothingSent();
    }

    public function test_lock_is_refreshed_per_page_and_lost_lock_aborts_before_commit(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_LOST_LOCK_KEY']);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => function () {
                // Simulate the lock expiring/being taken by another process mid-sync.
                Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, 60)->forceRelease();

                return Http::response(
                    $this->addLiveTagResponse([$this->addLiveTagItem('LOCK_LOST_1', 'pending')], 400),
                    200,
                );
            },
        ]);

        $res = app(AddLiveTagConversionSyncService::class)->commit([
            'from' => '2026-12-01',
            'to' => '2026-12-02',
        ]);

        $this->assertFalse($res['ok']);
        $this->assertSame('lock_lost', $res['error_code']);
        $this->assertNull($res['batch']);
        $this->assertSame(0, CashbackOrder::query()->count());
        Http::assertSentCount(1);
    }

    public function test_lock_refresh_noop_does_not_abort_lg_worker_sync(): void
    {
        $this->provisionLgTokenAndAccount();

        $lock = new class extends Lock
        {
            public function __construct()
            {
                parent::__construct('shopee.conversion_sync', 3600, 'owner');
            }

            public function acquire()
            {
                return true;
            }

            public function release()
            {
                return true;
            }

            protected function getCurrentOwner()
            {
                return $this->owner;
            }

            public function forceRelease()
            {
                return true;
            }

            public function refresh($seconds = null)
            {
                // Mirrors MySQL returning 0 affected rows for a same-second expiry refresh.
                return false;
            }
        };

        $store = new class(app('db')->connection(), 'cache', (string) config('cache.prefix'), 'cache_locks') extends DatabaseStore
        {
            public Lock $testLock;

            public function lock($name, $seconds = 0, $owner = null)
            {
                return $this->testLock;
            }
        };
        $store->testLock = $lock;

        $originalCache = app('cache');
        Cache::swap(new Repository($store));

        try {
            Http::preventStrayRequests();
            Http::fake([
                'http://127.0.0.1:8767/v1/conversions' => Http::response([
                    'ok' => true,
                    'affiliate_id' => '17335480149',
                    'mode' => 'rest_v3',
                    'fetched_pages' => 1,
                    'total_available' => 1,
                    'truncated' => false,
                    'items' => [[
                        'order_sn' => 'LG_REFRESH_NOOP_1',
                        'item_id' => '1001',
                        'item_name' => 'Sản phẩm test',
                        'qty' => 1,
                        'order_value' => 100000,
                        'commission' => 10000,
                        'mcn_fee' => 0,
                        'net_commission' => 10000,
                        'status' => 'Completed',
                        'purchase_time' => now()->subDay()->timestamp,
                    ]],
                ], 200),
            ]);

            $res = app(AddLiveTagConversionSyncService::class)->commit([
                'from' => now()->subDays(2)->format('Y-m-d'),
                'to' => now()->format('Y-m-d'),
                'provider' => 'lg_worker',
            ]);
        } finally {
            Cache::swap($originalCache);
        }

        $this->assertTrue($res['ok']);
        $this->assertNull($res['error_code']);
        $this->assertNotNull($res['batch']);
        $this->assertSame(1, CashbackOrder::query()->where('order_id', 'LG_REFRESH_NOOP_1')->count());
    }

    public function test_api_commit_refuses_when_source_rows_changed_since_dry_run(): void
    {
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_DIGEST_KEY']);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::sequence()
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('DIGEST_A')], 1), 200)
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('DIGEST_B')], 1), 200)
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('DIGEST_B')], 1), 200)
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('DIGEST_B')], 1), 200),
        ]);

        $sync = app(AddLiveTagConversionSyncService::class);
        $filters = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        $dry = $sync->dryRun($filters);

        $this->assertTrue($dry['ok']);
        $this->assertIsString($dry['digest']);

        $mismatch = $sync->commit($filters, expectedDigest: $dry['digest']);
        $this->assertFalse($mismatch['ok']);
        $this->assertSame('preview_mismatch', $mismatch['error_code']);
        $this->assertNull($mismatch['batch']);
        $this->assertSame('preview_mismatch', AppSetting::current(fresh: true)->orderSyncTelemetry()['last_error_code']);
        $this->assertSame(0, CashbackOrder::query()->count());

        // Re-running dry-run against current rows produces a matching digest and allows the commit.
        $freshDry = $sync->dryRun($filters);
        $this->assertTrue($freshDry['ok']);
        $commit = $sync->commit($filters, expectedDigest: $freshDry['digest']);
        $this->assertTrue($commit['ok']);
        $this->assertSame(1, CashbackOrder::query()->where('order_id', 'DIGEST_B')->count());
    }

    public function test_import_page_rejects_stale_api_preview_and_clears_staged_state(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_UI_DIGEST_KEY']);

        Http::preventStrayRequests();
        Http::fake([
            'https://addlivetag.com/api/v1/conversions.php*' => Http::sequence()
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('UI_DIGEST_A')], 1), 200)
                ->push($this->addLiveTagResponse([$this->addLiveTagItem('UI_DIGEST_B')], 1), 200),
        ]);

        $component = Livewire::actingAs($admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-01')
            ->set('syncTo', '2026-12-07')
            ->call('runApiSyncDryRun')
            ->assertSet('previewSource', 'api');

        $this->assertNotNull($component->get('stagedApiDigest'));

        $component->callAction('commitImport')
            ->assertHasNoActionErrors()
            ->assertSet('preview', null)
            ->assertSet('stagedApiDigest', null)
            ->assertNotified('Bản xem trước đã lỗi thời');

        $this->assertSame(0, CashbackOrder::query()->count());
    }

    public function test_file_import_commit_is_blocked_while_sync_lock_is_held(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::fake('local');

        $component = $this->stageFileImport($admin);

        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $component->callAction('commitImport', data: [])
                ->assertHasNoActionErrors()
                ->assertNotified('Đang có tiến trình đồng bộ đơn hàng Shopee khác chạy song song');
            $this->assertSame(0, ImportBatch::query()->count());
            $this->assertSame(0, CashbackOrder::query()->count());
        } finally {
            $lock->release();
        }
    }

    public function test_nonexistent_calendar_dates_are_rejected_by_page_and_service(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'ALT_DATE_KEY']);

        $syncMock = Mockery::mock(AddLiveTagConversionSyncService::class);
        $syncMock->shouldNotReceive('dryRun');
        $this->app->instance(AddLiveTagConversionSyncService::class, $syncMock);

        Livewire::actingAs($admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-02-31')
            ->set('syncTo', '2026-03-05')
            ->call('runApiSyncDryRun')
            ->assertHasErrors(['syncFrom'])
            ->assertSet('preview', null);

        Livewire::actingAs($admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-01')
            ->set('syncTo', '2026-13-01')
            ->call('runApiSyncDryRun')
            ->assertHasErrors(['syncTo'])
            ->assertSet('preview', null);

        $real = new AddLiveTagConversionSyncService(app(AddLiveTagClient::class), app(ShopeeReportImportService::class));
        $res = $real->dryRun(['from' => '2026-02-31', 'to' => '2026-03-05']);
        $this->assertFalse($res['ok']);
        $this->assertSame('invalid_range', $res['error_code']);
    }

    public function test_failed_dry_run_deletes_uploaded_report_file(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::fake('local');

        $file = UploadedFile::fake()->createWithContent('broken.csv', "Item Name,Value\nfoo,1\n");

        Livewire::actingAs($admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('data.report_file', $file)
            ->call('runDryRun')
            ->assertSet('stagedRelativePath', null)
            ->assertSet('preview', null);

        $this->assertSame([], Storage::disk('local')->allFiles('shopee-imports'));
        $this->assertNull(session('admin.import_snapshot'));
    }

    public function test_prune_import_files_command_removes_only_files_older_than_retention(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('shopee-imports/old.csv', 'old');
        $disk->put('shopee-imports/fresh.csv', 'fresh');

        $oldPath = $disk->path('shopee-imports/old.csv');
        touch($oldPath, now()->subHours(AddLiveTagConversionSyncService::IMPORT_RETENTION_HOURS + 1)->getTimestamp());

        $this->artisan('shopee:prune-imports')->assertExitCode(0);

        $disk->assertMissing('shopee-imports/old.csv');
        $disk->assertExists('shopee-imports/fresh.csv');
    }

    public function test_cron_commands_alert_admins_on_failure(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $monitor = Mockery::mock(SeoHealthMonitor::class);
        $monitor->shouldReceive('audit')->once()->andReturn([
            'checks' => [[
                'url' => 'https://hoantienshopee.online/',
                'status' => 500,
                'ms' => 120,
                'issues' => ['HTTP 500'],
            ]],
            'issues' => 1,
            'checked_at' => '2026-12-28 05:20:00',
        ]);
        $this->app->instance(SeoHealthMonitor::class, $monitor);

        $this->artisan('seo:audit-health')->assertExitCode(1);

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertStringContainsString('SEO', (string) (($admin->notifications()->first()?->data ?? [])['title'] ?? ''));

        $referrals = Mockery::mock(ReferralService::class);
        $referrals->shouldReceive('releaseMaturedCommissions')->once()->andThrow(new \RuntimeException('ledger unavailable'));
        $this->app->instance(ReferralService::class, $referrals);

        $this->artisan('referrals:release-matured')->assertExitCode(1);

        $this->assertSame(2, $admin->notifications()->count());
    }

    private function stageFileImport(User $admin): Testable
    {
        $csvContent = implode("\n", [
            'Order ID,Item ID,Item Name,Order Status,Purchase Value,Net Affiliate Commission,Sub_id1',
            'SP_HARDEN_001,99001,Sạc dự phòng,Pending,300000,30000,',
            'SP_HARDEN_002,99002,Cáp sạc,Completed,100000,10000,',
        ]);

        $file = UploadedFile::fake()->createWithContent('shopee_report.csv', $csvContent);

        return Livewire::actingAs($admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('data.report_file', $file)
            ->call('runDryRun');
    }
}

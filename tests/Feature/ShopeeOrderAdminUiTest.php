<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\AddLiveTagConversionSyncService;
use Carbon\Carbon;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class ShopeeOrderAdminUiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();

        $this->admin = User::factory()->create([
            'name' => 'Admin Sync QA',
            'email' => 'admin-sync-ui@example.test',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van Mua',
            'email' => 'buyer-sync-ui@example.test',
            'is_admin' => false,
        ]);
    }

    public function test_shopee_settings_page_renders_auto_sync_controls_saves_cadence_and_displays_telemetry_banner(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'shopee_data_api_key' => 'ALT_UI_KEY_01',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->assertSee('Đồng bộ đơn hàng Shopee tự động')
            ->assertSet('data.shopee_order_sync_enabled', true)
            ->assertSet('data.shopee_order_sync_interval_minutes', 360)
            ->assertSet('data.shopee_order_sync_provider', 'auto')
            ->assertSet('data.shopee_order_sync_lookback_days', 7)
            ->assertSet('data.shopee_order_sync_reconcile_days', 30)
            ->fillForm([
                'shopee_order_sync_enabled' => true,
                'shopee_order_sync_interval_minutes' => 30,
                'shopee_order_sync_provider' => 'shopee_open_api',
                'shopee_order_sync_lookback_days' => 14,
                'shopee_order_sync_reconcile_days' => 45,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $fresh = AppSetting::current(fresh: true);
        $this->assertTrue($fresh->isShopeeOrderSyncEnabled());
        $this->assertSame(30, $fresh->effectiveShopeeOrderSyncIntervalMinutes());
        $this->assertSame('*/30 * * * *', $fresh->shopeeOrderSyncCronExpression());
        $this->assertSame('shopee_open_api', $fresh->effectiveShopeeOrderSyncProvider());
        $this->assertSame(14, $fresh->effectiveShopeeOrderSyncLookbackDays());
        $this->assertSame(45, $fresh->effectiveShopeeOrderSyncReconcileDays());

        // Error telemetry surfaces in the Shopee settings status banner with error code & message.
        $fresh->recordOrderSyncTelemetry(
            status: 'error',
            source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            error: 'Cookie affiliate trên AddLiveTag đã hết hạn.',
            errorCode: 'cookie_expired',
            summary: ['from' => '2026-12-20', 'to' => '2026-12-27'],
            markReconciled: false,
        );

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->assertSee('cookie_expired')
            ->assertSee('Cookie affiliate trên AddLiveTag đã hết hạn.')
            ->assertSee('shopee-admin-settings__status--error', false);

        // Successful telemetry updates banner cleanly.
        $fresh->applySectionPayload('shopee', ['shopee_order_sync_provider' => 'auto']);
        AppSetting::current(fresh: true)->recordOrderSyncTelemetry(
            status: 'ok',
            source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            summary: ['total_rows' => 12, 'inserted_rows' => 5, 'updated_rows' => 7],
            markReconciled: true,
        );

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->assertSee('Tự động: Bật (30 phút)')
            ->assertSee('Đã cấu hình AddLiveTag')
            ->assertSee('12 dòng · Mới 5 · Cập nhật 7')
            ->assertSee('shopee-admin-settings__status--success', false);
    }

    public function test_import_shopee_report_renders_telemetry_panel_all_status_filters_and_open_api_readiness(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'shopee_data_api_key' => 'ALT_TELEMETRY_KEY',
        ]);
        $settings->recordOrderSyncTelemetry(
            status: 'ok',
            source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            summary: [
                'from' => '2026-12-15',
                'to' => '2026-12-22',
                'total_rows' => 8,
                'inserted_rows' => 3,
                'updated_rows' => 5,
                'clawback_rows' => 0,
            ],
            markReconciled: true,
        );
        $settings->recordOrderSyncTelemetry(
            status: 'error',
            source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            error: 'Cookie affiliate đã hết hạn trên AddLiveTag.',
            errorCode: 'cookie_expired',
            summary: ['from' => '2026-12-20', 'to' => '2026-12-27'],
            markReconciled: false,
        );

        $page = Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['mode' => 'api'])
            ->test(ImportShopeeReport::class)
            ->assertSet('activeMode', 'api')
            ->assertSet('addLiveTagConfigured', true)
            ->assertSee('Đồng bộ đơn hàng Shopee tự động')
            ->assertSee('Đang bật tự động')
            ->assertSee('6 giờ (Mặc định)')
            ->assertSee('Điều chỉnh chu kỳ')
            ->assertSee('cookie_expired')
            ->assertSee('Cookie affiliate đã hết hạn trên AddLiveTag.')
            ->assertSee('Lịch sử 2 lượt đồng bộ gần nhất')
            ->assertSee('value="unpaid"', false)
            ->assertSee('Chưa thanh toán')
            ->assertSee('value="invalid"', false)
            ->assertSee('Không hợp lệ');

        $this->assertNotNull(
            HTMLDocument::createFromString($page->html(), LIBXML_NOERROR)->querySelector('details[data-sync-metrics][open] [role="alert"]'),
            'The latest sync error must be visible without expanding its diagnostics.',
        );

        // When only Shopee Open API is configured (no AddLiveTag key), manual API sync remains enabled.
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_key' => null,
            'shopee_open_api_app_id' => '173111222',
            'shopee_open_api_secret' => 'OPEN_SECRET_UI',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['mode' => 'api'])
            ->test(ImportShopeeReport::class)
            ->assertSet('addLiveTagConfigured', true)
            ->assertSee('Khóa API đã sẵn sàng')
            ->assertSee('Xem trước đồng bộ API');
    }

    public function test_import_shopee_report_handles_empty_api_dry_run_and_empty_commit_with_info_notification(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'shopee_data_api_key' => 'ALT_EMPTY_UI_KEY',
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

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-20')
            ->set('syncTo', '2026-12-27')
            ->call('runApiSyncDryRun')
            ->assertSet('previewSource', 'api')
            ->assertSet('lastError', null);

        $this->assertFalse($component->instance()->canCommit());
        $dryNotification = $this->lastNotification();
        $this->assertNotNull($dryNotification);
        $this->assertSame('info', $dryNotification->getStatus());
        $this->assertStringContainsString('Không có đơn hàng mới', (string) $dryNotification->getTitle());

        // Stage a non-empty API dry-run, then return empty:true on commit() to verify graceful info toast + timestamp refresh.
        $mock = Mockery::mock(AddLiveTagConversionSyncService::class);
        $mock->shouldReceive('dryRun')->once()->andReturn([
            'ok' => true,
            'empty' => false,
            'error' => null,
            'error_code' => null,
            'provider' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            'preview' => [
                'filename' => 'addlivetag-api (2026-12-20..2026-12-27)',
                'total_rows' => 1,
                'inserted_rows' => 1,
                'updated_rows' => 0,
                'cancelled_rows' => 0,
                'clawback_rows' => 0,
                'skipped_rows' => 0,
                'total_delta_vnd' => 7000,
                'total_net_commission_vnd' => 10000,
                'total_cashback_vnd' => 7000,
                'errors' => [],
                'detected_columns' => [],
                'preview_rows' => [[
                    'row' => 1,
                    'action' => 'insert',
                    'order_id' => 'ORD_EMPTY_COMMIT',
                    'item_name' => 'SP Tam',
                    'user_label' => 'u1',
                    'shopee_status' => 'Paid',
                    'net_commission_vnd' => 10000,
                    'cashback_rate_percent' => 70,
                    'old_cashback_vnd' => 0,
                    'new_cashback_vnd' => 7000,
                    'delta_vnd' => 7000,
                ]],
            ],
            'summary' => ['orders' => 1, 'gmv' => 100000, 'estimated_total_commission' => 10000],
            'fetched_pages' => 1,
            'total_available' => 1,
            'truncated' => false,
        ]);
        $mock->shouldReceive('commit')->once()->andReturnUsing(function (): array {
            AppSetting::current(fresh: true)->recordOrderSyncTelemetry(
                status: 'empty',
                source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                summary: ['from' => '2026-12-20', 'to' => '2026-12-27', 'total_rows' => 0],
                markReconciled: true,
            );

            return [
                'ok' => true,
                'empty' => true,
                'error' => null,
                'error_code' => null,
                'provider' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                'batch' => null,
                'summary' => ['orders' => 0],
                'fetched_pages' => 1,
                'total_available' => 0,
                'truncated' => false,
            ];
        });
        $this->app->instance(AddLiveTagConversionSyncService::class, $mock);

        $commitComponent = Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-20')
            ->set('syncTo', '2026-12-27')
            ->call('runApiSyncDryRun')
            ->assertSee('Đã thanh toán (chờ hoàn tất)')
            ->callAction('commitImport')
            ->assertHasNoActionErrors()
            ->assertSet('preview', null)
            ->assertSet('lastBatchSummary', null);

        $this->assertNotNull($commitComponent->get('lastApiSyncAt'));
        $commitNotification = $this->lastNotification();
        $this->assertNotNull($commitNotification);
        $this->assertSame('info', $commitNotification->getStatus());
        $this->assertSame('Đồng bộ hoàn tất — không có đơn hàng mới', $commitNotification->getTitle());
    }

    public function test_cashback_orders_table_renders_granular_statuses_and_filters_accurately(): void
    {
        $unpaid = CashbackOrder::create([
            'unique_item_key' => 'tbl-unpaid',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-UNPAID-1',
            'item_id' => '11',
            'item_name' => 'SP Chua Thanh Toan',
            'shopee_status' => 'Unpaid',
            'shopee_item_status' => 'Unpaid',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
        ]);

        $pending = CashbackOrder::create([
            'unique_item_key' => 'tbl-pending',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-PENDING-1',
            'item_id' => '12',
            'item_name' => 'SP Dang Xu Ly',
            'shopee_status' => 'Chưa hoàn thành',
            'shopee_item_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'sync_source' => CashbackOrderEvent::SOURCE_CSV,
        ]);

        $paid = CashbackOrder::create([
            'unique_item_key' => 'tbl-paid',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-PAID-1',
            'item_id' => '13',
            'item_name' => 'SP Da Thanh Toan',
            'shopee_status' => 'Paid',
            'shopee_item_status' => 'Paid',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
        ]);

        $completed = CashbackOrder::create([
            'unique_item_key' => 'tbl-completed',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-DONE-1',
            'item_id' => '14',
            'item_name' => 'SP Hoan Thanh',
            'shopee_status' => 'Completed',
            'shopee_item_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'sync_source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
        ]);

        $cancelled = CashbackOrder::create([
            'unique_item_key' => 'tbl-cancelled',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-CANCEL-1',
            'item_id' => '15',
            'item_name' => 'SP Da Huy',
            'shopee_status' => 'Cancelled',
            'shopee_item_status' => 'Returned',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'sync_source' => CashbackOrderEvent::SOURCE_CSV,
        ]);

        $invalid = CashbackOrder::create([
            'unique_item_key' => 'tbl-invalid',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-INVALID-1',
            'item_id' => '16',
            'item_name' => 'SP Khong Hop Le',
            'shopee_status' => 'Invalid',
            'shopee_item_status' => 'Invalid',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->assertCanSeeTableRecords([$unpaid, $pending, $paid, $completed, $cancelled, $invalid])
            ->assertSee('Chưa thanh toán')
            ->assertSee('Đang xử lý')
            ->assertSee('Đã thanh toán (chờ hoàn tất)')
            ->assertSee('Hoàn thành')
            ->assertSee('Đã hủy')
            ->assertSee('Không hợp lệ')
            ->assertSee('SP: Hoàn / trả hàng')
            ->filterTable('shopee_status', 'paid')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$unpaid, $pending, $completed, $cancelled, $invalid])
            ->filterTable('shopee_status', 'unpaid')
            ->assertCanSeeTableRecords([$unpaid])
            ->assertCanNotSeeTableRecords([$paid, $completed])
            ->filterTable('shopee_status', 'completed')
            ->assertCanSeeTableRecords([$completed])
            ->assertCanNotSeeTableRecords([$pending, $invalid, $paid])
            ->filterTable('shopee_status', 'invalid')
            ->assertCanSeeTableRecords([$invalid])
            ->assertCanNotSeeTableRecords([$completed, $cancelled])
            ->resetTableFilters()
            ->filterTable('shopee_item_status', 'returned')
            ->assertCanSeeTableRecords([$cancelled])
            ->assertCanNotSeeTableRecords([$unpaid, $paid, $completed, $invalid])
            ->resetTableFilters()
            ->filterTable('sync_source', CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API)
            ->assertCanSeeTableRecords([$completed])
            ->assertCanNotSeeTableRecords([$unpaid, $pending, $paid, $cancelled, $invalid]);
    }

    public function test_view_cashback_order_displays_full_commission_referral_timestamps_and_chronological_timeline(): void
    {
        $referrer = User::factory()->create([
            'name' => 'Tran CTV Vang',
            'email' => 'referrer-ui@example.test',
        ]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'view-full-1',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-FULL-DETAIL-99',
            'item_id' => '990088',
            'model_id' => 'MOD-77',
            'item_name' => 'Nồi chiên không dầu cao cấp',
            'quantity' => 3,
            'buyer_type' => 'NEW',
            'sync_source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'shopee_status' => 'Invalid',
            'shopee_item_status' => 'Returned',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'order_amount_vnd' => 1500000,
            'gross_commission_vnd' => 45000,
            'mcn_fee_vnd' => 5000,
            'net_commission_vnd' => 40000,
            'cashback_rate_percent' => 75,
            'cashback_amount_vnd' => 30000,
            'boost_amount_vnd' => 3000,
            'boost_source' => 'vip+flash',
            'margin_guardrail_applied' => true,
            'unlocked_amount_vnd' => 30000,
            'has_clawback' => true,
            'invalid_reason' => 'Người mua hoàn trả toàn bộ sản phẩm',
            'clicked_at' => Carbon::create(2026, 12, 1, 9, 15, 0, 'Asia/Ho_Chi_Minh'),
            'ordered_at' => Carbon::create(2026, 12, 1, 9, 30, 0, 'Asia/Ho_Chi_Minh'),
            'completed_at' => Carbon::create(2026, 12, 5, 14, 20, 0, 'Asia/Ho_Chi_Minh'),
            'unlocked_at' => Carbon::create(2026, 12, 6, 10, 0, 0, 'Asia/Ho_Chi_Minh'),
            'last_synced_at' => Carbon::create(2026, 12, 7, 18, 45, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        $referral = Referral::create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $this->member->id,
            'referral_code_used' => 'CTV99',
            'source' => 'link',
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        ReferralCommission::create([
            'idempotency_key' => 'ref-comm-'.Str::uuid(),
            'referral_id' => $referral->id,
            'referrer_id' => $referrer->id,
            'referred_user_id' => $this->member->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $order->id,
            'tier_key' => ReferralCommission::TIER_GOLD,
            'rate_percent' => 10,
            'base_amount_vnd' => 40000,
            'raw_commission_vnd' => 4000,
            'commission_vnd' => 4000,
            'margin_guardrail_applied' => false,
            'status' => ReferralCommission::STATUS_HOLDING,
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_SYNCED, [
            'source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'to_shopee_status' => 'Paid',
            'to_item_status' => 'Paid',
            'to_payout_status' => CashbackOrder::PAYOUT_PENDING,
            'gross_commission_vnd' => 45000,
            'mcn_fee_vnd' => 5000,
            'net_commission_vnd' => 40000,
            'cashback_amount_vnd' => 30000,
            'cashback_delta_vnd' => 30000,
            'unlocked_amount_vnd' => 0,
            'boost_amount_vnd' => 3000,
            'occurred_at' => Carbon::create(2026, 12, 1, 10, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_UNLOCKED, [
            'source' => CashbackOrderEvent::SOURCE_ADMIN_UNLOCK,
            'actor_id' => $this->admin->id,
            'from_shopee_status' => 'Paid',
            'to_shopee_status' => 'Completed',
            'from_payout_status' => CashbackOrder::PAYOUT_READY,
            'to_payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'gross_commission_vnd' => 45000,
            'mcn_fee_vnd' => 5000,
            'net_commission_vnd' => 40000,
            'cashback_amount_vnd' => 30000,
            'cashback_delta_vnd' => 0,
            'unlocked_amount_vnd' => 30000,
            'boost_amount_vnd' => 3000,
            'note' => 'Chốt kỳ mở khóa thủ công',
            'occurred_at' => Carbon::create(2026, 12, 6, 10, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order->getKey()])
            ->assertSee('ORD-FULL-DETAIL-99')
            ->assertSee('3 sản phẩm')
            ->assertSee('Khách mới (NEW)')
            ->assertSee('Open API')
            ->assertSee('Không hợp lệ')
            ->assertSee('Hoàn / trả hàng')
            ->assertSee('Người mua hoàn trả toàn bộ sản phẩm')
            ->assertSee('45.000đ')
            ->assertSee('5.000đ')
            ->assertSee('40.000đ')
            ->assertSee('75%')
            ->assertSee('30.000đ')
            ->assertSee('3.000đ')
            ->assertSee('Đặc quyền VIP + Flash Deal')
            ->assertSee('Đang tạm giữ')
            ->assertSee('4.000đ · Hạng Vàng (10%) · CTV: Tran CTV Vang')
            ->assertSee('01/12/2026 09:15:00')
            ->assertSee('01/12/2026 09:30:00')
            ->assertSee('05/12/2026 14:20:00')
            ->assertSee('06/12/2026 10:00:00')
            ->assertSee('07/12/2026 18:45:00')
            ->assertSee('Lịch sử trạng thái & biến động hoa hồng')
            ->assertSeeHtml('<dt>HH gộp:</dt>')
            ->assertSeeHtml('<dd><strong>45.000đ</strong></dd>')
            ->assertSeeInOrder(['Ghi nhận đơn hàng', 'Đã cộng vào ví khả dụng'])
            ->assertSee('Chốt kỳ mở khóa thủ công')
            ->assertSee('Admin Sync QA');

        // Minimal order without events or referral commission renders clean empty timeline state.
        $minimalOrder = CashbackOrder::create([
            'unique_item_key' => 'view-minimal-2',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-MINIMAL-02',
            'item_id' => '555',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $minimalOrder->getKey()])
            ->assertSee('ORD-MINIMAL-02')
            ->assertSee('Chưa ghi nhận liên kết chuyển đổi, đợt nhập hoặc mã theo dõi sub1–sub5 cho dòng này.')
            ->assertSee('Chưa có lịch sử biến động');
    }

    public function test_admin_table_groups_one_row_per_owner_order_with_aggregates_and_detail_items(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $other = User::factory()->create(['name' => 'Tran Van Khac']);
        $itemA = CashbackOrder::create([
            'unique_item_key' => 'ORD-ADMIN-GRP:ITEM-A:nomodel',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-ADMIN-GRP',
            'shop_id' => '300001',
            'item_id' => 'ITEM-A',
            'item_name' => 'Món ẩn cần tìm',
            'item_image_url' => 'https://cf.shopee.vn/file/adminimage123',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 150000,
            'gross_commission_vnd' => 30000,
            'shopee_commission_vnd' => 20000,
            'xtra_commission_vnd' => 10000,
            'mcn_fee_vnd' => 2000,
            'net_commission_vnd' => 28000,
            'commission_certainty' => CashbackOrder::CERTAINTY_ESTIMATED,
            'commission_certainty_reason' => 'order_not_completed',
            'cashback_amount_vnd' => 15000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ]);
        $itemB = CashbackOrder::create([
            'unique_item_key' => 'ORD-ADMIN-GRP:ITEM-B:nomodel',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-ADMIN-GRP',
            'shop_id' => '300001',
            'item_id' => 'ITEM-B',
            'item_name' => 'Món đại diện',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 250000,
            'gross_commission_vnd' => 50000,
            'shopee_commission_vnd' => 30000,
            'xtra_commission_vnd' => 20000,
            'mcn_fee_vnd' => 5000,
            'net_commission_vnd' => 45000,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'cashback_amount_vnd' => 31500,
            'unlocked_amount_vnd' => 31500,
            'ordered_at' => now()->subDay(),
        ]);
        $otherOrder = CashbackOrder::create([
            'unique_item_key' => 'ORD-ADMIN-GRP:ITEM-OTHER:nomodel',
            'user_id' => $other->id,
            'order_id' => 'ORD-ADMIN-GRP',
            'item_id' => 'ITEM-OTHER',
            'item_name' => 'Đơn cùng mã khác chủ',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'net_commission_vnd' => 10000,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 7000,
            'ordered_at' => now()->subDay(),
        ]);
        $unattributedA = CashbackOrder::create([
            'unique_item_key' => 'ORD-ADMIN-GRP:GUEST-A:nomodel',
            'user_id' => null,
            'order_id' => 'ORD-ADMIN-GRP',
            'item_id' => 'GUEST-A',
            'item_name' => 'Khách vãng lai A',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'cashback_amount_vnd' => 1000,
        ]);
        $unattributedB = CashbackOrder::create([
            'unique_item_key' => 'ORD-ADMIN-GRP:GUEST-B:nomodel',
            'user_id' => null,
            'order_id' => 'ORD-ADMIN-GRP',
            'item_id' => 'GUEST-B',
            'item_name' => 'Khách vãng lai B',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'cashback_amount_vnd' => 2000,
        ]);

        // Grouped query returns latest item as representative; totals include both items.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->assertCanSeeTableRecords([$itemB, $otherOrder, $unattributedA, $unattributedB])
            ->assertCanNotSeeTableRecords([$itemA])
            ->assertSee('https://cf.shopee.vn/file/adminimage123')
            ->assertSee('46.500đ') // 15,000 + 31,500 for this owner's order
            ->assertSee('Nhiều trạng thái')
            ->assertSee('Dự kiến')
            ->assertSee('Chờ xác nhận hoa hồng')
            ->searchTable('Món ẩn cần tìm')
            ->assertCanSeeTableRecords([$itemB])
            ->assertCanNotSeeTableRecords([$otherOrder, $unattributedA, $unattributedB])
            ->searchTable('')
            ->filterTable('payout_status', CashbackOrder::PAYOUT_PENDING)
            ->assertCanSeeTableRecords([$itemB, $unattributedA, $unattributedB])
            ->assertCanNotSeeTableRecords([$otherOrder]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $itemB->getKey()])
            ->assertSeeInOrder(['Đối soát tiền hoàn', '2 dòng sản phẩm', 'Tổng tiền hoàn', '46.500 đ', 'Đã cộng ví', '31.500 đ', 'Còn chờ', '15.000 đ'])
            ->assertSee('Sản phẩm trong đơn')
            ->assertSeeHtml('<dt>Tiền hoàn:</dt>')
            ->assertSeeHtml('<dt>Đã cộng ví:</dt>')
            ->assertSee('Món ẩn cần tìm')
            ->assertSee('Món đại diện')
            ->assertSee('https://cf.shopee.vn/file/adminimage123')
            ->assertDontSee('Đơn cùng mã khác chủ')
            ->assertDontSee('Khách vãng lai A')
            ->assertSee('Shopee:')
            ->assertSee('Xtra:')
            ->assertSee('Phí MCN:')
            ->assertSee('Đơn hàng chưa hoàn thành trên sàn');
    }

    public function test_attribution_modal_identifies_selected_order_line_and_recorded_amount_before_confirmation(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $order = CashbackOrder::create([
            'unique_item_key' => 'ATTR-UI-CONTEXT',
            'user_id' => null,
            'order_id' => 'ATTR-UI-123',
            'item_id' => 'ITEM-X',
            'attribution_review' => true,
            'commission_certainty' => CashbackOrder::CERTAINTY_ESTIMATED,
            'cashback_amount_vnd' => 40000,
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'shopee_status' => 'Pending',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order->getKey()])
            ->mountAction(TestAction::make('reviewAttribution')->schemaComponent('infolist', schema: ''))
            ->assertActionMounted(TestAction::make('reviewAttribution')->schemaComponent('infolist', schema: ''))
            ->assertMountedActionModalSee("Mã đơn: ATTR-UI-123 · Dòng #{$order->getKey()}. Tiền hoàn hiện ghi nhận: 40.000 đ.")
            ->assertMountedActionModalSee('Mức xác nhận hoa hồng: '.$order->commissionCertaintyLabel())
            ->assertMountedActionModalSee('Đây là số liệu hiện có, không phải số tiền được duyệt cộng ví.')
            ->unmountAction();

        $this->assertTrue($order->fresh()->attribution_review);
        $this->assertNull($order->fresh()->user_id);
    }

    public function test_admin_group_bulk_unlock_only_moves_eligible_items_even_when_representative_is_ineligible(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $eligible = CashbackOrder::create([
            'unique_item_key' => 'ORD-MIX-UNLOCK:ITEM-ELIGIBLE:nomodel',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-MIX-UNLOCK',
            'item_id' => 'ITEM-ELIGIBLE',
            'item_name' => 'Món đủ điều kiện',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'cashback_amount_vnd' => 12000,
            'unlocked_amount_vnd' => 0,
        ]);
        $ineligible = CashbackOrder::create([
            'unique_item_key' => 'ORD-MIX-UNLOCK:ITEM-INELIGIBLE:nomodel',
            'user_id' => $this->member->id,
            'order_id' => 'ORD-MIX-UNLOCK',
            'item_id' => 'ITEM-INELIGIBLE',
            'item_name' => 'Món chưa xác nhận',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
            'cashback_amount_vnd' => 5000,
            'unlocked_amount_vnd' => 0,
        ]);
        $this->member->forceFill(['pending_balance' => 17000])->save();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->assertCanSeeTableRecords([$ineligible])
            ->assertCanNotSeeTableRecords([$eligible])
            ->selectTableRecords([$ineligible->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk(), data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $eligible->fresh()->payout_status);
        $this->assertSame(12000, (int) $eligible->fresh()->unlocked_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $ineligible->fresh()->payout_status);
        $this->assertSame(0, (int) $ineligible->fresh()->unlocked_amount_vnd);
        $this->assertSame(5000, (int) $this->member->fresh()->pending_balance);
        $this->assertSame(12000, (int) $this->member->fresh()->available_balance);
    }

    private function lastNotification(): ?Notification
    {
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();

        $entries = $mailbox->pull();

        if ($entries === []) {
            return null;
        }

        return Notification::fromArray($entries[array_key_last($entries)]);
    }
}

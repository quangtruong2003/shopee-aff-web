<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ImportBatch;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\OrderHistoryService;
use App\Services\OrderMonetizationHookService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class OrderIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_negated_vietnamese_statuses_do_not_cancel_valid_orders(): void
    {
        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);

        $this->assertSame('completed', $service->normalizeStatus('Completed', null, 'Không gian lận'));
        $this->assertSame('completed', $service->normalizeStatus('Completed', 'Chưa hủy', 'Không gian lận'));
        $this->assertSame('completed', $service->normalizeStatus('Completed', 'Không hoàn tiền'));
        $this->assertSame('cancelled', $service->normalizeStatus('Completed', 'Không hợp lệ'));
        $this->assertSame('cancelled', $service->normalizeStatus('Completed', null, 'Không hợp lệ'));

        $this->assertSame('invalid', CashbackOrder::normalizeShopeeStatusCode('Không hợp lệ'));
        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('Chưa hủy'));
        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('Không gian lận'));
        $this->assertSame('Không hoàn tiền', CashbackOrder::labelForItemStatus('Không hoàn tiền'));

        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);

        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Item Status', 'Fraud Status', 'Net Commission', 'Sub_id1'],
            ['ORD_SAFE', '11', 'Completed', 'Chưa hủy', 'Không gian lận', '10000', $member->attribution_code],
        ]);

        $service->commit($path, null, 'status-negation.csv');

        $order = CashbackOrder::query()->where('order_id', 'ORD_SAFE')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(7000, $order->cashback_amount_vnd);
        $this->assertSame(0, (int) $member->fresh()->pending_balance);
        $this->assertSame(7000, (int) $member->fresh()->available_balance);
    }

    public function test_total_commission_fallback_subtracts_mcn_fee_from_net_and_records_gross(): void
    {
        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);

        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Total Commission', 'MCN Fee', 'Sub_id1'],
            ['ORD_FALLBACK', '21', 'Pending', '50000', '5000', $member->attribution_code],
        ]);

        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);
        $preview = $service->dryRun($path, 'fallback.csv');
        $this->assertSame(45000, $preview['total_net_commission_vnd']);
        $this->assertSame(31500, $preview['total_delta_vnd']);

        $service->commit($path, null, 'fallback.csv');

        $order = CashbackOrder::query()->where('order_id', 'ORD_FALLBACK')->firstOrFail();
        $this->assertSame(45000, $order->net_commission_vnd);
        $this->assertSame(50000, $order->gross_commission_vnd);
        $this->assertSame(5000, $order->mcn_fee_vnd);
        $this->assertSame(31500, $order->cashback_amount_vnd);
        $this->assertSame(31500, (int) $member->fresh()->pending_balance);
    }

    public function test_cross_source_variant_matching_upgrades_legacy_model_without_merging_or_duplicating(): void
    {
        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);

        CashbackOrder::create([
            'unique_item_key' => 'DUP:ITEM1:nomodel',
            'user_id' => $member->id,
            'order_id' => 'DUP',
            'item_id' => 'ITEM1',
            'model_id' => null,
            'item_name' => 'Legacy Item',
            'quantity' => 1,
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 50000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 0,
        ]);

        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Model ID', 'Order Status', 'Purchase Value', 'Net Commission', 'Sub_id1'],
            ['DUP', 'ITEM1', 'M1', 'Completed', '100000', '10000', $member->attribution_code],
            ['DUP', 'ITEM1', 'M2', 'Completed', '100000', '10000', $member->attribution_code],
        ]);

        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);
        $preview = $service->dryRun($path, 'dup.csv');
        $this->assertSame(1, $preview['updated_rows']);
        $this->assertSame(1, $preview['inserted_rows']);
        $this->assertSame([], $preview['errors']);

        $batch = $service->commit($path, null, 'dup.csv');
        $this->assertSame(1, $batch->updated_rows);
        $this->assertSame(1, $batch->inserted_rows);

        $this->assertSame(2, CashbackOrder::query()->where('order_id', 'DUP')->count());
        $m1 = CashbackOrder::query()->where('order_id', 'DUP')->where('model_id', 'M1')->firstOrFail();
        $m2 = CashbackOrder::query()->where('order_id', 'DUP')->where('model_id', 'M2')->firstOrFail();
        $this->assertSame('DUP:ITEM1:M1', $m1->unique_item_key);
        $this->assertSame('DUP:ITEM1:M2', $m2->unique_item_key);
        $this->assertDatabaseMissing('cashback_orders', ['order_id' => 'DUP', 'model_id' => null]);

        // Existing CSV variants + blank-model API row must not create a third duplicate.
        foreach (['M1', 'M2'] as $model) {
            CashbackOrder::create([
                'unique_item_key' => "VAR:ITEM2:{$model}",
                'user_id' => $member->id,
                'order_id' => 'VAR',
                'item_id' => 'ITEM2',
                'model_id' => $model,
                'item_name' => 'Variant '.$model,
                'shopee_status' => 'Completed',
                'payout_status' => CashbackOrder::PAYOUT_READY,
                'net_commission_vnd' => 10000,
                'cashback_rate_percent' => 70,
                'cashback_amount_vnd' => 7000,
                'unlocked_amount_vnd' => 0,
            ]);
        }

        $apiParsed = [
            'filename' => 'api-ambiguous.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'order_id' => 'VAR',
                'item_id' => 'ITEM2',
                'unique_item_key' => 'VAR:ITEM2:nomodel',
                'shopee_status' => 'Completed',
                'sub1' => $member->attribution_code,
            ])],
        ];

        $apiPreview = $service->dryRunParsed($apiParsed);
        $this->assertSame(1, $apiPreview['skipped_rows']);
        $this->assertCount(1, $apiPreview['errors']);

        $apiBatch = $service->commitParsed($apiParsed);
        $this->assertSame(1, $apiBatch->skipped_rows);
        $this->assertCount(1, $apiBatch->summary_json['errors']);
        $this->assertSame(2, CashbackOrder::query()->where('order_id', 'VAR')->count());
        $this->assertDatabaseMissing('cashback_orders', ['order_id' => 'VAR', 'model_id' => null]);
    }

    public function test_auto_unlock_and_hooks_share_transaction_and_heal_unchanged_unlocked_orders(): void
    {
        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => true]);

        $throwingHook = Mockery::mock(OrderMonetizationHookService::class);
        $throwingHook->shouldReceive('onOrderSynced')->once()->andThrow(new \RuntimeException('hook failed'));
        $service = new ShopeeReportImportService(app(WalletService::class), $throwingHook);

        $parsed = [
            'filename' => 'hook-failure.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => 'ATOMIC:ITEM:nomodel',
                'order_id' => 'ATOMIC',
                'item_id' => 'ITEM',
                'shopee_status' => 'Completed',
                'sub1' => $member->attribution_code,
            ])],
        ];

        $batch = $service->commitParsed($parsed);
        $this->assertSame(0, $batch->inserted_rows);
        $this->assertSame(1, $batch->skipped_rows);
        $this->assertCount(1, $batch->summary_json['errors']);
        $this->assertSame(0, CashbackOrder::query()->count());
        $this->assertSame(0, (int) $member->fresh()->pending_balance);
        $this->assertSame(0, (int) $member->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::query()->count());

        $unlocked = CashbackOrder::create([
            'unique_item_key' => 'HEAL:ITEM:nomodel',
            'user_id' => $member->id,
            'order_id' => 'HEAL',
            'item_id' => 'ITEM',
            'model_id' => null,
            'item_name' => 'Heal Item',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'gross_commission_vnd' => 10000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 7000,
        ]);

        $healHook = Mockery::mock(OrderMonetizationHookService::class);
        $healHook->shouldReceive('onOrderSynced')
            ->once()
            ->withArgs(fn (CashbackOrder $order, string $previous): bool => $order->id === $unlocked->id && $previous === CashbackOrder::PAYOUT_UNLOCKED);
        $healService = new ShopeeReportImportService(app(WalletService::class), $healHook);
        $healBatch = $healService->commitParsed([
            'filename' => 'heal.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => 'HEAL:ITEM:nomodel',
                'order_id' => 'HEAL',
                'item_id' => 'ITEM',
                'shopee_status' => 'Completed',
                'sub1' => $member->attribution_code,
            ])],
        ]);
        $this->assertSame(1, $healBatch->skipped_rows);
    }

    public function test_unlocked_commission_increase_triggers_hook_and_unlock_delta(): void
    {
        $member = User::factory()->create(['available_balance' => 7000]);
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => true]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'INCREASE:ITEM:nomodel',
            'user_id' => $member->id,
            'order_id' => 'INCREASE',
            'item_id' => 'ITEM',
            'model_id' => null,
            'item_name' => 'Increase Item',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 7000,
            'has_clawback' => false,
        ]);

        $hook = Mockery::mock(OrderMonetizationHookService::class);
        $hook->shouldReceive('onOrderSynced')
            ->once()
            ->withArgs(fn (CashbackOrder $synced, string $previous): bool => $synced->id === $order->id
                && $previous === CashbackOrder::PAYOUT_UNLOCKED
                && $synced->payout_status === CashbackOrder::PAYOUT_UNLOCKED
                && $synced->cashback_amount_vnd === 14000);

        $service = new ShopeeReportImportService(app(WalletService::class), $hook);
        $batch = $service->commitParsed([
            'filename' => 'increase.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => 'INCREASE:ITEM:nomodel',
                'order_id' => 'INCREASE',
                'item_id' => 'ITEM',
                'shopee_status' => 'Completed',
                'net_commission_float' => 20000.0,
                'net_commission_vnd' => 20000,
                'sub1' => $member->attribution_code,
            ])],
        ]);

        $this->assertSame(1, $batch->updated_rows);
        $this->assertSame(14000, $order->fresh()->cashback_amount_vnd);
        $this->assertSame(14000, $order->fresh()->unlocked_amount_vnd);
        $this->assertSame(0, (int) $member->fresh()->pending_balance);
        $this->assertSame(14000, (int) $member->fresh()->available_balance);
    }

    public function test_csv_requires_essential_columns_and_preserves_absent_optional_values(): void
    {
        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);
        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);

        $missingStatus = $this->makeCsv([
            ['Order ID', 'Item ID', 'Net Commission'],
            ['BAD1', '1', '10000'],
        ]);
        try {
            $service->commit($missingStatus, null, 'missing-status.csv');
            $this->fail('Missing Order Status column should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Trạng thái đơn hàng', $exception->getMessage());
        }

        $missingCommission = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status'],
            ['BAD2', '1', 'Pending'],
        ]);
        try {
            $service->commit($missingCommission, null, 'missing-commission.csv');
            $this->fail('Missing commission column should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Hoa hồng', $exception->getMessage());
        }
        $this->assertSame(0, ImportBatch::query()->count());
        $this->assertSame(0, CashbackOrder::query()->count());

        $full = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Purchase Value', 'Net Commission', 'MCN Fee', 'Quantity', 'Sub_id1'],
            ['ORD_PRESERVE', '31', 'Pending', '500000', '20000', '5000', '3', $member->attribution_code],
        ]);
        $service->commit($full, null, 'full.csv');

        $slim = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Net Commission', 'Sub_id1'],
            ['ORD_PRESERVE', '31', 'Paid', '20000', $member->attribution_code],
        ]);
        $batch = $service->commit($slim, null, 'slim.csv');
        $this->assertSame(1, $batch->updated_rows);

        $order = CashbackOrder::query()->where('order_id', 'ORD_PRESERVE')->firstOrFail();
        $this->assertSame('Paid', $order->shopee_status);
        $this->assertSame(500000, $order->order_amount_vnd);
        $this->assertSame(5000, $order->mcn_fee_vnd);
        $this->assertSame(3, $order->quantity);
    }

    public function test_oversized_identifiers_are_rejected_per_row_without_aborting_batch(): void
    {
        $member = User::factory()->create();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);
        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);

        $longOrder = str_repeat('O', 65);
        $longItem = str_repeat('I', 65);
        $longModel = str_repeat('M', 65);

        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Model ID', 'Order Status', 'Net Commission', 'Sub_id1'],
            ['OK-ROW', 'ITEM', 'M1', 'Pending', '10000', $member->attribution_code],
            [$longOrder, 'ITEM2', 'M2', 'Pending', '10000', $member->attribution_code],
            ['OK-ROW2', $longItem, 'M3', 'Pending', '10000', $member->attribution_code],
            ['OK-ROW3', 'ITEM3', $longModel, 'Pending', '10000', $member->attribution_code],
        ]);

        $preview = $service->dryRun($path, 'long-ids.csv');
        $this->assertSame(1, $preview['inserted_rows']);
        $this->assertSame(3, $preview['skipped_rows']);
        $this->assertCount(3, $preview['errors']);

        $batch = $service->commit($path, null, 'long-ids.csv');
        $this->assertSame(1, $batch->inserted_rows);
        $this->assertSame(3, $batch->skipped_rows);
        $this->assertCount(3, $batch->summary_json['errors']);
        $this->assertSame(1, CashbackOrder::query()->count());
        $this->assertDatabaseHas('cashback_orders', ['order_id' => 'OK-ROW']);
    }

    public function test_pending_filter_includes_ready_orders_and_csv_cell_keeps_negative_numbers_numeric(): void
    {
        $member = User::factory()->create();
        $this->order($member, 'ORD-PEND', CashbackOrder::PAYOUT_PENDING);
        $this->order($member, 'ORD-READY', CashbackOrder::PAYOUT_READY);

        $response = $this->actingAs($member)->get(route('orders.index', ['status' => 'pending']));
        $response->assertOk()
            ->assertSee('ORD-PEND')
            ->assertSee('ORD-READY');
        $this->assertSame(2, $response->viewData('counts')['pending']);
        $this->assertSame(1, $response->viewData('counts')['ready']);

        /** @var OrderHistoryService $history */
        $history = app(OrderHistoryService::class);
        $this->assertSame('-10000', $history->csvCell('-10000'));
        $this->assertSame('-10000.50', $history->csvCell('-10000.50'));
        $this->assertSame("'=SUM(A1)", $history->csvCell('=SUM(A1)'));
        $this->assertSame("'-cmd", $history->csvCell('-cmd'));
    }

    public function test_partial_orders_rendering_requires_ajax_request(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);

        $this->get(route('orders.index', ['partial' => 1]))
            ->assertOk()
            ->assertSee('data-order-root', false);

        $this->get(route('orders.index', ['partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertDontSee('data-order-root', false)
            ->assertSee('order-history-content', false);
    }

    public function test_import_lock_audit_log_and_attribution_review_audit_log(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);
        /** @var ShopeeReportImportService $service */
        $service = app(ShopeeReportImportService::class);

        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Net Commission', 'Sub_id1'],
            ['ORD_LOCKED', '41', 'Pending', '10000', $member->attribution_code],
        ]);

        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $service->commit($path, $admin, 'locked.csv');
            $this->fail('Second concurrent import must be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('chạy song song', $exception->getMessage());
        } finally {
            $lock->release();
        }

        $batch = $service->commit($path, $admin, 'locked.csv');
        $this->assertSame(1, $batch->inserted_rows);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'cashback_orders.report_imported',
            'subject_id' => $batch->id,
        ]);

        $reviewOrder = CashbackOrder::create([
            'unique_item_key' => 'REVIEW:ITEM:nomodel',
            'user_id' => null,
            'attribution_review' => true,
            'order_id' => 'REVIEW',
            'item_id' => 'ITEM',
            'item_name' => 'Review Order',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 0,
            'cashback_amount_vnd' => 0,
            'unlocked_amount_vnd' => 0,
        ]);

        $service->approveAttributionReview($reviewOrder, $member, $admin, 'Xác nhận đối soát thủ công cho đơn hàng');

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'cashback_orders.attribution_approved',
            'subject_id' => $reviewOrder->id,
        ]);
        $this->assertDatabaseHas('cashback_orders', [
            'id' => $reviewOrder->id,
            'user_id' => $member->id,
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);
    }

    private function order(User $user, string $orderId, string $payoutStatus): CashbackOrder
    {
        return CashbackOrder::create([
            'unique_item_key' => $user->id.':'.$orderId.':ITEM',
            'user_id' => $user->id,
            'order_id' => $orderId,
            'item_id' => 'ITEM',
            'item_name' => 'Sản phẩm '.$orderId,
            'quantity' => 1,
            'shopee_status' => $payoutStatus === CashbackOrder::PAYOUT_READY ? 'Completed' : 'Pending',
            'payout_status' => $payoutStatus,
            'order_amount_vnd' => 100000,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function parsedRow(array $overrides = []): array
    {
        return array_replace([
            'line_number' => 2,
            'unique_item_key' => 'ORD:1:nomodel',
            'order_id' => 'ORD',
            'item_id' => '1',
            'model_id' => '',
            'item_name' => 'Sản phẩm',
            'shopee_status' => 'Pending',
            'item_status' => null,
            'shopee_item_status' => null,
            'fraud_status' => null,
            'invalid_reason' => null,
            'affiliate_id' => null,
            'order_amount_vnd' => 100000,
            'gross_commission_vnd' => null,
            'mcn_fee_vnd' => null,
            'net_commission_float' => 10000.0,
            'net_commission_vnd' => 10000,
            'sub1' => null,
            'sub2' => null,
            'sub3' => null,
            'sub4' => null,
            'sub5' => null,
            'clicked_at' => null,
            'ordered_at' => null,
            'completed_at' => null,
            'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            'raw_row' => [],
        ], $overrides);
    }

    /**
     * @param  array<int, array<int, string|int|float>>  $rows
     */
    private function makeCsv(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'order_integrity_'.uniqid('', true).'.csv';
        $handle = fopen($path, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);
        $this->tempFiles[] = $path;

        return $path;
    }
}

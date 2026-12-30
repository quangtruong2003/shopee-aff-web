<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\HistoricalOrderReconciliationService;
use App\Services\OrderCommissionResolver;
use App\Services\ShopeeReportImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderCommissionReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
            'shopee_order_sync_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->tokenFile !== '' && is_file($this->tokenFile)) {
            @unlink($this->tokenFile);
        }

        parent::tearDown();
    }

    public function test_confirmed_shopee_plus_xtra_calculates_full_cashback_and_auto_unlocks(): void
    {
        Queue::fake();
        $buyer = User::factory()->create();
        $service = app(ShopeeReportImportService::class);

        $service->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-MATH-1', 'ITEM-1', [
                'gross_commission_vnd' => 19873,
                'shopee_commission_vnd' => 8000,
                'xtra_commission_vnd' => 11873,
                'net_commission_float' => 19873.0,
                'net_commission_vnd' => 19873,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $order = CashbackOrder::query()->where('order_id', 'ORD-MATH-1')->sole();
        $this->assertSame(13911, $order->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(13911, $order->unlocked_amount_vnd);
        $this->assertSame(CashbackOrder::CERTAINTY_CONFIRMED, $order->commission_certainty);
        $this->assertSame(8000, $order->shopee_commission_vnd);
        $this->assertSame(11873, $order->xtra_commission_vnd);
        $this->assertSame(0, (int) $buyer->fresh()->pending_balance);
        $this->assertSame(13911, (int) $buyer->fresh()->available_balance);

        $txCount = WalletTransaction::query()->count();
        $service->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-MATH-1', 'ITEM-1', [
                'gross_commission_vnd' => 19873,
                'shopee_commission_vnd' => 8000,
                'xtra_commission_vnd' => 11873,
                'net_commission_float' => 19873.0,
                'net_commission_vnd' => 19873,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $this->assertSame($txCount, WalletTransaction::query()->count());
        $this->assertSame(13911, (int) $buyer->fresh()->available_balance);
    }

    public function test_mcn_fee_is_deducted_once_and_only_newly_unlocked_amount_is_credited_on_top_up(): void
    {
        Queue::fake();
        $buyer = User::factory()->create(['pending_balance' => 0, 'available_balance' => 0]);
        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-TOPUP-HIST:ITEM-1:nomodel',
            'user_id' => $buyer->id,
            'order_id' => 'ORD-TOPUP-HIST',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 2000000,
            'gross_commission_vnd' => 8000,
            'shopee_commission_vnd' => 8000,
            'xtra_commission_vnd' => null,
            'net_commission_vnd' => 8000,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 5600,
            'unlocked_amount_vnd' => 5600,
            'unlocked_at' => now()->subDay(),
            'ordered_at' => now()->subDays(2),
            'completed_at' => now()->subDay(),
        ]);

        // Align wallet ledger with the pre-existing unlocked amount.
        $buyer->forceFill(['available_balance' => 5600])->save();
        WalletTransaction::create([
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 5600,
            'balance_before' => 0,
            'balance_after' => 5600,
            'reference_type' => $order->getMorphClass(),
            'reference_id' => $order->id,
            'note' => 'Seed historical unlock',
            'operation_id' => (string) Str::uuid(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        app(ShopeeReportImportService::class)->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-TOPUP-HIST', 'ITEM-1', [
                'gross_commission_vnd' => 19873,
                'shopee_commission_vnd' => 8000,
                'xtra_commission_vnd' => 11873,
                'net_commission_float' => 19873.0,
                'net_commission_vnd' => 19873,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $order->refresh();
        $this->assertSame(13911, $order->cashback_amount_vnd);
        $this->assertSame(13911, (int) $order->unlocked_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(13911, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, (int) $buyer->fresh()->pending_balance);

        $unlockEvent = $order->events()->where('event_type', CashbackOrderEvent::TYPE_UNLOCKED)->latest('id')->first();
        $this->assertNotNull($unlockEvent);
        $this->assertSame(8311, (int) $unlockEvent->unlocked_amount_vnd);

        // MCN fee 1000 -> net 18873 -> cashback floor(18873 * 70 / 100) = 13211.
        $secondBuyer = User::factory()->create();
        app(ShopeeReportImportService::class)->commitParsed($this->parsed([
            $this->resolvedRow($secondBuyer, 'ORD-MCN-1', 'ITEM-1', [
                'gross_commission_vnd' => 19873,
                'shopee_commission_vnd' => 8000,
                'xtra_commission_vnd' => 11873,
                'mcn_fee_vnd' => 1000,
                'net_commission_float' => 18873.0,
                'net_commission_vnd' => 18873,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $mcnOrder = CashbackOrder::query()->where('order_id', 'ORD-MCN-1')->sole();
        $this->assertSame(13211, $mcnOrder->cashback_amount_vnd);
        $this->assertSame(13211, (int) $secondBuyer->fresh()->available_balance);
        $this->assertSame(1000, (int) $mcnOrder->mcn_fee_vnd);
    }

    public function test_unconfirmed_missing_conflicting_and_confirmed_zero_orders_do_not_unlock_or_invent_money(): void
    {
        Queue::fake();
        $buyer = User::factory()->create();
        $service = app(ShopeeReportImportService::class);

        $service->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-EST', 'ITEM-1', [
                'shopee_status' => 'Pending',
                'item_status' => 'Pending',
                'shopee_item_status' => 'Pending',
                'fraud_status' => null,
                'commission_certainty' => CashbackOrder::CERTAINTY_ESTIMATED,
                'commission_certainty_reason' => 'order_not_completed',
            ]),
            $this->resolvedRow($buyer, 'ORD-UNCONF', 'ITEM-1', [
                'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
                'commission_certainty_reason' => 'estimated_only',
            ]),
            $this->resolvedRow($buyer, 'ORD-CONFLICT', 'ITEM-1', [
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFLICTING,
                'commission_certainty_reason' => 'component_mismatch',
            ]),
            $this->resolvedRow($buyer, 'ORD-MISSING', 'ITEM-1', [
                'has_net_commission' => false,
                'net_commission_float' => 0.0,
                'net_commission_vnd' => 0,
                'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
                'commission_certainty_reason' => 'missing_commission',
            ]),
            $this->resolvedRow($buyer, 'ORD-ZERO', 'ITEM-1', [
                'gross_commission_vnd' => 0,
                'shopee_commission_vnd' => 0,
                'xtra_commission_vnd' => 0,
                'net_commission_float' => 0.0,
                'net_commission_vnd' => 0,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
                'commission_confirmed_zero' => true,
            ]),
        ]));

        $estimated = CashbackOrder::query()->where('order_id', 'ORD-EST')->sole();
        $unconfirmed = CashbackOrder::query()->where('order_id', 'ORD-UNCONF')->sole();
        $conflicting = CashbackOrder::query()->where('order_id', 'ORD-CONFLICT')->sole();
        $missing = CashbackOrder::query()->where('order_id', 'ORD-MISSING')->sole();
        $zero = CashbackOrder::query()->where('order_id', 'ORD-ZERO')->sole();

        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $estimated->payout_status);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $unconfirmed->payout_status);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $conflicting->payout_status);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $missing->payout_status);
        $this->assertSame(0, (int) $missing->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $zero->payout_status);
        $this->assertSame(0, (int) $zero->cashback_amount_vnd);
        $this->assertSame(0, (int) $zero->unlocked_amount_vnd);
        $this->assertNull($zero->unlocked_at);
        $this->assertTrue($zero->isConfirmedZero());
        $this->assertSame('Hoàn thành (0đ)', $zero->buyerPayoutLabel());

        $this->assertSame(0, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::query()->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)->count());
        $this->assertGreaterThan(0, (int) $buyer->fresh()->pending_balance);

        // Missing/estimated later report must not erase a confirmed unlocked order.
        $confirmedBuyer = User::factory()->create();
        $service->commitParsed($this->parsed([
            $this->resolvedRow($confirmedBuyer, 'ORD-GUARD', 'ITEM-1', [
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));
        $this->assertSame(13911, (int) $confirmedBuyer->fresh()->available_balance);

        $service->commitParsed($this->parsed([
            $this->resolvedRow($confirmedBuyer, 'ORD-GUARD', 'ITEM-1', [
                'has_net_commission' => false,
                'net_commission_float' => 0.0,
                'net_commission_vnd' => 0,
                'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
                'commission_certainty_reason' => 'missing_commission',
            ]),
        ]));

        $guarded = CashbackOrder::query()->where('order_id', 'ORD-GUARD')->sole();
        $this->assertSame(13911, (int) $guarded->cashback_amount_vnd);
        $this->assertSame(13911, (int) $guarded->unlocked_amount_vnd);
        $this->assertSame(CashbackOrder::CERTAINTY_CONFIRMED, $guarded->commission_certainty);
        $this->assertSame(13911, (int) $confirmedBuyer->fresh()->available_balance);
    }

    public function test_multi_item_order_unlocks_only_valid_items_and_never_double_credits(): void
    {
        Queue::fake();
        $buyer = User::factory()->create();
        $service = app(ShopeeReportImportService::class);

        $service->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-MULTI-1', 'ITEM-A', [
                'unique_item_key' => 'ORD-MULTI-1:ITEM-A:nomodel',
                'net_commission_float' => 28572.0,
                'net_commission_vnd' => 28572,
                'gross_commission_vnd' => 28572,
                'shopee_commission_vnd' => 20000,
                'xtra_commission_vnd' => 8572,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
            $this->resolvedRow($buyer, 'ORD-MULTI-1', 'ITEM-B', [
                'unique_item_key' => 'ORD-MULTI-1:ITEM-B:nomodel',
                'shopee_status' => 'Cancelled',
                'item_status' => 'Cancelled',
                'shopee_item_status' => 'Cancelled',
                'gross_commission_vnd' => 0,
                'shopee_commission_vnd' => 0,
                'xtra_commission_vnd' => 0,
                'net_commission_float' => 0.0,
                'net_commission_vnd' => 0,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $itemA = CashbackOrder::query()->where('unique_item_key', 'ORD-MULTI-1:ITEM-A:nomodel')->sole();
        $itemB = CashbackOrder::query()->where('unique_item_key', 'ORD-MULTI-1:ITEM-B:nomodel')->sole();
        $this->assertSame(2, CashbackOrder::query()->where('order_id', 'ORD-MULTI-1')->count());
        $this->assertSame(20000, (int) $itemA->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $itemA->payout_status);
        $this->assertSame(0, (int) $itemB->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_CANCELLED, $itemB->payout_status);
        $this->assertSame(20000, (int) $buyer->fresh()->available_balance);

        $service->commitParsed($this->parsed([
            $this->resolvedRow($buyer, 'ORD-MULTI-1', 'ITEM-B', [
                'unique_item_key' => 'ORD-MULTI-1:ITEM-B:nomodel',
                'net_commission_float' => 10000.0,
                'net_commission_vnd' => 10000,
                'gross_commission_vnd' => 10000,
                'shopee_commission_vnd' => 10000,
                'xtra_commission_vnd' => 0,
                'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            ]),
        ]));

        $itemB->refresh();
        $this->assertSame(7000, (int) $itemB->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $itemB->payout_status);
        $this->assertSame(27000, (int) $buyer->fresh()->available_balance);
        $this->assertSame(20000, (int) $itemA->fresh()->unlocked_amount_vnd);
    }

    public function test_resolvers_keep_xtra_and_prefer_inclusive_total_without_double_counting(): void
    {
        $resolver = app(OrderCommissionResolver::class);

        $rest = $resolver->resolveRestV3Raw(
            [
                'conversion_status' => 2,
                'capped_commission' => 800000000,
                'total_brand_commission' => 1187300000,
                'estimated_total_commission' => 1987300000,
                'affiliate_net_commission' => '1987300000',
            ],
            ['display_order_status' => 2, 'fraud_complete_time' => 1762000000],
            [
                'item_id' => '111A',
                'actual_amount' => 20000000000,
                'item_commission' => 800000000,
                'capped_brand_commission' => 1187300000,
                'affiliate_item_status' => 2,
                'is_fraud' => 0,
                'fraud_status' => 2,
            ],
        );

        $this->assertSame(8000, $rest['shopee_commission_vnd']);
        $this->assertSame(11873, $rest['xtra_commission_vnd']);
        $this->assertSame(19873, $rest['gross_commission_vnd']);
        $this->assertSame(19873, $rest['net_commission_vnd']);
        $this->assertSame(CashbackOrder::CERTAINTY_CONFIRMED, $rest['commission_certainty']);

        $graph = $resolver->resolveOpenApiItem(
            node: [
                'conversionStatus' => 'Completed',
                'totalCommission' => 19873.0,
                'shopeeCommissionCapped' => 8000.0,
                'sellerCommission' => 11873.0,
                'netCommission' => 19873.0,
            ],
            order: ['orderStatus' => 'Completed', 'orderId' => 'GQL-1'],
            item: [
                'itemId' => 'I1',
                'itemTotalCommission' => 19873.0,
                'itemShopeeCommissionCapped' => 8000.0,
                'itemSellerCommission' => 11873.0,
                'itemNetCommission' => 19873.0,
                'fraudStatus' => 'VERIFIED',
            ],
            totalEntries: 1,
            itemsGrossSum: 19873.0,
            allEntriesHaveGross: true,
            hasItemNet: true,
            nodeGross: 19873.0,
            nodeShopeeCapped: 8000.0,
            nodeSeller: 11873.0,
            nodeNet: 19873.0,
            nodeMcnFee: 0.0,
            nodeMcnRate: 0.0,
        );

        $this->assertSame(8000, $graph['shopee_commission_vnd']);
        $this->assertSame(11873, $graph['xtra_commission_vnd']);
        $this->assertSame(19873, $graph['gross_commission_vnd']);
        $this->assertSame(19873, $graph['net_commission_vnd']);
        $this->assertSame(0, $graph['mcn_fee_vnd']);
        $this->assertSame(CashbackOrder::CERTAINTY_CONFIRMED, $graph['commission_certainty']);
    }

    public function test_guest_xtra_only_order_is_reconciled_without_attribution_or_wallet_credit(): void
    {
        $item = ['item_id' => '100003', 'model_id' => '200003', 'actual_amount' => 8960000000,
            'item_commission' => 0, 'capped_brand_commission' => 89600000, 'affiliate_item_status' => 2,
            'is_fraud' => 0, 'fraud_status' => 2, 'qty' => 1];
        $order = ['order_sn' => 'GUEST', 'display_order_status' => 2, 'fraud_complete_time' => 1761200500, 'items' => [$item]];
        $conversion = ['conversion_status' => 2, 'gross_commission' => 0, 'capped_commission' => 0,
            'total_brand_commission' => 89600000, 'affiliate_net_commission' => '89600000', 'orders' => [$order]];
        $record = CashbackOrder::create([
            'unique_item_key' => 'GUEST:100003:200003', 'order_id' => 'GUEST', 'item_id' => '100003',
            'model_id' => '200003', 'shopee_status' => 'Completed', 'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 89600, 'net_commission_vnd' => 0, 'cashback_rate_percent' => 0,
            'ordered_at' => now()->subDays(100), 'completed_at' => now()->subDays(95),
            'raw_row_json' => compact('conversion', 'order', 'item'),
        ]);

        $service = app(HistoricalOrderReconciliationService::class);
        $service->run(dryRun: true, includeNetwork: false);
        $this->assertSame(0, $record->refresh()->net_commission_vnd);
        $service->run(includeNetwork: false);
        $service->run(includeNetwork: false);
        $this->assertSame(896, $record->refresh()->net_commission_vnd);
        $this->assertSame(896, $record->xtra_commission_vnd);
        $this->assertNull($record->user_id);
        $this->assertSame(0, $record->cashback_amount_vnd);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_historical_reconciliation_updates_old_ready_order_and_auto_unlocks_with_ledger_checks(): void
    {
        Queue::fake();
        $tokenFile = tempnam(sys_get_temp_dir(), 'lg-hist-token-');
        $this->tokenFile = $tokenFile;
        file_put_contents($tokenFile, str_repeat('a', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $tokenFile);

        $buyer = User::factory()->create(['pending_balance' => 0, 'available_balance' => 0, 'telegram_id' => 700011]);
        AffiliateAccount::create([
            'name' => 'Historical LG',
            'affiliate_id' => '17335480149',
            'is_active' => true,
        ]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-HIST-1:ITEM-1:nomodel',
            'user_id' => $buyer->id,
            'order_id' => 'ORD-HIST-1',
            'shop_id' => '300001',
            'item_id' => 'ITEM-1',
            'item_name' => 'Sản phẩm cũ thiếu Xtra',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 2000000,
            'gross_commission_vnd' => 8000,
            'shopee_commission_vnd' => 8000,
            'xtra_commission_vnd' => null,
            'mcn_fee_vnd' => 0,
            'net_commission_vnd' => 8000,
            'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
            'commission_certainty_reason' => 'legacy_pending_verification',
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 5600,
            'unlocked_amount_vnd' => 0,
            'sub1' => $buyer->attribution_code,
            'ordered_at' => now()->subDays(45),
            'completed_at' => now()->subDays(44),
            'last_synced_at' => now()->subDays(44),
        ]);

        $buyer->forceFill(['pending_balance' => 5600])->save();
        WalletTransaction::create([
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_PENDING_ADD,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => 5600,
            'balance_before' => 0,
            'balance_after' => 5600,
            'reference_type' => $order->getMorphClass(),
            'reference_id' => $order->id,
            'note' => 'Seed historical pending',
            'operation_id' => (string) Str::uuid(),
            'created_at' => now()->subDays(44),
            'updated_at' => now()->subDays(44),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8767/v1/conversions' => Http::response([
                'ok' => true,
                'affiliate_id' => '17335480149',
                'mode' => 'rest_v3',
                'fetched_pages' => 1,
                'total_available' => 1,
                'truncated' => false,
                'complete' => true,
                'session_lost' => false,
                'cursor' => null,
                'items' => [[
                    'order_sn' => 'ORD-HIST-1',
                    'shop_id' => '300001',
                    'item_id' => 'ITEM-1',
                    'model_id' => '',
                    'item_name' => 'Sản phẩm cũ thiếu Xtra',
                    'qty' => 1,
                    'order_value' => 2000000,
                    'commission' => 19873,
                    'gross_commission_vnd' => 19873,
                    'shopee_commission_vnd' => 8000,
                    'xtra_commission_vnd' => 11873,
                    'mcn_fee' => 0,
                    'mcn_fee_vnd' => null,
                    'net_commission' => 19873,
                    'net_commission_float' => 19873.0,
                    'net_commission_vnd' => 19873,
                    'has_net_commission' => true,
                    'status' => 'Completed',
                    'item_status' => 'Completed',
                    'fraud_status' => 'VERIFIED',
                    'commission_certainty' => 'confirmed',
                    'commission_certainty_reason' => null,
                    'commission_source' => 'lg_worker_rest_v3',
                    'commission_confirmed_zero' => false,
                    'utm' => $buyer->trackingCode().'-cb-web',
                    'purchase_time' => now()->subDays(45)->timestamp,
                    'complete_time' => now()->subDays(44)->timestamp,
                ]],
            ], 200),
        ]);

        $result = app(HistoricalOrderReconciliationService::class)->run();

        $this->assertTrue($result['ok'], json_encode($result));
        $order->refresh();
        $this->assertSame(13911, (int) $order->cashback_amount_vnd);
        $this->assertSame(13911, (int) $order->unlocked_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(CashbackOrder::CERTAINTY_CONFIRMED, $order->commission_certainty);
        $this->assertSame(11873, (int) $order->xtra_commission_vnd);
        $this->assertSame(13911, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, (int) $buyer->fresh()->pending_balance);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'cashback_orders.historical_reconciled',
        ]);
        $state = AppSetting::current(fresh: true)->historicalReconcileState();
        $this->assertSame('completed', $state['status']);
        $this->assertNull($state['cursor']);
    }

    public function test_historical_reconciliation_dry_run_and_cursor_resume_and_session_loss_preserve_state(): void
    {
        Queue::fake();
        $buyer = User::factory()->create();
        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-HIST-CURSOR:ITEM-1:nomodel',
            'user_id' => $buyer->id,
            'order_id' => 'ORD-HIST-CURSOR',
            'item_id' => 'ITEM-1',
            'item_name' => 'Sản phẩm lịch sử',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 2000000,
            'gross_commission_vnd' => 8000,
            'shopee_commission_vnd' => 8000,
            'xtra_commission_vnd' => null,
            'net_commission_vnd' => 8000,
            'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
            'commission_certainty_reason' => 'legacy_pending_verification',
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 0,
            'unlocked_amount_vnd' => 0,
            'sub1' => $buyer->attribution_code,
            'ordered_at' => now()->subDays(50),
            'last_synced_at' => now()->subDays(50),
        ]);

        $row = $this->resolvedRow($buyer, 'ORD-HIST-CURSOR', 'ITEM-1', [
            'unique_item_key' => 'ORD-HIST-CURSOR:ITEM-1:nomodel',
        ]);
        $cursor = [
            'from_ts' => now()->subDays(60)->timestamp,
            'to_ts' => now()->timestamp,
            'windows' => [['start' => now()->subDays(60)->timestamp, 'end' => now()->timestamp, 'page' => 2]],
        ];

        $sync = \Mockery::mock(AddLiveTagConversionSyncService::class);
        $sync->shouldReceive('resolveProvider')->andReturn('lg_worker');
        $sync->shouldReceive('fetchWindowForReconciliation')
            ->once()
            ->withArgs(function (array $filters): bool {
                return ($filters['provider'] ?? null) === 'lg_worker' && ! isset($filters['cursor']);
            })
            ->andReturn([
                'ok' => true,
                'error' => null,
                'error_code' => null,
                'provider' => 'lg_worker',
                'parsed' => ['filename' => 'hist', 'detected_columns' => [], 'rows' => [$row]],
                'summary' => [],
                'fetched_pages' => 1,
                'total_available' => 1,
                'truncated' => true,
                'complete' => false,
                'session_lost' => false,
                'cursor' => $cursor,
            ]);
        $this->app->instance(AddLiveTagConversionSyncService::class, $sync);

        $service = app(HistoricalOrderReconciliationService::class);
        $dry = $service->run(dryRun: true);

        $this->assertTrue($dry['ok']);
        $this->assertSame(1, $dry['checked']);
        $this->assertSame(0, $dry['updated']);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
        $this->assertSame(0, (int) $order->fresh()->cashback_amount_vnd);
        $stateAfterDry = AppSetting::current(fresh: true)->historicalReconcileState();
        $this->assertNotNull($stateAfterDry['dry_run_summary']);
        $this->assertSame($cursor, $stateAfterDry['cursor']);

        // Next call resumes from persisted cursor and completes the window.
        $sync2 = \Mockery::mock(AddLiveTagConversionSyncService::class);
        $sync2->shouldReceive('resolveProvider')->andReturn('lg_worker');
        $sync2->shouldReceive('fetchWindowForReconciliation')
            ->once()
            ->withArgs(fn (array $filters): bool => ($filters['cursor'] ?? null) === $cursor)
            ->andReturn([
                'ok' => true,
                'error' => null,
                'error_code' => null,
                'provider' => 'lg_worker',
                'parsed' => ['filename' => 'hist', 'detected_columns' => [], 'rows' => []],
                'summary' => [],
                'fetched_pages' => 1,
                'total_available' => 0,
                'truncated' => false,
                'complete' => true,
                'session_lost' => false,
                'cursor' => null,
            ]);
        $this->app->instance(AddLiveTagConversionSyncService::class, $sync2);
        $resumed = app(HistoricalOrderReconciliationService::class)->run();

        $this->assertTrue($resumed['ok']);
        $state = AppSetting::current(fresh: true)->historicalReconcileState();
        $this->assertSame('completed', $state['status']);
        $this->assertNull($state['cursor']);
        $this->assertNotNull($state['last_completed_at']);

        // Session loss keeps the cursor safe and reports an error for retry.
        $order->forceFill([
            'last_reconciled_checked_at' => null,
            'commission_certainty' => CashbackOrder::CERTAINTY_UNCONFIRMED,
        ])->save();
        AppSetting::current(fresh: true)->updateHistoricalReconcileState([
            'status' => 'in_progress',
            'cursor' => $cursor,
            'window_from' => now()->subDays(60)->format('Y-m-d'),
            'window_to' => now()->format('Y-m-d'),
        ]);
        $sync3 = \Mockery::mock(AddLiveTagConversionSyncService::class);
        $sync3->shouldReceive('resolveProvider')->andReturn('lg_worker');
        $sync3->shouldReceive('fetchWindowForReconciliation')->once()->andReturn([
            'ok' => false,
            'error' => 'Phiên đăng nhập Shopee đã hết hạn.',
            'error_code' => 'login_required',
            'provider' => 'lg_worker',
            'parsed' => ['filename' => '', 'detected_columns' => [], 'rows' => []],
            'summary' => [],
            'fetched_pages' => 0,
            'total_available' => 0,
            'truncated' => true,
            'complete' => false,
            'session_lost' => true,
            'cursor' => null,
        ]);
        $this->app->instance(AddLiveTagConversionSyncService::class, $sync3);
        $failed = app(HistoricalOrderReconciliationService::class)->run();

        $this->assertFalse($failed['ok']);
        $this->assertSame('login_required', $failed['error_code']);
        $failedState = AppSetting::current(fresh: true)->historicalReconcileState();
        $this->assertSame('error', $failedState['status']);
        $this->assertSame('login_required', $failedState['last_error_code']);
        $this->assertSame($cursor, $failedState['cursor']);
    }

    public function test_spreadsheet_import_reads_shopee_and_xtra_columns_and_keeps_estimated_rows_pending(): void
    {
        Queue::fake();
        AppSetting::current(fresh: true)->update(['default_cashback_rate' => 70]);
        $buyer = User::factory()->create();
        $estimatedBuyer = User::factory()->create();

        $confirmedPath = $this->csvFile([
            ['Order ID', 'Item ID', 'Order Status', 'Shopee Commission', 'Xtra Commission', 'Net Commission', 'Sub_id1'],
            ['ORD-CSV-XTRA', 'ITEM-1', 'Completed', '8000', '11873', '19873', $buyer->attribution_code],
        ]);
        $estimatedPath = $this->csvFile([
            ['Order ID', 'Item ID', 'Order Status', 'Estimated Net Commission', 'Sub_id1'],
            ['ORD-CSV-EST', 'ITEM-2', 'Completed', '19873', $estimatedBuyer->attribution_code],
        ]);
        try {
            app(ShopeeReportImportService::class)->commit($confirmedPath, null, 'xtra.csv');
            app(ShopeeReportImportService::class)->commit($estimatedPath, null, 'estimated.csv');
        } finally {
            @unlink($confirmedPath);
            @unlink($estimatedPath);
        }

        $confirmedOrder = CashbackOrder::query()->where('order_id', 'ORD-CSV-XTRA')->sole();
        $this->assertSame(8000, (int) $confirmedOrder->shopee_commission_vnd);
        $this->assertSame(11873, (int) $confirmedOrder->xtra_commission_vnd);
        $this->assertSame(19873, (int) $confirmedOrder->net_commission_vnd);
        $this->assertSame(13911, (int) $confirmedOrder->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $confirmedOrder->payout_status);
        $this->assertSame(13911, (int) $buyer->fresh()->available_balance);

        $estimatedOrder = CashbackOrder::query()->where('order_id', 'ORD-CSV-EST')->sole();
        $this->assertSame(CashbackOrder::CERTAINTY_ESTIMATED, $estimatedOrder->commission_certainty);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $estimatedOrder->payout_status);
        $this->assertSame(0, (int) $estimatedOrder->unlocked_amount_vnd);
        $this->assertSame(13911, (int) $estimatedBuyer->fresh()->pending_balance);
        $this->assertSame(0, (int) $estimatedBuyer->fresh()->available_balance);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function csvFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'issue111_');
        $handle = fopen($path, 'wb');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);

        return $path;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{filename: string, detected_columns: array<string, string>, rows: list<array<string, mixed>>}
     */
    private function parsed(array $rows): array
    {
        return [
            'filename' => 'issue111_test.csv',
            'detected_columns' => ['source' => 'test'],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function resolvedRow(User $buyer, string $orderId, string $itemId, array $overrides = []): array
    {
        return array_merge([
            'line_number' => 2,
            'unique_item_key' => "{$orderId}:{$itemId}:nomodel",
            'order_id' => $orderId,
            'shop_id' => '300001',
            'item_id' => $itemId,
            'model_id' => '',
            'item_name' => "Sản phẩm {$itemId}",
            'item_image_url' => 'https://cf.shopee.vn/file/abc123456789',
            'quantity' => 1,
            'buyer_type' => 'NEW',
            'shopee_status' => 'Completed',
            'item_status' => 'Completed',
            'shopee_item_status' => 'Completed',
            'fraud_status' => 'VERIFIED',
            'invalid_reason' => null,
            'order_amount_vnd' => 2000000,
            'gross_commission_vnd' => 19873,
            'shopee_commission_vnd' => 8000,
            'xtra_commission_vnd' => 11873,
            'mcn_fee_vnd' => null,
            'has_net_commission' => true,
            'net_commission_float' => 19873.0,
            'net_commission_vnd' => 19873,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'commission_certainty_reason' => null,
            'commission_source' => 'lg_worker_rest_v3',
            'commission_confirmed_zero' => false,
            'sub1' => $buyer->attribution_code,
            'sub2' => 'cb',
            'sub3' => 'web',
            'sub4' => '',
            'sub5' => '',
            'ordered_at' => now()->format('Y-m-d H:i:s'),
            'completed_at' => now()->format('Y-m-d H:i:s'),
            'sync_source' => CashbackOrderEvent::SOURCE_LG_WORKER,
            'raw_row' => [],
        ], $overrides);
    }
}

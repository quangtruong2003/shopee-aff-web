<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\BudgetBucket;
use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Services\AdminAuditLogService;
use App\Services\BudgetGuardService;
use App\Services\MarginGuardrailService;
use App\Services\OrderMonetizationHookService;
use App\Services\PromoFlashService;
use App\Services\ReferralFraudService;
use App\Services\ReferralService;
use App\Services\ShopeeReportImportService;
use App\Services\VipService;
use App\Services\WalletService;
use Database\Seeders\MonetizationDefaultsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MoneyCoreHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        $this->seed(MonetizationDefaultsSeeder::class);

        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'default_cashback_rate' => 70,
            'first_withdrawal_min_vnd' => 50_000,
            'subsequent_withdrawal_min_vnd' => 10_000,
            'withdrawal_fee_vnd' => 0,
            'auto_unlock_completed' => false,
        ]);
        $settings->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_qualifying_comm_min_vnd' => 50_000,
            'referral_hold_days' => 7,
            'referral_reward_duration_days' => 365,
            'referral_activation_bonus_enabled' => false,
            'referral_referrer_fixed_bonus_vnd' => 5_000,
            'referral_referee_welcome_bonus_vnd' => 3_000,
            'referral_auto_flag_ip_daily_limit' => 3,
        ]);
        $settings->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_wallet_conversion_enabled' => true,
            'vip_wallet_discount_percent' => 0,
            'vip_vietqr_enabled' => true,
            'vip_receiving_bank_code' => 'VCB',
            'vip_receiving_bank_account' => '012345678901',
            'vip_receiving_bank_name' => 'CONG TY HOAN TIEN',
            'vip_transfer_prefix' => 'VIP',
        ]);
        $settings->applySectionPayload('promotions_missions', [
            'promo_codes_enabled' => true,
            'flash_deals_enabled' => true,
            'missions_enabled' => true,
            'missions_daily_budget_vnd' => 500_000,
        ]);
        $settings->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 15,
            'max_order_bonus_vnd' => 100_000,
            'promo_daily_budget_vnd' => 10_000_000,
            'promo_monthly_budget_vnd' => 100_000_000,
        ]);
        AppSetting::clearCache();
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

    public function test_f38_auto_unlock_delta_without_referral_pays_incremental_boost_once(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $this->createVipSubscription($buyer, ['boost_percent' => 5, 'monthly_cap_vnd' => 500_000]);

        $this->commitCompleted('ORD-AUTO-NOREF', $buyer, 100_000);

        $order = CashbackOrder::query()->where('order_id', 'ORD-AUTO-NOREF')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);
        $this->assertSame(100_000, (int) $order->monetization_net_baseline_vnd);
        $this->assertNotNull($order->monetization_processed_at);
        $this->assertSame(75_000, (int) $buyer->fresh()->available_balance);

        // Increase net commission on an already-unlocked order with no referral row.
        $this->commitCompleted('ORD-AUTO-NOREF', $buyer, 200_000);

        $order->refresh();
        $this->assertSame(10_000, (int) $order->boost_amount_vnd);
        $this->assertSame(200_000, (int) $order->monetization_net_baseline_vnd);
        $this->assertSame(150_000, (int) $buyer->fresh()->available_balance);
        $this->assertSame(2, WalletTransaction::query()
            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
            ->where('reference_id', $order->id)
            ->count());

        // Re-syncing the unchanged row must not pay the delta twice.
        $this->commitCompleted('ORD-AUTO-NOREF', $buyer, 200_000);
        $this->assertSame(150_000, (int) $buyer->fresh()->available_balance);
        $this->assertSame(10_000, (int) $order->fresh()->boost_amount_vnd);
    }

    public function test_f38_heal_is_idempotent_when_referral_is_flagged_between_syncs(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $referrer = User::factory()->create();
        $referral = $this->bindCleanReferral($referrer, $buyer);
        $this->createVipSubscription($buyer, ['boost_percent' => 5, 'monthly_cap_vnd' => 500_000]);

        $this->commitCompleted('ORD-HEAL-FLAG', $buyer, 100_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-HEAL-FLAG')->firstOrFail();
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);

        // Referral becomes flagged, so syncOrderCommission can no longer refresh base_amount_vnd.
        $referral->forceFill([
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ])->save();
        $commission = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->firstOrFail();
        $this->assertSame(100_000, (int) $commission->base_amount_vnd);

        $this->commitCompleted('ORD-HEAL-FLAG', $buyer, 200_000);
        $this->assertSame(10_000, (int) $order->fresh()->boost_amount_vnd);
        $this->assertSame(200_000, (int) $order->fresh()->monetization_net_baseline_vnd);
        // Referral base stayed stale due to flag; baseline must prevent duplicate boost on resync.
        $this->assertSame(100_000, (int) $commission->fresh()->base_amount_vnd);

        $this->commitCompleted('ORD-HEAL-FLAG', $buyer, 200_000);
        $this->assertSame(10_000, (int) $order->fresh()->boost_amount_vnd);
        $this->assertSame(2, WalletTransaction::query()
            ->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)
            ->where('reference_id', $order->id)
            ->count());
    }

    public function test_f22_unlocked_order_with_zero_boost_is_not_retroactively_paid_after_month_rollover(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $this->createVipSubscription($buyer, [
            'boost_percent' => 5,
            'monthly_cap_vnd' => 100_000,
            'boost_used' => 100_000,
            'boost_month_key' => '2026-12',
        ]);

        $this->commitCompleted('ORD-ZERO-BOOST', $buyer, 100_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-ZERO-BOOST')->firstOrFail();
        $this->assertSame(0, (int) $order->boost_amount_vnd);
        $this->assertNotNull($order->monetization_processed_at);
        $this->assertSame(70_000, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::query()->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)->count());

        // New month: monthly VIP cap resets, but the already-processed order must not gain retroactive boost.
        $this->travelTo('2027-01-05 10:00:00');
        $this->commitCompleted('ORD-ZERO-BOOST', $buyer, 100_000);

        $this->assertSame(0, (int) $order->fresh()->boost_amount_vnd);
        $this->assertSame(70_000, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::query()->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)->count());
    }

    public function test_f38_delta_respects_max_order_bonus_and_multi_source_caps(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        // Scenario A: per-order bonus cap already reached; net increase pays no extra boost.
        $settings = AppSetting::current();
        $settings->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 15,
            'max_order_bonus_vnd' => 100_000,
        ]);
        AppSetting::clearCache();

        $buyerA = User::factory()->create();
        $this->createVipSubscription($buyerA, [
            'boost_percent' => 10,
            'monthly_cap_vnd' => 500_000,
            'ends_at' => now()->addDays(30),
        ]);
        $orderA = $this->createOrder($buyerA, 'ORD-MAX-BONUS', ['net_commission_vnd' => 1_000_000]);
        $hook = app(OrderMonetizationHookService::class);
        $hook->onOrderSynced($orderA, CashbackOrder::PAYOUT_READY);
        $orderA->refresh()->forceFill([
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_amount_vnd' => (int) $orderA->cashback_amount_vnd,
            'unlocked_at' => now(),
        ])->save();
        $hook->onOrderUnlocked($orderA->fresh());

        $this->assertSame(100_000, (int) $orderA->fresh()->boost_amount_vnd);
        $orderA->forceFill(['net_commission_vnd' => 2_000_000])->save();
        $hook->onOrderSynced($orderA->fresh(), CashbackOrder::PAYOUT_UNLOCKED);
        $this->assertSame(100_000, (int) $orderA->fresh()->boost_amount_vnd);

        // Scenario B: multi-source boost (vip+flash+ticket) must not reset per-source caps on delta.
        $buyerB = User::factory()->create();
        $this->createVipSubscription($buyerB, [
            'boost_percent' => 5,
            'monthly_cap_vnd' => 500_000,
            'ends_at' => now()->addDays(30),
        ]);
        $flash = FlashCampaign::query()->create([
            'title' => 'Flash Multi Cap',
            'slug' => 'flash-multi-cap',
            'boost_percent' => 4,
            'max_bonus_per_order_vnd' => 6_000,
            'min_order_amount_vnd' => 50_000,
            'max_claims' => 10,
            'budget_cap_vnd' => 500_000,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
            'is_active' => true,
        ]);
        $ticket = UserBoostTicket::query()->create([
            'user_id' => $buyerB->id,
            'source' => UserBoostTicket::SOURCE_ADMIN_GRANT,
            'boost_percent' => 3,
            'max_bonus_vnd' => 5_000,
            'status' => UserBoostTicket::STATUS_ACTIVE,
            'created_at' => now()->subMinute(),
            'expires_at' => now()->addDay(),
        ]);

        $this->commitCompleted('ORD-MULTI-CAP', $buyerB, 100_000);
        $orderB = CashbackOrder::query()->where('order_id', 'ORD-MULTI-CAP')->firstOrFail();
        $this->assertSame(12_000, (int) $orderB->boost_amount_vnd);
        $this->assertSame('vip+flash+ticket', $orderB->boost_source);
        $breakdown = $orderB->boost_breakdown_json;
        $this->assertSame(5_000, (int) $breakdown['vip']);
        $this->assertSame(4_000, (int) $breakdown['flash']);
        $this->assertSame(3_000, (int) $breakdown['ticket']);

        $this->commitCompleted('ORD-MULTI-CAP', $buyerB, 1_000_000);
        $orderB->refresh();
        $this->assertSame(50_000 + 6_000 + 5_000, (int) $orderB->boost_amount_vnd);
        $this->assertSame(50_000, (int) $orderB->boost_breakdown_json['vip']);
        $this->assertSame(6_000, (int) $orderB->boost_breakdown_json['flash']);
        $this->assertSame(5_000, (int) $orderB->boost_breakdown_json['ticket']);
        $this->assertSame(6_000, (int) $flash->fresh()->budget_spent_vnd);
        $this->assertSame(5_000, (int) $ticket->fresh()->applied_bonus_vnd);
    }

    public function test_f38_flash_delta_still_pays_when_campaign_is_full_and_inactive(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $flash = FlashCampaign::query()->create([
            'title' => 'Flash Full Delta',
            'slug' => 'flash-full-delta',
            'boost_percent' => 4,
            'max_bonus_per_order_vnd' => 50_000,
            'min_order_amount_vnd' => 50_000,
            'max_claims' => 1,
            'budget_cap_vnd' => 500_000,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
            'is_active' => true,
        ]);

        $this->commitCompleted('ORD-FLASH-FULL', $buyer, 100_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-FLASH-FULL')->firstOrFail();
        $this->assertSame(4_000, (int) $order->boost_amount_vnd);
        $this->assertSame(1, (int) $flash->fresh()->claimed_count);

        // Campaign becomes full (max_claims=1) and is disabled after the order was boosted.
        $flash->forceFill(['is_active' => false])->save();

        $this->commitCompleted('ORD-FLASH-FULL', $buyer, 200_000);
        $order->refresh();
        $this->assertSame(8_000, (int) $order->boost_amount_vnd);
        $this->assertSame(8_000, (int) $flash->fresh()->budget_spent_vnd);
        $this->assertSame(1, (int) $flash->fresh()->claimed_count);
    }

    public function test_f38_decrease_after_increase_claws_back_boost_proportionally(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $vipSub = $this->createVipSubscription($buyer, ['boost_percent' => 5, 'monthly_cap_vnd' => 500_000]);

        $this->commitCompleted('ORD-DECREASE', $buyer, 100_000);
        $this->commitCompleted('ORD-DECREASE', $buyer, 200_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-DECREASE')->firstOrFail();
        $this->assertSame(10_000, (int) $order->boost_amount_vnd);
        $this->assertSame(150_000, (int) $buyer->fresh()->available_balance);

        // Net falls from 200k to 150k without a full clawback (direct hook heal path).
        $order->forceFill(['net_commission_vnd' => 150_000])->save();
        app(OrderMonetizationHookService::class)->onOrderSynced($order->fresh(), CashbackOrder::PAYOUT_UNLOCKED);

        $order->refresh();
        $this->assertSame(7_500, (int) $order->boost_amount_vnd);
        $this->assertSame(150_000, (int) $order->monetization_net_baseline_vnd);
        $this->assertSame(147_500, (int) $buyer->fresh()->available_balance);
        $this->assertSame(7_500, (int) $vipSub->fresh()->boost_used_this_month_vnd);
    }

    public function test_f38_full_clawback_then_re_unlock_credits_boost_again(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $vipSub = $this->createVipSubscription($buyer, ['boost_percent' => 5, 'monthly_cap_vnd' => 500_000]);

        $this->commitCompleted('ORD-CLAW-REUNLOCK', $buyer, 100_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-CLAW-REUNLOCK')->firstOrFail();
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);
        $this->assertSame(75_000, (int) $buyer->fresh()->available_balance);

        $this->commitRawRow('ORD-CLAW-REUNLOCK', $buyer, 'Đã hủy', 0);
        $order->refresh();
        $this->assertSame(CashbackOrder::PAYOUT_CLAWBACK, $order->payout_status);
        $this->assertSame(0, (int) $order->boost_amount_vnd);
        $this->assertNull($order->monetization_processed_at);
        $this->assertSame(0, (int) $buyer->fresh()->available_balance);
        $this->assertSame(0, (int) $vipSub->fresh()->boost_used_this_month_vnd);

        $this->commitCompleted('ORD-CLAW-REUNLOCK', $buyer, 100_000);
        $order->refresh();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);
        $this->assertSame(75_000, (int) $buyer->fresh()->available_balance);
        $this->assertNotNull($order->monetization_processed_at);
    }

    public function test_f23_blank_commission_for_completed_or_paid_rows_is_skipped_without_clawback(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        AppSetting::current()->update(['auto_unlock_completed' => true]);

        $buyer = User::factory()->create();
        $this->commitCompleted('ORD-BLANK-COMM', $buyer, 100_000);
        $order = CashbackOrder::query()->where('order_id', 'ORD-BLANK-COMM')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(70_000, (int) $buyer->fresh()->available_balance);

        $service = app(ShopeeReportImportService::class);
        foreach (['Completed', 'Paid'] as $status) {
            $path = $this->makeCsv([
                ['Order ID', 'Item ID', 'Order Status', 'Net Commission', 'Sub_id1'],
                ['ORD-BLANK-COMM', '1', $status, '', $buyer->attribution_code],
            ]);
            $batch = $service->commit($path, null, 'blank-commission.csv');

            $this->assertSame(0, $batch->updated_rows);
            $this->assertSame(1, $batch->skipped_rows);
            $this->assertSame(0, $batch->clawback_rows);
            $this->assertStringContainsString('Hoa hồng', (string) ($batch->summary_json['errors'][0]['reason'] ?? ''));

            $order->refresh();
            $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
            $this->assertSame(70_000, (int) $order->unlocked_amount_vnd);
            $this->assertSame(70_000, (int) $buyer->fresh()->available_balance);
        }
    }

    public function test_f17_multiword_negations_and_underscore_statuses_are_recognized(): void
    {
        $service = app(ShopeeReportImportService::class);

        $this->assertSame('completed', $service->normalizeStatus('Completed', null, 'Không có dấu hiệu gian lận'));
        $this->assertSame('completed', $service->normalizeStatus('Completed', null, 'Không phải gian lận'));
        $this->assertSame('completed', $service->normalizeStatus('Completed', 'Chưa bị hủy'));
        $this->assertSame('completed', $service->normalizeStatus('Completed', null, 'non_fraud'));
        $this->assertSame('cancelled', $service->normalizeStatus('Completed', null, 'Không hợp lệ'));

        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('Không có dấu hiệu gian lận'));
        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('Không phải gian lận'));
        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('Chưa bị hủy'));
        $this->assertSame('unknown', CashbackOrder::normalizeShopeeStatusCode('non_fraud'));
        $this->assertSame('invalid', CashbackOrder::normalizeShopeeStatusCode('Không hợp lệ'));
        $this->assertSame('cancelled', CashbackOrder::normalizeShopeeStatusCode('Đã hủy'));

        $member = User::factory()->create();
        AppSetting::current()->update(['auto_unlock_completed' => false]);
        $path = $this->makeCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Item Status', 'Fraud Status', 'Net Commission', 'Sub_id1'],
            ['ORD-MULTI-NEG', '11', 'Completed', 'Chưa bị hủy', 'Không có dấu hiệu gian lận', '10000', $member->attribution_code],
        ]);
        $service->commit($path, null, 'multi-negation.csv');
        $order = CashbackOrder::query()->where('order_id', 'ORD-MULTI-NEG')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->payout_status);
        $this->assertSame(7_000, (int) $order->cashback_amount_vnd);
    }

    public function test_f21_commit_parsed_only_marks_reconciled_when_complete_and_reconciled(): void
    {
        $member = User::factory()->create();
        $service = app(ShopeeReportImportService::class);

        AppSetting::current()->update(['last_reconciled_at' => null]);
        AppSetting::clearCache();

        $parsed = [
            'filename' => 'not-reconciled.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => 'NR:1:nomodel',
                'order_id' => 'NR',
                'item_id' => '1',
                'sub1' => $member->attribution_code,
            ])],
        ];
        $service->commitParsed($parsed, null, false);
        $this->assertNull(AppSetting::current(fresh: true)->last_reconciled_at);

        // All rows invalid -> do not mark reconciled.
        $allInvalid = [
            'filename' => 'all-invalid.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => 'BAD:1:nomodel',
                'order_id' => '',
            ])],
        ];
        $service->commitParsed($allInvalid);
        $this->assertNull(AppSetting::current(fresh: true)->last_reconciled_at);

        $service->commitParsed($parsed);
        $this->assertNotNull(AppSetting::current(fresh: true)->last_reconciled_at);
    }

    public function test_f12_budget_guard_uses_atomic_updates_without_insert_on_existing_bucket(): void
    {
        $guard = app(BudgetGuardService::class);
        $this->assertTrue($guard->consume('atomic_daily', '2026-12-28', 1_000, 5_000));

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertTrue($guard->consume('atomic_daily', '2026-12-28', 1_000, 5_000));
        $this->assertFalse(collect($queries)->contains(
            static fn (string $sql): bool => str_contains(strtolower($sql), 'insert'),
        ),
            'Existing bucket must not be touched by INSERT IGNORE before locking.');
        $this->assertFalse($guard->consume('atomic_daily', '2026-12-28', 3_001, 5_000));
        $this->assertSame(2_000, (int) BudgetBucket::query()
            ->where('bucket_key', 'atomic_daily')
            ->where('period_key', '2026-12-28')
            ->value('spent_vnd'));
        $this->assertTrue($guard->consume('atomic_daily', '2026-12-28', 3_000, 5_000));
        $this->assertFalse($guard->consume('atomic_daily', '2026-12-28', 1, 5_000));

        // Multi-bucket consumption rolls back earlier buckets when a later cap is breached.
        AppSetting::current()->applySectionPayload('promotions_missions', [
            'missions_daily_budget_vnd' => 1_000,
        ]);
        AppSetting::current()->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 5_000,
            'promo_monthly_budget_vnd' => 100_000,
        ]);
        AppSetting::clearCache();

        $this->assertTrue($guard->consumePromoBudget(3_000));
        $this->assertFalse($guard->consumePromoBudget(3_000));
        $dayKey = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $monthKey = now('Asia/Ho_Chi_Minh')->format('Y-m');
        $this->assertSame(3_000, (int) BudgetBucket::query()
            ->where('bucket_key', BudgetBucket::BUCKET_PROMO_DAILY)
            ->where('period_key', $dayKey)
            ->value('spent_vnd'));
        $this->assertSame(3_000, (int) BudgetBucket::query()
            ->where('bucket_key', BudgetBucket::BUCKET_PROMO_MONTHLY)
            ->where('period_key', $monthKey)
            ->value('spent_vnd'));

        $guard->refundPromoBudget(1_500, $dayKey, $monthKey);
        $this->assertSame(1_500, (int) BudgetBucket::query()
            ->where('bucket_key', BudgetBucket::BUCKET_PROMO_DAILY)
            ->where('period_key', $dayKey)
            ->value('spent_vnd'));
    }

    public function test_f30_approve_flagged_referral_replays_vip_cash_commission_inside_transaction(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $referral = Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ]);

        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $vipService = app(VipService::class);
        $sub = $vipService->createVietQrOrder($referee, $plan, 'flagged-vip-1');
        $approved = $vipService->approveVietQrOrder($sub, $admin, 'Duyệt thanh toán');
        $paidVnd = (int) $approved->paid_amount_vnd;
        $expectedCommission = intdiv($paidVnd * 10, 100);

        // While referral is flagged, VIP cash commission is not recorded.
        $this->assertNull(ReferralCommission::query()->where('idempotency_key', "ref_vip:{$approved->id}")->first());

        $referralService = app(ReferralService::class);
        $referralService->approveFlaggedReferral($referral, $admin, 'Đã xác minh');
        $this->assertSame(Referral::FRAUD_CLEAN, $referral->fresh()->fraud_status);

        $commission = ReferralCommission::query()->where('idempotency_key', "ref_vip:{$approved->id}")->firstOrFail();
        $this->assertSame(ReferralCommission::SOURCE_VIP_CASH, $commission->source_type);
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commission->status);
        $this->assertSame($expectedCommission, (int) $commission->commission_vnd);
        $this->assertSame(1, ReferralCommission::query()->where('idempotency_key', "ref_vip:{$approved->id}")->count());

        // Replay is idempotent on repeated approval.
        $referralService->approveFlaggedReferral($referral, $admin, 'Duyệt lại');
        $this->assertSame(1, ReferralCommission::query()->where('idempotency_key', "ref_vip:{$approved->id}")->count());

        // Failure during replay rolls back the referral approval and any commission writes.
        $referee2 = User::factory()->create();
        $referral2 = Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee2->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ]);
        $sub2 = $vipService->createVietQrOrder($referee2, $plan, 'flagged-vip-2');
        $vipService->approveVietQrOrder($sub2, $admin, 'Duyệt thanh toán 2');

        $mockWallet = Mockery::mock(WalletService::class)->makePartial();
        $mockWallet->shouldReceive('addReferralPending')->andThrow(new RuntimeException('wallet failure'));
        $failingService = new ReferralService(
            app(ReferralFraudService::class),
            $mockWallet,
            app(MarginGuardrailService::class),
            app(BudgetGuardService::class),
            app(AdminAuditLogService::class),
        );

        try {
            $failingService->approveFlaggedReferral($referral2, $admin, 'Duyệt lỗi');
            $this->fail('Expected replay failure to bubble up.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('wallet failure', $exception->getMessage());
        }

        $this->assertSame(Referral::FRAUD_FLAGGED, $referral2->fresh()->fraud_status);
        $this->assertNull(ReferralCommission::query()->where('idempotency_key', "ref_vip:{$sub2->fresh()->id}")->first());
    }

    public function test_f39_reapply_promo_blocks_when_code_is_disabled_exhausted_or_over_budget(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $admin = User::factory()->create(['is_admin' => true]);
        $vipService = app(VipService::class);
        $plan = VipPlan::query()->where('slug', 'vip-nam')->firstOrFail();

        foreach (['disabled', 'exhausted', 'budget'] as $scenario) {
            $buyer = User::factory()->create();
            $promo = PromoCode::query()->create([
                'code' => 'VIPBLOCK-'.strtoupper($scenario),
                'name' => 'Promo '.$scenario,
                'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
                'reward_value' => 10,
                'max_total_uses' => 1,
                'max_uses_per_user' => 1,
                'budget_cap_vnd' => 100_000,
                'is_active' => true,
            ]);
            $order = $vipService->createVietQrOrder($buyer, $plan, 'vip-block-'.$scenario, $promo->code);
            $this->assertSame(1, (int) $promo->fresh()->used_count);

            $this->travelTo('2026-12-11 12:00:00');
            $vipService->expireStaleSubscriptions();
            $order->refresh();
            $this->assertSame(VipSubscription::STATUS_EXPIRED, $order->status);
            $this->assertSame(0, (int) $promo->fresh()->used_count);

            if ($scenario === 'disabled') {
                $promo->forceFill(['is_active' => false])->save();
            } elseif ($scenario === 'exhausted') {
                $promo->forceFill(['used_count' => 1])->save();
            } else {
                $promo->forceFill(['budget_spent_vnd' => 100_000])->save();
            }
            $expectedUsedCount = (int) $promo->fresh()->used_count;

            try {
                $vipService->approveVietQrOrder($order, $admin, 'Duyệt ngoại lệ');
                $this->fail("Expected promo reapply rejection for scenario {$scenario}.");
            } catch (DomainException $exception) {
                $this->assertStringContainsString('áp dụng lại', $exception->getMessage());
            }

            $order->refresh();
            $this->assertSame(VipSubscription::STATUS_EXPIRED, $order->status);
            $this->assertSame(
                PromoRedemption::STATUS_REVERSED,
                PromoRedemption::query()->where('reference_id', $order->id)->where('reference_type', $order->getMorphClass())->value('status'),
            );
            $this->assertSame($expectedUsedCount, (int) $promo->fresh()->used_count);

            $this->travelTo('2026-12-10 10:00:00');
        }
    }

    public function test_f31_boost_ticket_expiry_and_partial_use_refund_promo_budget(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $service = app(PromoFlashService::class);

        $promo = PromoCode::query()->create([
            'code' => 'TIXREFUND',
            'name' => 'Vé hết hạn hoàn ngân sách',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 5,
            'max_discount_vnd' => 40_000,
            'ticket_ttl_hours' => 48,
            'budget_cap_vnd' => 50_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        $user1 = User::factory()->create();
        $redeemed = $service->redeemPromoCode($user1, 'TIXREFUND', 'tix-refund-1');
        $ticket = $redeemed['ticket'];
        $this->assertSame(40_000, (int) $ticket->fresh()->budget_reserved_vnd);
        $this->assertSame(40_000, (int) $promo->fresh()->budget_spent_vnd);
        $dayKey = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $monthKey = now('Asia/Ho_Chi_Minh')->format('Y-m');
        $this->assertSame(40_000, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_DAILY)->where('period_key', $dayKey)->value('spent_vnd'));
        $this->assertSame(40_000, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_MONTHLY)->where('period_key', $monthKey)->value('spent_vnd'));

        $this->travelTo('2026-12-12 11:00:00');
        $this->artisan('boost:expire-tickets')->assertSuccessful();
        $ticket->refresh();
        $this->assertSame(UserBoostTicket::STATUS_EXPIRED, $ticket->status);
        $this->assertSame(40_000, (int) $ticket->budget_refunded_vnd);
        $this->assertSame(0, (int) $promo->fresh()->budget_spent_vnd);
        $this->assertSame(0, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_DAILY)->where('period_key', $dayKey)->value('spent_vnd'));
        $this->assertSame(0, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_MONTHLY)->where('period_key', $monthKey)->value('spent_vnd'));

        // Idempotent repeat run must not refund twice.
        $this->artisan('boost:expire-tickets')->assertSuccessful();
        $this->assertSame(40_000, (int) $ticket->fresh()->budget_refunded_vnd);

        // Partial use: ticket pays 5% of 100k net = 5k; the unused 35k budget is refunded.
        $this->travelTo('2026-12-13 10:00:00');
        $promoPartial = PromoCode::query()->create([
            'code' => 'TIXPARTIAL',
            'name' => 'Vé dùng một phần',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 5,
            'max_discount_vnd' => 40_000,
            'ticket_ttl_hours' => 48,
            'budget_cap_vnd' => 50_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        $user2 = User::factory()->create();
        $partial = $service->redeemPromoCode($user2, 'TIXPARTIAL', 'tix-partial-1');
        $partialTicket = $partial['ticket'];
        $partialDay = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $partialMonth = now('Asia/Ho_Chi_Minh')->format('Y-m');

        AppSetting::current()->update(['auto_unlock_completed' => true]);
        $this->commitCompleted('ORD-TICKET-PARTIAL', $user2, 100_000);

        $order = CashbackOrder::query()->where('order_id', 'ORD-TICKET-PARTIAL')->firstOrFail();
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);
        $this->assertSame('ticket', $order->boost_source);
        $partialTicket->refresh();
        $this->assertSame(UserBoostTicket::STATUS_USED, $partialTicket->status);
        $this->assertSame(5_000, (int) $partialTicket->applied_bonus_vnd);

        $this->artisan('boost:expire-tickets')->assertSuccessful();
        $partialTicket->refresh();
        $this->assertSame(35_000, (int) $partialTicket->budget_refunded_vnd);
        $this->assertSame(5_000, (int) $promoPartial->fresh()->budget_spent_vnd);
        $this->assertSame(5_000, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_DAILY)->where('period_key', $partialDay)->value('spent_vnd'));
        $this->assertSame(5_000, (int) BudgetBucket::query()->where('bucket_key', BudgetBucket::BUCKET_PROMO_MONTHLY)->where('period_key', $partialMonth)->value('spent_vnd'));
    }

    private function commitCompleted(string $orderId, User $user, int $netCommissionVnd): void
    {
        $this->commitRawRow($orderId, $user, 'Completed', $netCommissionVnd);
    }

    private function commitRawRow(string $orderId, User $user, string $status, int $netCommissionVnd): void
    {
        $parsed = [
            'filename' => 'money-core.csv',
            'detected_columns' => [],
            'rows' => [$this->parsedRow([
                'unique_item_key' => "{$orderId}:1:nomodel",
                'order_id' => $orderId,
                'item_id' => '1',
                'shopee_status' => $status,
                'shopee_item_status' => $status,
                'order_amount_vnd' => 1_000_000,
                'net_commission_float' => (float) $netCommissionVnd,
                'net_commission_vnd' => $netCommissionVnd,
                'has_net_commission' => true,
                'sub1' => $user->attribution_code,
            ])],
        ];

        $batch = app(ShopeeReportImportService::class)->commitParsed($parsed);
        $this->assertSame(1, $batch->inserted_rows + $batch->updated_rows + ($batch->skipped_rows > 0 ? 1 : 0));
    }

    private function parsedRow(array $overrides = []): array
    {
        return array_replace([
            'line_number' => 2,
            'unique_item_key' => 'ORD:1:nomodel',
            'order_id' => 'ORD',
            'item_id' => '1',
            'model_id' => '',
            'item_name' => 'Sản phẩm',
            'shopee_status' => 'Completed',
            'item_status' => 'Completed',
            'shopee_item_status' => 'Completed',
            'fraud_status' => null,
            'invalid_reason' => null,
            'affiliate_id' => null,
            'order_amount_vnd' => 1_000_000,
            'gross_commission_vnd' => null,
            'mcn_fee_vnd' => null,
            'net_commission_float' => 100_000.0,
            'net_commission_vnd' => 100_000,
            'has_net_commission' => true,
            'sub1' => null,
            'sub2' => null,
            'sub3' => null,
            'sub4' => null,
            'sub5' => null,
            'clicked_at' => null,
            'ordered_at' => null,
            'completed_at' => null,
            'sync_source' => null,
            'raw_row' => [],
        ], $overrides);
    }

    private function bindCleanReferral(User $referrer, User $referee): Referral
    {
        $referee->forceFill(['referred_by_user_id' => $referrer->id])->save();

        return Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'fraud_score' => 0,
        ]);
    }

    private function createVipSubscription(User $user, array $overrides = []): VipSubscription
    {
        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $boost = (int) ($overrides['boost_percent'] ?? 5);
        $cap = (int) ($overrides['monthly_cap_vnd'] ?? 100_000);

        return VipSubscription::query()->create([
            'user_id' => $user->id,
            'vip_plan_id' => $plan->id,
            'idempotency_key' => (string) ($overrides['idempotency_key'] ?? 'vip-sub-'.uniqid()),
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => (int) $plan->price_vnd,
            'discount_vnd' => 0,
            'paid_amount_vnd' => (int) $plan->price_vnd,
            'cashback_boost_percent_snapshot' => $boost,
            'monthly_boost_cap_vnd_snapshot' => $cap,
            'boost_used_this_month_vnd' => (int) ($overrides['boost_used'] ?? 0),
            'boost_month_key' => $overrides['boost_month_key'] ?? now('Asia/Ho_Chi_Minh')->format('Y-m'),
            'starts_at' => $overrides['starts_at'] ?? now()->subDay(),
            'ends_at' => $overrides['ends_at'] ?? now()->addDays(30),
            'approved_at' => now(),
        ]);
    }

    private function createOrder(User $user, string $orderId, array $overrides = []): CashbackOrder
    {
        $net = (int) ($overrides['net_commission_vnd'] ?? 100_000);
        $rate = (int) ($overrides['cashback_rate_percent'] ?? 70);

        return CashbackOrder::query()->create(array_merge([
            'unique_item_key' => "{$orderId}:1:nomodel",
            'user_id' => $user->id,
            'order_id' => $orderId,
            'item_id' => '1',
            'model_id' => '',
            'item_name' => 'Test item '.$orderId,
            'quantity' => 1,
            'shopee_status' => 'Hoàn thành',
            'shopee_item_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 1_000_000,
            'gross_commission_vnd' => $net,
            'mcn_fee_vnd' => 0,
            'net_commission_vnd' => $net,
            'cashback_rate_percent' => $rate,
            'cashback_amount_vnd' => intdiv($net * $rate, 100),
            'unlocked_amount_vnd' => 0,
            'boost_amount_vnd' => 0,
            'boost_source' => null,
            'margin_guardrail_applied' => false,
            'has_clawback' => false,
            'ordered_at' => now(),
            'completed_at' => now(),
        ], $overrides));
    }

    /**
     * @param  array<int, array<int, string|int|float>>  $rows
     */
    private function makeCsv(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'money_core_'.uniqid('', true).'.csv';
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

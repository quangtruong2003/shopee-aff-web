<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\LegalDocument;
use App\Models\Mission;
use App\Models\MissionClaim;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Services\CheckinMissionService;
use App\Services\OrderMonetizationHookService;
use App\Services\PromoFlashService;
use App\Services\ReferralService;
use App\Services\VipService;
use App\Services\WalletService;
use Database\Seeders\MonetizationDefaultsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class GrowthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '777:HARDENING_BOT';

    private const WEBHOOK_SECRET = 'hardening_webhook_secret';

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

    public function test_f22_unlocked_order_heals_missing_boost_and_missing_referral_commission_idempotently(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $buyer = User::factory()->create(['available_balance' => 0]);
        $referrer = User::factory()->create();
        $this->bindCleanReferral($referrer, $buyer);
        $this->createVipSubscription($buyer, [
            'boost_percent' => 5,
            'monthly_cap_vnd' => 100_000,
            'ends_at' => now()->addDays(30),
        ]);

        // Case A: crash before boost + referral commission were written.
        $order = $this->createOrder($buyer, 'ORD-HEAL-A', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'boost_amount_vnd' => 5_000,
            'boost_source' => 'vip',
            'unlocked_at' => now(),
        ]);

        $hook = app(OrderMonetizationHookService::class);
        $hook->onOrderSynced($order, CashbackOrder::PAYOUT_UNLOCKED);

        $this->assertSame(5_000, $buyer->fresh()->available_balance);
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_order:{$order->id}",
            'status' => ReferralCommission::STATUS_HOLDING,
            'commission_vnd' => 5_000,
        ]);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)->count());

        $hook->onOrderSynced($order->fresh(), CashbackOrder::PAYOUT_UNLOCKED);
        $this->assertSame(5_000, $buyer->fresh()->available_balance);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)->count());
        $this->assertSame(1, ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->count());

        // Case B: boost already credited but referral commission missing (crash after boost, before referral).
        $order2 = $this->createOrder($buyer, 'ORD-HEAL-B', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'boost_amount_vnd' => 5_000,
            'boost_source' => 'vip',
            'unlocked_at' => now(),
        ]);
        app(WalletService::class)->creditPromoBonus($buyer, 5_000, $order2, 'Simulated boost credit');
        $buyer->refresh();
        WalletTransaction::query()->create([
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 70_000,
            'balance_before' => 0,
            'balance_after' => 70_000,
            'reference_type' => $order2->getMorphClass(),
            'reference_id' => $order2->id,
            'note' => 'Base unlock',
        ]);

        $hook->onOrderSynced($order2->fresh(), CashbackOrder::PAYOUT_UNLOCKED);

        $this->assertSame(1, ReferralCommission::query()->where('idempotency_key', "ref_order:{$order2->id}")->count());
        $this->assertSame(10_000, $buyer->fresh()->available_balance);
    }

    public function test_f29_vip_monthly_cap_is_shared_across_mid_month_upgrade(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $user = User::factory()->create(['available_balance' => 500_000]);
        $vipService = app(VipService::class);

        $monthlyPlan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $yearlyPlan = VipPlan::query()->where('slug', 'vip-nam')->firstOrFail();

        $this->createVipSubscription($user, [
            'vip_plan_id' => $monthlyPlan->id,
            'boost_percent' => 5,
            'monthly_cap_vnd' => 100_000,
            'boost_used' => 100_000,
            'boost_month_key' => now('Asia/Ho_Chi_Minh')->format('Y-m'),
            'ends_at' => now()->addDays(20),
            'idempotency_key' => 'vip-monthly-used-cap',
        ]);

        $upgraded = $vipService->purchaseWithWallet($user, $yearlyPlan, 'vip-upgrade-mid-month');
        $this->assertSame(10, (int) $upgraded->cashback_boost_percent_snapshot);
        $this->assertSame(500_000, (int) $upgraded->monthly_boost_cap_vnd_snapshot);

        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'max_order_bonus_vnd' => 1_000_000,
        ]);
        AppSetting::clearCache();

        // 5M net * 10% = 500k theoretical, but 100k was already used this month -> only 400k may be credited.
        $order = $this->createOrder($user, 'ORD-VIP-UPGRADE', [
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 50_000_000,
            'net_commission_vnd' => 5_000_000,
            'cashback_amount_vnd' => 3_500_000,
            'ordered_at' => now()->addMinutes(5),
        ]);

        $hook = app(OrderMonetizationHookService::class);
        $hook->onOrderSynced($order, CashbackOrder::PAYOUT_PENDING);

        $order->refresh();
        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->payout_status);
        $order->forceFill(['payout_status' => CashbackOrder::PAYOUT_UNLOCKED, 'unlocked_at' => now()->addMinutes(6)])->save();
        $hook->onOrderUnlocked($order->fresh());

        $order->refresh();
        $this->assertSame(400_000, (int) $order->boost_amount_vnd);
        $this->assertSame(500_000, (int) $vipService->monthlyBoostUsedVnd($user->id, now('Asia/Ho_Chi_Minh')->format('Y-m')));
    }

    public function test_f30_approving_flagged_referral_replays_unlocked_orders_and_activation_bonus(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $this->enableActivationBonus();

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

        $order = $this->createOrder($referee, 'ORD-FLAGGED-ORDER', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);

        app(ReferralService::class)->approveFlaggedReferral($referral, $admin, 'Đã xác minh');

        $referral->refresh();
        $this->assertSame(Referral::FRAUD_CLEAN, $referral->fraud_status);
        $this->assertSame(Referral::STATUS_QUALIFIED, $referral->status);
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_order:{$order->id}",
            'status' => ReferralCommission::STATUS_HOLDING,
            'commission_vnd' => 5_000,
        ]);
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_activation:{$referral->id}",
            'status' => ReferralCommission::STATUS_HOLDING,
            'commission_vnd' => 5_000,
        ]);
        $this->assertSame(3_000, $referee->fresh()->available_balance);
        $this->assertNotNull($referral->activation_bonus_paid_at);
    }

    public function test_f31_f75_boost_ticket_respects_budget_cap_and_min_commission(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $service = app(PromoFlashService::class);
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $promo = PromoCode::query()->create([
            'code' => 'TICKETBUDGET',
            'name' => 'Vé tăng có ngân sách',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 5,
            'max_discount_vnd' => 40_000,
            'budget_cap_vnd' => 50_000,
            'max_total_uses' => null,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        $first = $service->redeemPromoCode($user1, 'TICKETBUDGET', 'ticket-budget-1');
        $this->assertTrue($first['ok']);
        $this->assertSame(40_000, (int) $promo->fresh()->budget_spent_vnd);

        try {
            $service->redeemPromoCode($user2, 'TICKETBUDGET', 'ticket-budget-2');
            $this->fail('Expected ticket budget cap rejection');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('hết ngân sách', $exception->getMessage());
        }

        $minPromo = PromoCode::query()->create([
            'code' => 'MINCOMM',
            'name' => 'Yêu cầu hoa hồng tối thiểu',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 1_000,
            'min_commission_vnd' => 100_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        $this->assertSame(0, PromoRedemption::query()->where('promo_code_id', $minPromo->id)->count());

        try {
            $service->redeemPromoCode($user2, 'MINCOMM', 'min-comm-fail');
            $this->fail('Expected min_commission_vnd rejection');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('tối thiểu', $exception->getMessage());
        }

        $this->createOrder($user2, 'ORD-MIN-COMM', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);
        $ok = $service->redeemPromoCode($user2, 'MINCOMM', 'min-comm-ok');
        $this->assertTrue($ok['ok']);
    }

    public function test_f32_grant_trial_days_keeps_active_higher_vip_tier_benefits(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $user = User::factory()->create();
        $vipNam = VipPlan::query()->where('slug', 'vip-nam')->firstOrFail();
        $annualEnds = now()->addDays(300);

        $this->createVipSubscription($user, [
            'vip_plan_id' => $vipNam->id,
            'boost_percent' => 10,
            'monthly_cap_vnd' => 500_000,
            'ends_at' => $annualEnds,
            'idempotency_key' => 'vip-annual-active',
        ]);

        $trial = app(VipService::class)->grantTrialDays($user, 7, VipSubscription::METHOD_MISSION_REWARD, 'vip-trial-high-tier');

        $this->assertSame($vipNam->id, $trial->vip_plan_id);
        $this->assertSame(10, (int) $trial->cashback_boost_percent_snapshot);
        $this->assertSame(500_000, (int) $trial->monthly_boost_cap_vnd_snapshot);
        $this->assertTrue($trial->starts_at->equalTo($annualEnds));
        $this->assertTrue($trial->ends_at->equalTo($annualEnds->copy()->addDays(7)));
    }

    public function test_f33_rejecting_fraud_referral_reclaims_referee_welcome_bonus(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $this->enableActivationBonus();

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $referral = $this->bindCleanReferral($referrer, $referee);

        $order = $this->createOrder($referee, 'ORD-WELCOME-CLAIM', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);
        app(ReferralService::class)->onOrderUnlocked($order);
        $this->assertSame(3_000, $referee->fresh()->available_balance);

        app(ReferralService::class)->rejectFraudReferral($referral, $admin, 'Xác minh gian lận');

        $referral->refresh();
        $this->assertSame(Referral::STATUS_REJECTED_FRAUD, $referral->status);
        $this->assertNull($referral->activation_bonus_paid_at);
        $this->assertSame(0, $referee->fresh()->available_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referee->id,
            'type' => WalletTransaction::TYPE_PROMO_BONUS_REVERSE,
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'referral.rejected_fraud',
        ]);
    }

    public function test_f34_activation_bonus_is_repaid_after_clawback_requalification(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $this->enableActivationBonus();

        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $referral = $this->bindCleanReferral($referrer, $referee);
        $referralService = app(ReferralService::class);

        $order1 = $this->createOrder($referee, 'ORD-ACT-CLAW-1', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);
        $referralService->onOrderUnlocked($order1);
        $this->assertSame(3_000, $referee->fresh()->available_balance);
        $this->assertNotNull($referral->fresh()->activation_bonus_paid_at);

        $order1->forceFill(['payout_status' => CashbackOrder::PAYOUT_CLAWBACK, 'has_clawback' => true])->save();
        $referralService->onOrderClawedBack($order1);

        $referral->refresh();
        $this->assertSame(Referral::STATUS_REGISTERED, $referral->status);
        $this->assertNull($referral->activation_bonus_paid_at);
        $this->assertSame(0, $referee->fresh()->available_balance);
        $this->assertSame(ReferralCommission::STATUS_REVERSED, ReferralCommission::query()
            ->where('idempotency_key', "ref_activation:{$referral->id}")->value('status'));

        $order2 = $this->createOrder($referee, 'ORD-ACT-CLAW-2', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);
        $referralService->onOrderUnlocked($order2);

        $referral->refresh();
        $this->assertSame(Referral::STATUS_QUALIFIED, $referral->status);
        $this->assertNotNull($referral->activation_bonus_paid_at);
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_activation:{$referral->id}",
            'status' => ReferralCommission::STATUS_HOLDING,
            'commission_vnd' => 5_000,
        ]);
        $this->assertSame(3_000, $referee->fresh()->available_balance);
        $this->assertSame(10_000, $referrer->fresh()->pending_balance);
    }

    public function test_f35_f36_checkin_and_mission_claims_require_social_account_not_unverifiable_email(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'google_id' => null,
            'telegram_id' => null,
        ]);
        $user->forceFill([
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'EMAIL ONLY',
        ])->save();

        $service = app(CheckinMissionService::class);
        $this->assertFalse($service->isAccountEligible($user));

        try {
            $service->performCheckin($user->fresh(), 'web');
            $this->fail('Expected email-only account to be blocked from check-in');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('liên kết Google hoặc Telegram', $exception->getMessage());
        }

        $mission = Mission::query()->create([
            'key' => 'bank-mission-hardening',
            'title' => 'Thiết lập ngân hàng',
            'description' => 'Test',
            'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
            'target_count' => 1,
            'min_net_commission_vnd' => 0,
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 1_000,
            'period' => Mission::PERIOD_ONCE,
            'is_active' => true,
            'sort_order' => 99,
        ]);

        $items = collect($service->listMissionsWithProgress($user->fresh()))->keyBy(fn (array $item): string => (string) $item['mission']->key);
        $this->assertFalse((bool) $items['bank-mission-hardening']['can_claim']);

        try {
            $service->claimMission($user->fresh(), $mission);
            $this->fail('Expected email-only account to be blocked from mission claim');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('liên kết Google hoặc Telegram', $exception->getMessage());
        }
        $this->assertSame(0, MissionClaim::query()->where('user_id', $user->id)->count());

        $user->forceFill(['telegram_id' => 700011223])->save();
        $claim = $service->claimMission($user->fresh(), $mission);
        $this->assertSame(MissionClaim::STATUS_CLAIMED, $claim->status);
    }

    public function test_f74_monthly_order_mission_counts_distinct_shopee_orders_not_line_items(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $user = User::factory()->create(['telegram_id' => 700011224]);
        $mission = Mission::query()->create([
            'key' => 'distinct-orders-mission',
            'title' => 'Hai đơn Shopee',
            'description' => 'Test',
            'mission_type' => Mission::TYPE_MONTHLY_ORDERS,
            'target_count' => 2,
            'min_net_commission_vnd' => 0,
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 1_000,
            'period' => Mission::PERIOD_MONTHLY,
            'is_active' => true,
            'sort_order' => 99,
        ]);

        foreach ([1, 2, 3] as $itemId) {
            $this->createOrder($user, 'ORD-SAME-ORDER', [
                'item_id' => (string) $itemId,
                'unique_item_key' => "ORD-SAME-ORDER:{$itemId}:nomodel",
                'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
                'unlocked_at' => now(),
            ]);
        }

        $service = app(CheckinMissionService::class);
        $items = collect($service->listMissionsWithProgress($user))->keyBy(fn (array $item): string => (string) $item['mission']->key);
        $this->assertSame(1, $items['distinct-orders-mission']['current_count']);
        $this->assertFalse($items['distinct-orders-mission']['is_completed']);

        $this->createOrder($user, 'ORD-SECOND-ORDER', [
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_at' => now(),
        ]);
        $claim = $service->claimMission($user->fresh(), $mission);
        $this->assertSame(MissionClaim::STATUS_CLAIMED, $claim->status);
    }

    public function test_f37_telegram_signups_without_request_fingerprints_are_rate_limited_per_referrer(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $referrer = User::factory()->create();
        $service = app(ReferralService::class);

        $referrals = [];
        for ($i = 1; $i <= 4; $i++) {
            $referee = User::factory()->create();
            $referrals[$i] = $service->bindOnSignup($referee, $referrer->referral_code, null, 'telegram');
            $this->assertNotNull($referrals[$i]);
        }

        $this->assertSame(Referral::FRAUD_CLEAN, $referrals[1]->fraud_status);
        $this->assertSame(Referral::FRAUD_CLEAN, $referrals[2]->fraud_status);
        $this->assertSame(Referral::FRAUD_CLEAN, $referrals[3]->fraud_status);
        $this->assertSame(Referral::FRAUD_FLAGGED, $referrals[4]->fraud_status);
        $this->assertContains('source_velocity_exceeded', (array) $referrals[4]->risk_flags_json);
    }

    public function test_f38_net_commission_increase_on_unlocked_order_updates_boost_and_referral_commission(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $buyer = User::factory()->create();
        $referrer = User::factory()->create();
        $this->bindCleanReferral($referrer, $buyer);
        $this->createVipSubscription($buyer, [
            'boost_percent' => 5,
            'monthly_cap_vnd' => 500_000,
            'ends_at' => now()->addDays(30),
        ]);

        $order = $this->createOrder($buyer, 'ORD-UNLOCKED-INCREASE', [
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);

        $hook = app(OrderMonetizationHookService::class);
        $hook->onOrderSynced($order, CashbackOrder::PAYOUT_PENDING);
        $order->refresh();
        $this->assertSame(5_000, (int) $order->boost_amount_vnd);

        $order->forceFill([
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_amount_vnd' => 70_000,
            'unlocked_at' => now(),
        ])->save();
        $hook->onOrderUnlocked($order->fresh());

        $this->assertSame(5_000, $buyer->fresh()->available_balance);
        $this->assertSame(5_000, (int) ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->value('commission_vnd'));

        // Later report raises net commission from 100k to 200k on the already-unlocked order.
        $order->refresh()->forceFill([
            'net_commission_vnd' => 200_000,
            'cashback_amount_vnd' => 140_000,
        ])->save();

        $hook->onOrderSynced($order->fresh(), CashbackOrder::PAYOUT_UNLOCKED);
        $order->refresh();

        $this->assertSame(10_000, (int) $order->boost_amount_vnd);
        $this->assertSame(10_000, $buyer->fresh()->available_balance);
        $this->assertSame(10_000, (int) $referrer->fresh()->pending_balance);
        $commission = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->firstOrFail();
        $this->assertSame(10_000, (int) $commission->commission_vnd);
        $this->assertSame(200_000, (int) $commission->base_amount_vnd);
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commission->status);
        $this->assertSame(10_000, (int) $this->createVipSubscriptionQueryUsed($buyer));

        // Same increase when auto-unlock is off: order returns to READY but boost/commission deltas still apply once.
        $order3 = $this->createOrder($buyer, 'ORD-UNLOCKED-INCREASE-READY', [
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);
        $hook->onOrderSynced($order3, CashbackOrder::PAYOUT_PENDING);
        $order3->refresh()->forceFill([
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_amount_vnd' => 70_000,
            'unlocked_at' => now(),
        ])->save();
        $hook->onOrderUnlocked($order3->fresh());

        $order3->refresh()->forceFill([
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'net_commission_vnd' => 200_000,
            'cashback_amount_vnd' => 140_000,
        ])->save();
        $hook->onOrderSynced($order3->fresh(), CashbackOrder::PAYOUT_UNLOCKED);

        $order3->refresh();
        $this->assertSame(10_000, (int) $order3->boost_amount_vnd);
        $this->assertSame(20_000, $buyer->fresh()->available_balance);
        $this->assertSame(20_000, (int) $referrer->fresh()->pending_balance);
        $commission3 = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order3->id}")->firstOrFail();
        $this->assertSame(10_000, (int) $commission3->commission_vnd);
        $this->assertSame(200_000, (int) $commission3->base_amount_vnd);
        $this->assertSame(20_000, (int) $this->createVipSubscriptionQueryUsed($buyer));
    }

    public function test_f39_expired_vietqr_order_can_be_recovered_and_approved_with_promo_reapplied(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $admin = User::factory()->create(['is_admin' => true]);
        $buyer = User::factory()->create();
        $plan = VipPlan::query()->where('slug', 'vip-nam')->firstOrFail();
        $promo = PromoCode::query()->create([
            'code' => 'VIPRECOVER',
            'name' => 'Giảm VIP 10%',
            'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
            'reward_value' => 10,
            'max_total_uses' => 1,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        $vipService = app(VipService::class);
        $order = $vipService->createVietQrOrder($buyer, $plan, 'vietqr-recover-0001', 'VIPRECOVER');
        $this->assertSame(1, (int) $promo->fresh()->used_count);

        $this->travelTo('2026-12-11 12:00:00');
        $vipService->expireStaleSubscriptions();
        $order->refresh();
        $this->assertSame(VipSubscription::STATUS_EXPIRED, $order->status);
        $this->assertSame(0, (int) $promo->fresh()->used_count);

        $approved = $vipService->approveVietQrOrder($order, $admin, 'Đã nhận CK trễ');

        $this->assertSame(VipSubscription::STATUS_ACTIVE, $approved->status);
        $this->assertNotNull($approved->starts_at);
        $this->assertNotNull($approved->ends_at);
        $this->assertSame(1, (int) $promo->fresh()->used_count);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'vip.approved',
            'subject_id' => $approved->id,
        ]);
    }

    public function test_f40_f55_f56_vip_pending_card_survives_history_limit_and_uses_confirm_and_qr_fallback(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $user = User::factory()->create();
        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();

        $pending = app(VipService::class)->createVietQrOrder($user, $plan, 'vietqr-old-pending');

        for ($i = 1; $i <= 16; $i++) {
            VipSubscription::query()->create([
                'user_id' => $user->id,
                'vip_plan_id' => $plan->id,
                'idempotency_key' => "history-filler-{$i}",
                'payment_method' => VipSubscription::METHOD_ADMIN_GRANT,
                'status' => VipSubscription::STATUS_EXPIRED,
                'price_vnd' => 0,
                'discount_vnd' => 0,
                'paid_amount_vnd' => 0,
                'cashback_boost_percent_snapshot' => 5,
                'monthly_boost_cap_vnd_snapshot' => 100_000,
                'boost_used_this_month_vnd' => 0,
                'boost_month_key' => '2026-12',
                'starts_at' => now()->subDays(2),
                'ends_at' => now()->subDay(),
            ]);
        }

        $response = $this->actingAs($user)->get('/vip');
        $response->assertOk();
        $response->assertSee((string) $pending->transfer_code);
        $response->assertSee('Xác nhận hủy lệnh VietQR');
        $response->assertSee('growth-cancel-confirm', false);
        $response->assertSee('Hủy lệnh VietQR');

        $referralsResponse = $this->actingAs($user)->get('/moi-ban');
        $referralsResponse->assertOk();
        $referralsResponse->assertSee('Hạng cộng tác viên');
        $referralsResponse->assertSee('Hoa hồng đơn mua sắm');
        $referralsResponse->assertSee('365 ngày');
        $referralsResponse->assertSee('5%');
        $referralsResponse->assertSee('Đồng');
        $referralsResponse->assertSee('data-qr-fallback', false);
    }

    public function test_f91_vietqr_approval_uses_duration_snapshot_taken_at_order_creation(): void
    {
        $this->assertTrue(Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot'));

        $this->travelTo('2026-12-10 10:00:00');
        $admin = User::factory()->create(['is_admin' => true]);
        $buyer = User::factory()->create();
        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail(); // 30 days

        $vipService = app(VipService::class);
        $order = $vipService->createVietQrOrder($buyer, $plan, 'vietqr-duration-snapshot');
        $this->assertSame(30, (int) $order->fresh()->duration_days_snapshot);

        $plan->update(['duration_days' => 365]);
        $this->assertSame(365, (int) $plan->fresh()->duration_days);

        $approved = $vipService->approveVietQrOrder($order, $admin, 'Duyệt theo đúng gói đã mua');

        $this->assertSame(VipSubscription::STATUS_ACTIVE, $approved->status);
        $durationSeconds = $approved->ends_at->timestamp - $approved->starts_at->timestamp;
        $this->assertSame(30 * 86400, $durationSeconds);
    }

    public function test_f91_duration_days_migration_backfills_legacy_rows_without_snapshot(): void
    {
        $this->assertTrue(Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot'));

        $user = User::factory()->create();
        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail(); // 30 days

        $subscription = VipSubscription::query()->create([
            'user_id' => $user->id,
            'vip_plan_id' => $plan->id,
            'idempotency_key' => 'legacy-f91-migration',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_EXPIRED,
            'price_vnd' => 49_000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 49_000,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 100_000,
            'boost_used_this_month_vnd' => 0,
        ]);
        DB::table('vip_subscriptions')
            ->where('id', $subscription->id)
            ->update(['duration_days_snapshot' => null]);

        $migration = require database_path('migrations/2026_12_28_120100_add_duration_days_snapshot_to_vip_subscriptions.php');
        $migration->up();

        $this->assertSame(30, (int) DB::table('vip_subscriptions')->where('id', $subscription->id)->value('duration_days_snapshot'));
    }

    public function test_x2_telegram_bot_signup_records_terms_acceptance(): void
    {
        config([
            'app.url' => 'https://cashback.example.test',
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'HardeningBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 991001,
                'message' => [
                    'message_id' => 5,
                    'date' => now()->timestamp,
                    'chat' => ['id' => 700099001, 'type' => 'private'],
                    'from' => [
                        'id' => 700099001,
                        'is_bot' => false,
                        'first_name' => 'Bot',
                        'username' => 'hardening_user',
                    ],
                    'text' => '/start',
                ],
            ])
            ->assertOk();

        $user = User::query()->where('telegram_id', 700099001)->firstOrFail();
        $terms = LegalDocument::current('terms');
        $this->assertTrue((bool) $user->legal_registration_pending);
        $this->assertDatabaseMissing('legal_acceptances', [
            'user_id' => $user->id,
            'legal_document_id' => $terms->id,
        ]);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 991002,
                'callback_query' => [
                    'id' => 'cb-legal-1',
                    'from' => [
                        'id' => 700099001,
                        'is_bot' => false,
                        'first_name' => 'Bot',
                        'username' => 'hardening_user',
                    ],
                    'message' => [
                        'message_id' => 6,
                        'chat' => ['id' => 700099001, 'type' => 'private'],
                    ],
                    'data' => 'legal:accept',
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('legal_acceptances', [
            'user_id' => $user->id,
            'legal_document_id' => $terms->id,
        ]);
        $this->assertFalse((bool) $user->fresh()->legal_registration_pending);
    }

    public function test_guest_referral_landing_renders_without_member_tier_variables(): void
    {
        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => true]);
        AppSetting::clearCache();

        $this->get(route('referrals.index'))
            ->assertOk()
            ->assertSee('Mời bạn bè');
    }

    private function enableActivationBonus(): void
    {
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => true,
            'referral_referrer_fixed_bonus_vnd' => 5_000,
            'referral_referee_welcome_bonus_vnd' => 3_000,
        ]);
        AppSetting::clearCache();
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
        $plan = isset($overrides['vip_plan_id'])
            ? VipPlan::query()->findOrFail((int) $overrides['vip_plan_id'])
            : VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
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
        $itemId = (string) ($overrides['item_id'] ?? '1');

        return CashbackOrder::query()->create(array_merge([
            'unique_item_key' => "{$orderId}:{$itemId}:nomodel",
            'user_id' => $user->id,
            'order_id' => $orderId,
            'item_id' => $itemId,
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

    private function createVipSubscriptionQueryUsed(User $user): int
    {
        return app(VipService::class)->monthlyBoostUsedVnd((int) $user->id, now('Asia/Ho_Chi_Minh')->format('Y-m'));
    }
}

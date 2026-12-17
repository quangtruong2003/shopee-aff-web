<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\BudgetBucket;
use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\Mission;
use App\Models\MissionClaim;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Models\UserCheckin;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Services\CheckinMissionService;
use App\Services\PromoFlashService;
use App\Services\ShopeeReportImportService;
use App\Services\VipService;
use App\Services\VoucherSyncService;
use App\Services\WalletService;
use Database\Seeders\MonetizationDefaultsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class MonetizationVipPromoMissionsTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '555:MIS_BOT';

    private const WEBHOOK_SECRET = 'mis_webhook_secret';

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
            'withdrawal_fee_vnd' => 3_300,
        ]);
        $settings->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_wallet_conversion_enabled' => true,
            'vip_wallet_discount_percent' => 10,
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
            'checkin_streak_rewards' => [200, 300, 500, 500, 800, 1_000, 2_000],
            'checkin_day3_boost_percent' => 3,
            'checkin_day7_boost_percent' => 5,
            'share_cards_enabled' => true,
        ]);
        $settings->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 12,
            'max_order_bonus_vnd' => 100_000,
            'promo_daily_budget_vnd' => 1_000_000,
            'promo_monthly_budget_vnd' => 20_000_000,
            'margin_alert_buffer_percent' => 5,
        ]);
    }

    public function test_vip_pricing_page_renders_for_guests_and_members_and_quote_calculates_server_side_discounts(): void
    {
        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail();

        // Guest can view /vip pricing page
        $this->get('/vip')
            ->assertOk()
            ->assertSee('VIP Tháng')
            ->assertSee('VIP Quý')
            ->assertSee('VIP Năm');

        $member = User::factory()->create(['available_balance' => 120_000]);

        PromoCode::query()->create([
            'code' => 'VIP20OFF',
            'name' => 'Giảm 20% gói VIP',
            'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
            'reward_value' => 20,
            'max_discount_vnd' => 25_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        // Authenticated member views /vip
        $this->actingAs($member)->get('/vip')->assertOk()->assertSee('VIP Quý');

        // Wallet quote: price 99,000 -> 10% wallet discount = 9,900 + 20% promo on price = 19,800 -> total discount = 29,700 -> paid = 69,300
        $walletQuote = $this->actingAs($member)
            ->postJson('/vip/quote', [
                'vip_plan_id' => $vipQuy->id,
                'payment_method' => VipSubscription::METHOD_WALLET,
                'promo_code' => 'vip20off',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('can_afford_wallet', true)
            ->json('quote');

        $this->assertSame(99_000, $walletQuote['price_vnd']);
        $this->assertSame(9_900, $walletQuote['wallet_discount_vnd']);
        $this->assertSame(19_800, $walletQuote['promo_discount_vnd']);
        $this->assertSame(29_700, $walletQuote['discount_vnd']);
        $this->assertSame(69_300, $walletQuote['paid_amount_vnd']);

        // VietQR quote: price 99,000 -> 0 wallet discount -> 20% promo = 19,800 -> paid = 79,200
        $vietQrQuote = $this->actingAs($member)
            ->postJson('/vip/quote', [
                'vip_plan_id' => $vipQuy->id,
                'payment_method' => VipSubscription::METHOD_VIETQR,
                'promo_code' => 'VIP20OFF',
            ])
            ->assertOk()
            ->json('quote');

        $this->assertSame(0, $vietQrQuote['wallet_discount_vnd']);
        $this->assertSame(19_800, $vietQrQuote['promo_discount_vnd']);
        $this->assertSame(79_200, $vietQrQuote['paid_amount_vnd']);
    }

    public function test_wallet_to_vip_purchase_spends_atomically_replays_idempotently_stacks_dates_unlocks_perks_and_earns_zero_referral_commission(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail(); // 90 days, 99,000 VND, first_withdrawal_min_vnd=10,000, zero_withdrawal_fee=true

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $buyer = User::factory()->create([
            'telegram_id' => 6001001,
            'bank_code' => 'VCB',
            'bank_account_number' => '1122334455',
            'bank_account_name' => 'NGUYEN VIP BUYER',
        ]);
        $buyer->forceFill(['referred_by_user_id' => $referrer->id])->save();
        Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $buyer->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        // Seed 200,000 VND available balance via ledger
        app(WalletService::class)->adjustBalance($buyer, WalletTransaction::BUCKET_AVAILABLE, 200_000, 'Initial credit', $admin);

        // Before VIP: first withdrawal min is 50,000 and fee is 3,300
        $beforeElig = app(WalletService::class)->getWithdrawalEligibility($buyer->fresh());
        $this->assertSame(50_000, $beforeElig['min_amount_vnd']);
        $this->assertSame(3_300, $beforeElig['fee_vnd']);

        // 1) First wallet-to-VIP purchase: 99,000 - 10% (9,900) = 89,100 VND
        $idemKey1 = 'vip-wallet-purchase-one';
        $this->actingAs($buyer)
            ->post('/vip/mua-vi', [
                'vip_plan_id' => $vipQuy->id,
                'idempotency_key' => $idemKey1,
            ])
            ->assertRedirect(route('vip.index'))
            ->assertSessionHas('success');

        $sub1 = VipSubscription::query()->where('idempotency_key', $idemKey1)->firstOrFail();
        $this->assertSame(VipSubscription::STATUS_ACTIVE, $sub1->status);
        $this->assertSame(89_100, $sub1->paid_amount_vnd);
        $this->assertSame(110_900, $buyer->fresh()->available_balance);
        $this->assertSame('2027-03-01 08:00:00', $sub1->ends_at->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_WALLET_CREDIT_SPEND,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -89_100,
            'reference_id' => $sub1->id,
        ]);

        // 2) Exact idempotency replay -> NO double charge, NO second subscription
        $this->actingAs($buyer)
            ->post('/vip/mua-vi', [
                'vip_plan_id' => $vipQuy->id,
                'idempotency_key' => $idemKey1,
            ])
            ->assertRedirect(route('vip.index'));

        $this->assertSame(1, VipSubscription::query()->where('user_id', $buyer->id)->count());
        $this->assertSame(110_900, $buyer->fresh()->available_balance);

        // 3) Second distinct wallet purchase stacks another 90 days onto sub1->ends_at!
        $idemKey2 = 'vip-wallet-purchase-two';
        $this->actingAs($buyer)
            ->post('/vip/mua-vi', [
                'vip_plan_id' => $vipQuy->id,
                'idempotency_key' => $idemKey2,
            ])
            ->assertRedirect(route('vip.index'));

        $sub2 = VipSubscription::query()->where('idempotency_key', $idemKey2)->firstOrFail();
        $this->assertSame('2027-03-01 08:00:00', $sub2->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-05-30 08:00:00', $sub2->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame(21_800, $buyer->fresh()->available_balance);

        // 4) VIP withdrawal perks active: first_withdrawal_min_vnd = 10,000 & fee = 0đ
        $afterElig = app(WalletService::class)->getWithdrawalEligibility($buyer->fresh());
        $this->assertSame(10_000, $afterElig['min_amount_vnd']);
        $this->assertSame(0, $afterElig['fee_vnd']);
        $this->assertTrue($afterElig['can_withdraw']);

        // 5) Wallet-to-VIP strictly earns 0% referral commission!
        $this->assertSame(0, ReferralCommission::query()->where('referrer_id', $referrer->id)->count());
        $this->assertSame(0, $referrer->fresh()->pending_balance);
        $this->assertSame(0, $referrer->fresh()->available_balance);
    }

    public function test_vietqr_vip_flow_reject_releases_promo_and_approve_once_only_activates_vip_with_cash_referral_commission_and_audit(): void
    {
        $this->travelTo('2026-12-02 10:00:00');
        $vipNam = VipPlan::query()->where('slug', 'vip-nam')->firstOrFail(); // 299,000 VND, 365 days

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $buyer = User::factory()->create();
        $buyer->forceFill(['referred_by_user_id' => $referrer->id])->save();
        Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $buyer->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        $promo = PromoCode::query()->create([
            'code' => 'VIETQR10',
            'name' => 'Giảm 10% VIP VietQR',
            'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
            'reward_value' => 10,
            'max_total_uses' => 1,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        // 1) Create pending VietQR order reserving the 1-use promo code (299,000 - 29,900 = 269,100 VND)
        $this->actingAs($buyer)
            ->post('/vip/tao-vietqr', [
                'vip_plan_id' => $vipNam->id,
                'idempotency_key' => 'vietqr-order-key-0001',
                'promo_code' => 'VIETQR10',
            ])
            ->assertRedirect();

        $pendingOrder = VipSubscription::query()->where('idempotency_key', 'vietqr-order-key-0001')->firstOrFail();
        $this->assertSame(VipSubscription::STATUS_PENDING_PAYMENT, $pendingOrder->status);
        $this->assertSame(269_100, $pendingOrder->paid_amount_vnd);
        $this->assertStringStartsWith('VIP', (string) $pendingOrder->transfer_code);
        $this->assertSame(1, $promo->fresh()->used_count);

        // 2) Admin rejects order -> promo code is released back to used_count=0 & redemption reversed + audit log written
        $vipService = app(VipService::class);
        $rejected = $vipService->rejectVietQrOrder($pendingOrder, $admin, 'Chưa nhận được chuyển khoản');

        $this->assertSame(VipSubscription::STATUS_REJECTED, $rejected->status);
        $this->assertSame(0, $promo->fresh()->used_count);
        $this->assertDatabaseHas('promo_redemptions', [
            'promo_code_id' => $promo->id,
            'user_id' => $buyer->id,
            'status' => PromoRedemption::STATUS_REVERSED,
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'vip.rejected',
            'subject_id' => $pendingOrder->id,
        ]);

        // 3) Buyer re-creates VietQR order reusing the released promo code, then admin approves ONCE-ONLY
        $order2 = $vipService->createVietQrOrder($buyer, $vipNam, 'vietqr-order-key-0002', 'VIETQR10');
        $this->assertSame(269_100, $order2->paid_amount_vnd);
        $this->assertSame(1, $promo->fresh()->used_count);

        $approved = $vipService->approveVietQrOrder($order2, $admin, 'Đã khớp sao kê VCB');
        $this->assertSame(VipSubscription::STATUS_ACTIVE, $approved->status);
        $this->assertTrue($buyer->fresh()->hasActiveVip());

        // Second approval MUST fail (once-only guard)
        try {
            $vipService->approveVietQrOrder($order2, $admin, 'Duplicate click');
            $this->fail('Expected DomainException on duplicate VietQR VIP approval');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('đã được xử lý', $exception->getMessage());
        }

        // Cash VietQR VIP triggers referral commission (Bronze vip_rate = 10% of 269,100 = 26,910 VND holding)
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_vip:{$approved->id}",
            'referrer_id' => $referrer->id,
            'source_type' => ReferralCommission::SOURCE_VIP_CASH,
            'rate_percent' => 10,
            'commission_vnd' => 26_910,
            'status' => ReferralCommission::STATUS_HOLDING,
        ]);
        $this->assertSame(26_910, $referrer->fresh()->pending_balance);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'vip.approved')->where('subject_id', $approved->id)->count());
    }

    public function test_promo_codes_cover_all_three_reward_types_caps_budgets_first_order_only_and_vip_only(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $promoService = app(PromoFlashService::class);
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        // 1) cashback_boost_ticket + per-user cap (1) + global cap (1)
        PromoCode::query()->create([
            'code' => 'TICKET5',
            'name' => 'Vé +5% hoàn tiền',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 5,
            'max_discount_vnd' => 40_000,
            'ticket_ttl_hours' => 48,
            'max_total_uses' => 1,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($user1)
            ->post('/ma-khuyen-mai/ap-dung', ['code' => 'ticket5', 'idempotency_key' => 'promo-ticket-0001'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('user_boost_tickets', [
            'user_id' => $user1->id,
            'source' => UserBoostTicket::SOURCE_PROMO_CODE,
            'boost_percent' => 5,
            'max_bonus_vnd' => 40_000,
            'status' => UserBoostTicket::STATUS_ACTIVE,
        ]);

        // Second user hits global max_total_uses=1 cap
        try {
            $promoService->redeemPromoCode($user2, 'TICKET5', 'promo-ticket-0002');
            $this->fail('Expected global usage cap error');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('hết lượt', $exception->getMessage());
        }

        // Per-user usage cap (max_total_uses=10, max_uses_per_user=1): user1 blocked on 2nd distinct key
        PromoCode::query()->create([
            'code' => 'PERUSER1',
            'name' => 'Tối đa 1 lượt / người',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 4,
            'max_total_uses' => 10,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        $this->assertTrue($promoService->redeemPromoCode($user1, 'PERUSER1', 'promo-peruser-1')['ok']);
        try {
            $promoService->redeemPromoCode($user1, 'PERUSER1', 'promo-peruser-2');
            $this->fail('Expected per-user usage cap rejection');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('giới hạn lượt sử dụng', $exception->getMessage());
        }

        // 2) fixed_wallet_bonus respects promo budget_cap_vnd AND global daily budget
        PromoCode::query()->create([
            'code' => 'CASH10K',
            'name' => 'Thưởng 10k ví',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 10_000,
            'budget_cap_vnd' => 15_000,
            'max_uses_per_user' => 2,
            'is_active' => true,
        ]);

        $resCash = $promoService->redeemPromoCode($user1, 'CASH10K', 'promo-cash-0001');
        $this->assertTrue($resCash['ok']);
        $this->assertSame(10_000, $user1->fresh()->available_balance);

        // Second claim exceeds promo budget_cap_vnd (10,000 + 10,000 > 15,000)
        try {
            $promoService->redeemPromoCode($user2, 'CASH10K', 'promo-cash-0002');
            $this->fail('Expected promo budget_cap_vnd rejection');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('hết ngân sách', $exception->getMessage());
        }

        // Global daily budget cap test
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 12_000, // 10,000 already spent today => only 2,000 left!
        ]);
        PromoCode::query()->create([
            'code' => 'CASH5K',
            'name' => 'Thưởng 5k',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 5_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        try {
            $promoService->redeemPromoCode($user2, 'CASH5K', 'promo-cash-global-cap');
            $this->fail('Expected global daily budget exhaustion');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('hạn mức', $exception->getMessage());
        }

        // 3) vip_discount_percent returns non-consuming preview directing to /vip
        PromoCode::query()->create([
            'code' => 'VIPPREVIEW',
            'name' => 'Giảm 15% VIP',
            'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
            'reward_value' => 15,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        $preview = $promoService->redeemPromoCode($user1, 'VIPPREVIEW', 'promo-vip-preview');
        $this->assertTrue($preview['ok']);
        $this->assertFalse($preview['consumed']);
        $this->assertStringContainsString('/vip', $preview['message']);
        $this->assertSame(0, PromoCode::query()->where('code', 'VIPPREVIEW')->value('used_count'));

        // 4) first_order_only blocks user with an unlocked order
        PromoCode::query()->create([
            'code' => 'NEWBIE5',
            'name' => 'Chỉ đơn đầu',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 5,
            'first_order_only' => true,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        CashbackOrder::query()->create([
            'unique_item_key' => 'ORD-UNLOCKED-EXIST:1:nomodel',
            'user_id' => $user1->id,
            'order_id' => 'ORD-UNLOCKED-EXIST',
            'item_id' => '1',
            'item_name' => 'Old Order',
            'shopee_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 100_000,
            'net_commission_vnd' => 10_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7_000,
            'unlocked_amount_vnd' => 7_000,
        ]);

        try {
            $promoService->redeemPromoCode($user1, 'NEWBIE5', 'promo-newbie-block');
            $this->fail('Expected first_order_only rejection');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('chưa có đơn hoàn tiền thành công', $exception->getMessage());
        }

        // 5) vip_only blocks non-VIP, succeeds after VIP trial granted
        PromoCode::query()->create([
            'code' => 'VIPONLY7',
            'name' => 'Riêng VIP',
            'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
            'reward_value' => 7,
            'vip_only' => true,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);

        try {
            $promoService->redeemPromoCode($user2, 'VIPONLY7', 'promo-viponly-fail');
            $this->fail('Expected vip_only rejection for non-VIP');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('VIP', $exception->getMessage());
        }

        app(VipService::class)->grantTrialDays($user2, 7, VipSubscription::METHOD_ADMIN_GRANT, 'grant-vip-for-promo');
        $vipOnlyOk = $promoService->redeemPromoCode($user2, 'VIPONLY7', 'promo-viponly-ok');
        $this->assertTrue($vipOnlyOk['ok']);
        $this->assertSame(7, $vipOnlyOk['reward_value']);
    }

    public function test_extreme_stack_margin_guardrail_waterfall_proves_platform_net_profit_never_drops_below_15_percent(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-04 11:00:00');

        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);
        $settings->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 12,
            'max_order_bonus_vnd' => 100_000,
        ]);
        $settings->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => false,
            'referral_tier_config' => [
                'bronze' => ['min_referees' => 0, 'min_comm_vnd' => 0, 'order_rate' => 5, 'vip_rate' => 10],
                'silver' => ['min_referees' => 3, 'min_comm_vnd' => 500_000, 'order_rate' => 7, 'vip_rate' => 12],
                'gold' => ['min_referees' => 10, 'min_comm_vnd' => 2_000_000, 'order_rate' => 10, 'vip_rate' => 15],
                'diamond' => ['min_referees' => 25, 'min_comm_vnd' => 8_000_000, 'order_rate' => 12, 'vip_rate' => 18],
            ],
        ]);

        $admin = User::factory()->create(['is_admin' => true]);

        // Diamond referrer (12%)
        $diamondReferrer = User::factory()->create();
        $diamondReferrer->forceFill(['referral_tier' => ReferralCommission::TIER_DIAMOND])->save();

        // Buyer with VIP Quý (+8%), Flash Campaign (+5%), and Boost Ticket (+5%) -> requested 70% + 18% + 12% = 100%!
        $buyer = User::factory()->create();
        $buyer->forceFill(['referred_by_user_id' => $diamondReferrer->id])->save();
        Referral::query()->create([
            'referrer_id' => $diamondReferrer->id,
            'referred_user_id' => $buyer->id,
            'referral_code_used' => $diamondReferrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail(); // +8%
        $vipSub = VipSubscription::query()->create([
            'user_id' => $buyer->id,
            'vip_plan_id' => $vipQuy->id,
            'idempotency_key' => 'guardrail-vip-sub-1',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 99_000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 99_000,
            'cashback_boost_percent_snapshot' => 8,
            'monthly_boost_cap_vnd_snapshot' => 250_000,
            'boost_used_this_month_vnd' => 0,
            'boost_month_key' => '2026-12',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(89),
        ]);

        $flash = FlashCampaign::query()->create([
            'title' => 'Flash 12.12 +5%',
            'slug' => 'flash-12-12-stack',
            'boost_percent' => 5,
            'max_bonus_per_order_vnd' => 50_000,
            'min_order_amount_vnd' => 100_000,
            'max_claims' => 100,
            'budget_cap_vnd' => 500_000,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
            'is_active' => true,
        ]);

        $ticket = UserBoostTicket::query()->create([
            'user_id' => $buyer->id,
            'source' => UserBoostTicket::SOURCE_PROMO_CODE,
            'boost_percent' => 5,
            'max_bonus_vnd' => 50_000,
            'status' => UserBoostTicket::STATUS_ACTIVE,
            'expires_at' => now()->addHours(24),
        ]);

        // Net commission = 100,003 VND (non-divisible to verify integer floor safety!)
        // Platform cap = intdiv(100_003 * 85, 100) = 85,002 VND
        // Base cashback = floor(100_003 * 70 / 100) = 70,002 VND
        // Remaining after base = 15,000 VND
        // Buyer boost requested = 8% + 5% + 5% = 18%, clamped by max_buyer_boost_percent = 12% => intdiv(100_003 * 12, 100) = 12,000 VND
        //   VIP gets intdiv(100_003 * 8, 100) = 8,000 VND, Flash gets remaining 4,000 VND (clamped from 5,000), Ticket gets 0 VND (not consumed!)
        // Remaining for Diamond Referrer (12% raw = 12,000) = 15,000 - 12,000 = 3,000 VND!
        // Total payout = 70,002 + 12,000 + 3,000 = 85,002 <= 85,002!
        // Platform net profit = 100,003 - 85,002 = 15,001 VND (15.0005% >= 15%)!
        $netComm = 100_003;
        app(ShopeeReportImportService::class)->commitParsed([
            'filename' => 'extreme_stack.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => [[
                'line_number' => 2,
                'order_id' => 'ORD-GUARDRAIL-STACK',
                'item_id' => '9999',
                'model_id' => '',
                'unique_item_key' => 'ORD-GUARDRAIL-STACK:9999:nomodel',
                'item_name' => 'Máy lọc không khí',
                'shopee_status' => 'Hoàn thành',
                'item_status' => 'Hoàn thành',
                'order_amount_vnd' => 1_500_000,
                'net_commission_float' => (float) $netComm,
                'net_commission_vnd' => $netComm,
                'sub1' => $buyer->attribution_code,
                'sub2' => 'cb',
                'sub3' => 'web',
                'sub4' => '',
                'sub5' => '',
                'ordered_at' => now()->format('Y-m-d H:i:s'),
                'raw_row' => ['order_id' => 'ORD-GUARDRAIL-STACK'],
            ]],
        ], $admin);

        $order = CashbackOrder::query()->where('order_id', 'ORD-GUARDRAIL-STACK')->firstOrFail();
        $refComm = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->firstOrFail();

        $platformCap = intdiv($netComm * 85, 100);
        $totalPayout = $order->cashback_amount_vnd + $order->boost_amount_vnd + $refComm->commission_vnd;
        $platformNetProfit = $netComm - $totalPayout;

        $this->assertSame(70_002, $order->cashback_amount_vnd);
        $this->assertSame(12_000, $order->boost_amount_vnd);
        $this->assertSame(3_000, $refComm->commission_vnd);
        $this->assertSame(12_000, $refComm->raw_commission_vnd);
        $this->assertTrue($order->margin_guardrail_applied);
        $this->assertTrue($refComm->margin_guardrail_applied);

        $this->assertLessThanOrEqual($platformCap, $totalPayout);
        $this->assertSame(15_001, $platformNetProfit);
        $this->assertGreaterThanOrEqual(15.0, ($platformNetProfit * 100) / $netComm);

        // Verify exact buyer wallet received base + boost = 82,002 VND
        $this->assertSame(82_002, $buyer->fresh()->available_balance);
        $this->assertSame(8_000, $vipSub->fresh()->boost_used_this_month_vnd);
        $this->assertSame(1, $flash->fresh()->claimed_count);
        $this->assertSame(4_000, $flash->fresh()->budget_spent_vnd);
        // Ticket received 0đ due to guardrail clamp before ticket tier, so it stays active/unconsumed!
        $this->assertSame(UserBoostTicket::STATUS_ACTIVE, $ticket->fresh()->status);
    }

    public function test_voucher_hub_wraps_outbound_shopee_voucher_link_through_affiliate_url_with_voucher_hub_sub2(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => 'voucher_token', 'vouchers.accesstrade_merchant' => 'shopee-vn', 'vouchers.addlivetag_enabled' => false]);

        AffiliateAccount::query()->create([
            'name' => 'Primary Affiliate',
            'affiliate_id' => '17399988877',
            'default_sub2' => 'cb',
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            VoucherSyncService::AT_URL.'/coupon*' => function (HttpClientRequest $request) {
                if (str_contains($request->url(), 'is_next_day_coupon=true')) {
                    return Http::response(['data' => []]);
                }

                return Http::response([
                    'data' => [[
                        'id' => 'nocode-1',
                        'name' => 'Freeship tự động không cần mã',
                        'domain' => 'shopee.vn',
                        'start_time' => now()->subHour()->toIso8601String(),
                        'end_time' => now()->addHours(6)->toIso8601String(),
                        'coupons' => [['coupon_code' => '', 'discount_value' => 15_000]],
                    ]],
                ]);
            },
        ]);

        $this->artisan('vouchers:sync')->assertSuccessful();

        $member = User::factory()->create();

        $response = $this->actingAs($member)->get('/ma-giam-gia-shopee');
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('https://s.shopee.vn/an_redir?', $html);
        $this->assertStringContainsString('affiliate_id=17399988877', $html);
        $this->assertStringContainsString('voucher_hub', $html);
        $this->assertStringContainsString($member->attribution_code, $html);
    }

    public function test_seven_day_checkin_streak_web_and_telegram_awards_day3_day7_tickets_blocks_unverified_duplicates_and_falls_back_on_budget_exhaustion(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200),
        ]);

        config([
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'ShopeeGrowthBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        AppSetting::clearCache();

        // 1) Unverified email-only account (no email_verified_at, google_id, telegram_id) is blocked
        $unverified = User::factory()->unverified()->create([
            'google_id' => null,
            'telegram_id' => null,
        ]);

        $this->actingAs($unverified)
            ->post('/nhiem-vu/diem-danh')
            ->assertRedirect(route('growth.index'))
            ->assertSessionHas('error');

        $this->assertSame(0, UserCheckin::query()->where('user_id', $unverified->id)->count());

        // 2) Verified Telegram-linked user completes a 7-day streak mixing web & Telegram /diemdanh
        $member = User::factory()->create([
            'email_verified_at' => now(),
            'telegram_id' => 881001,
            'telegram_username' => 'streak_member',
        ]);

        $startDate = '2026-12-01 09:00:00';
        $expectedRewards = [200, 300, 500, 500, 800, 1_000, 2_000];
        $cumulativeExpected = 0;

        for ($day = 1; $day <= 7; $day++) {
            $this->travelTo(now()->parse($startDate)->addDays($day - 1));

            if ($day === 3 || $day === 7) {
                // Trigger via Telegram webhook /diemdanh on milestone days 3 & 7
                $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
                    ->postJson('/api/telegram/webhook', [
                        'update_id' => 5000 + $day,
                        'message' => [
                            'message_id' => $day,
                            'date' => now()->timestamp,
                            'chat' => ['id' => 881001, 'type' => 'private'],
                            'from' => [
                                'id' => 881001,
                                'is_bot' => false,
                                'first_name' => 'Streak',
                                'username' => 'streak_member',
                            ],
                            'text' => '/diemdanh',
                        ],
                    ])
                    ->assertOk();
            } else {
                $this->actingAs($member)
                    ->post('/nhiem-vu/diem-danh')
                    ->assertRedirect(route('growth.index'))
                    ->assertSessionHas('success');
            }

            $cumulativeExpected += $expectedRewards[$day - 1];
            $this->assertSame($cumulativeExpected, $member->fresh()->available_balance);
        }

        // Duplicate same-day check-in (Day 7 again) is blocked on web!
        $this->actingAs($member)
            ->post('/nhiem-vu/diem-danh')
            ->assertRedirect(route('growth.index'))
            ->assertSessionHas('error');

        $this->assertSame(7, UserCheckin::query()->where('user_id', $member->id)->count());
        $this->assertSame(5_300, $member->fresh()->available_balance);

        // Day 3 (+3%) and Day 7 (+5%) milestone boost tickets were awarded!
        $this->assertDatabaseHas('user_boost_tickets', [
            'user_id' => $member->id,
            'source' => UserBoostTicket::SOURCE_CHECKIN,
            'boost_percent' => 3,
        ]);
        $this->assertDatabaseHas('user_boost_tickets', [
            'user_id' => $member->id,
            'source' => UserBoostTicket::SOURCE_CHECKIN,
            'boost_percent' => 5,
        ]);

        // 3) Daily budget exhaustion falls back gracefully to +3% boost ticket at 0đ cash cost!
        $this->travelTo('2026-12-08 09:00:00');
        AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
            'missions_daily_budget_vnd' => 100, // Less than Day 1 reward (200đ)!
        ]);

        $fallbackUser = User::factory()->create(['email_verified_at' => now()]);
        $result = app(CheckinMissionService::class)->performCheckin($fallbackUser, 'web');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['budget_fallback_used']);
        $this->assertSame(0, $result['reward_vnd']);
        $this->assertTrue($result['boost_ticket_awarded']);
        $this->assertSame(0, $fallbackUser->fresh()->available_balance);

        $this->assertDatabaseHas('user_boost_tickets', [
            'user_id' => $fallbackUser->id,
            'source' => UserBoostTicket::SOURCE_CHECKIN,
            'boost_percent' => 3,
            'status' => UserBoostTicket::STATUS_ACTIVE,
        ]);

        // Budget bucket spent_vnd remained 0 (cap never breached!)
        $spentToday = (int) (BudgetBucket::query()
            ->where('bucket_key', BudgetBucket::BUCKET_MISSIONS_DAILY)
            ->where('period_key', '2026-12-08')
            ->value('spent_vnd') ?? 0);
        $this->assertSame(0, $spentToday);
    }

    public function test_all_five_mission_types_can_be_completed_and_claimed_once_and_telegram_moi_replies_with_referral_links(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200),
        ]);

        config([
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'ShopeeCashBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        AppSetting::clearCache();

        $this->travelTo('2026-12-10 14:00:00');

        // Seed the 5th mission type (profile_bank_setup) alongside the 4 defaults
        $bankMission = Mission::query()->create([
            'key' => 'profile-bank-setup',
            'title' => 'Thiết lập tài khoản ngân hàng',
            'description' => 'Cập nhật tài khoản ngân hàng để nhận 2.000đ.',
            'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
            'target_count' => 1,
            'min_net_commission_vnd' => 0,
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 2_000,
            'boost_ticket_ttl_hours' => 24,
            'period' => Mission::PERIOD_ONCE,
            'is_active' => true,
            'sort_order' => 5,
        ]);

        $linkTelegramMission = Mission::query()->where('key', 'link-telegram')->firstOrFail();
        $firstOrderMission = Mission::query()->where('key', 'first-unlocked-order')->firstOrFail();
        $firstReferralMission = Mission::query()->where('key', 'first-qualified-referral')->firstOrFail();
        $monthlyMission = Mission::query()->where('key', 'monthly-power-shopper')->firstOrFail();

        $member = User::factory()->create([
            'telegram_id' => 882001,
            'telegram_username' => 'mission_hero',
            'bank_code' => 'VCB',
            'bank_account_number' => '0987654321',
            'bank_account_name' => 'NGUYEN HERO',
        ]);

        // 1) Before completing orders/referrals, incomplete mission cannot be claimed
        try {
            app(CheckinMissionService::class)->claimMission($member, $firstOrderMission);
            $this->fail('Expected RuntimeException for incomplete mission');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('chưa hoàn thành', $exception->getMessage());
        }

        // Complete prerequisites for all 5 mission types:
        // - link_telegram (already telegram_id set)
        // - profile_bank_setup (already bank info set)
        // - first_unlocked_order + monthly_orders (3 unlocked orders totaling 180,000 net comm in Dec 2026)
        for ($i = 1; $i <= 3; $i++) {
            CashbackOrder::query()->create([
                'unique_item_key' => "ORD-MISS-{$i}:{$i}:nomodel",
                'user_id' => $member->id,
                'order_id' => "ORD-MISS-{$i}",
                'item_id' => (string) $i,
                'item_name' => "Order {$i}",
                'shopee_status' => 'Hoàn thành',
                'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
                'has_clawback' => false,
                'order_amount_vnd' => 500_000,
                'net_commission_vnd' => 60_000,
                'cashback_rate_percent' => 70,
                'cashback_amount_vnd' => 42_000,
                'unlocked_amount_vnd' => 42_000,
                'ordered_at' => now()->subDays($i),
                'unlocked_at' => now()->subHours($i),
            ]);
        }

        // - first_qualified_referral
        $referee = User::factory()->create();
        Referral::query()->create([
            'referrer_id' => $member->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $member->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'qualified_at' => now(),
        ]);

        // Claim all 5 missions via HTTP route POST /nhiem-vu/{mission}/nhan
        foreach ([$linkTelegramMission, $firstOrderMission, $firstReferralMission, $monthlyMission, $bankMission] as $mission) {
            $this->actingAs($member)
                ->post("/nhiem-vu/{$mission->id}/nhan")
                ->assertRedirect(route('growth.index'))
                ->assertSessionHas('success');
        }

        $this->assertSame(5, MissionClaim::query()->where('user_id', $member->id)->count());

        // Wallet bonuses: 3,000 (first_unlocked_order) + 10,000 (monthly) + 2,000 (bank) = 15,000 VND
        $this->assertSame(15_000, $member->fresh()->available_balance);
        // Boost ticket: +5% from link_telegram
        $this->assertDatabaseHas('user_boost_tickets', [
            'user_id' => $member->id,
            'source' => UserBoostTicket::SOURCE_MISSION,
            'boost_percent' => 5,
        ]);
        // VIP trial: 7 days from first_qualified_referral
        $this->assertTrue($member->fresh()->hasActiveVip());
        $this->assertDatabaseHas('vip_subscriptions', [
            'user_id' => $member->id,
            'payment_method' => VipSubscription::METHOD_MISSION_REWARD,
            'status' => VipSubscription::STATUS_ACTIVE,
        ]);

        // Duplicate claim on already-claimed mission is rejected
        $this->actingAs($member)
            ->post("/nhiem-vu/{$firstOrderMission->id}/nhan")
            ->assertRedirect(route('growth.index'))
            ->assertSessionHas('error');

        // Telegram /moi returns referral code, /r/{code} short link, and t.me deep-link
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 6001,
                'message' => [
                    'message_id' => 20,
                    'date' => now()->timestamp,
                    'chat' => ['id' => 882001, 'type' => 'private'],
                    'from' => [
                        'id' => 882001,
                        'is_bot' => false,
                        'first_name' => 'Mission',
                        'username' => 'mission_hero',
                    ],
                    'text' => '/moi',
                ],
            ])
            ->assertOk();

        Http::assertSent(function (HttpClientRequest $request) use ($member): bool {
            if (! str_contains($request->url(), '/sendMessage')) {
                return false;
            }
            $text = (string) ($request['text'] ?? '');

            return str_contains($text, $member->referral_code)
                && str_contains($text, '/r/'.$member->referral_code)
                && str_contains($text, 'https://t.me/ShopeeCashBot?start=ref_'.$member->referral_code);
        });
    }

    public function test_multi_order_unlock_reclamps_against_live_vip_monthly_cap_and_flash_slots_and_budget(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-06 10:00:00');

        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);
        $settings->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 15,
            'max_order_bonus_vnd' => 100_000,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $buyer = User::factory()->create();

        // VIP monthly cap = 10,000 VND (+8% boost => 8,000 VND per 100k order)
        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail();
        $vipSub = VipSubscription::query()->create([
            'user_id' => $buyer->id,
            'vip_plan_id' => $vipQuy->id,
            'idempotency_key' => 'multi-order-vip-cap-sub',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 99_000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 99_000,
            'cashback_boost_percent_snapshot' => 8,
            'monthly_boost_cap_vnd_snapshot' => 10_000,
            'boost_used_this_month_vnd' => 0,
            'boost_month_key' => '2026-12',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(89),
        ]);

        // Flash campaign: max_claims = 1, budget_cap_vnd = 5,000 VND (+5% boost => 5,000 VND per 100k order)
        $flash = FlashCampaign::query()->create([
            'title' => 'Flash Cap 1 Slot',
            'slug' => 'flash-cap-1-slot',
            'boost_percent' => 5,
            'max_bonus_per_order_vnd' => 5_000,
            'min_order_amount_vnd' => 100_000,
            'max_claims' => 1,
            'budget_cap_vnd' => 5_000,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(6),
            'is_active' => true,
        ]);

        // Import 3 ready orders BEFORE any are unlocked -> all 3 snapshot against the unconsumed cap!
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $rows[] = [
                'line_number' => $i + 1,
                'order_id' => "ORD-CAP-{$i}",
                'item_id' => (string) (8000 + $i),
                'model_id' => '',
                'unique_item_key' => "ORD-CAP-{$i}:".(8000 + $i).':nomodel',
                'item_name' => "Cap Item {$i}",
                'shopee_status' => 'Hoàn thành',
                'item_status' => 'Hoàn thành',
                'order_amount_vnd' => 1_000_000,
                'net_commission_float' => 100_000.0,
                'net_commission_vnd' => 100_000,
                'sub1' => $buyer->attribution_code,
                'sub2' => 'cb',
                'sub3' => 'web',
                'sub4' => '',
                'sub5' => '',
                'ordered_at' => now()->format('Y-m-d H:i:s'),
                'raw_row' => ['order_id' => "ORD-CAP-{$i}"],
            ];
        }

        app(ShopeeReportImportService::class)->commitParsed([
            'filename' => 'multi_order_cap.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => $rows,
        ], $admin);

        $orders = CashbackOrder::query()->where('user_id', $buyer->id)->orderBy('id')->get();
        $this->assertCount(3, $orders);

        // Unlock all 3 orders sequentially via WalletService::unlockOrder()
        $walletService = app(WalletService::class);
        foreach ($orders as $order) {
            $this->assertTrue($walletService->unlockOrder($order, $admin, notifyTelegram: false));
        }

        $orders = $orders->map(static fn (CashbackOrder $o): CashbackOrder => $o->fresh());

        // Order 1: 8,000 VIP + 5,000 Flash = 13,000 boost (Flash hits max_claims=1 & budget_cap=5,000)
        // Order 2: re-clamped to remaining 2,000 VIP + 0 Flash = 2,000 boost (VIP hits monthly cap 10,000!)
        // Order 3: re-clamped to 0 VIP + 0 Flash = 0 boost!
        $this->assertSame(13_000, $orders[0]->boost_amount_vnd);
        $this->assertSame(2_000, $orders[1]->boost_amount_vnd);
        $this->assertTrue($orders[1]->margin_guardrail_applied);
        $this->assertSame(0, $orders[2]->boost_amount_vnd);
        $this->assertTrue($orders[2]->margin_guardrail_applied);

        // Total paid: 3 * 70,000 base (210,000) + 15,000 clamped boost = 225,000 VND (NEVER 249,000!)
        $this->assertSame(225_000, $buyer->fresh()->available_balance);
        $this->assertSame(10_000, $vipSub->fresh()->boost_used_this_month_vnd);
        $this->assertSame(1, $flash->fresh()->claimed_count);
        $this->assertSame(5_000, $flash->fresh()->budget_spent_vnd);
    }

    public function test_vietqr_vip_creation_blocks_locked_or_frozen_users_and_second_concurrent_pending_order(): void
    {
        $vipService = app(VipService::class);
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();

        // 1) Frozen user blocked
        $frozenUser = User::factory()->create();
        $frozenUser->forceFill(['referral_frozen' => true, 'referral_frozen_reason' => 'Fraud review'])->save();

        try {
            $vipService->createVietQrOrder($frozenUser, $vipThang, 'vietqr-frozen-key');
            $this->fail('Expected frozen user to be blocked from VietQR VIP order');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }

        // 2) Withdrawal-locked user blocked
        $lockedUser = User::factory()->create();
        $lockedUser->forceFill(['withdrawal_locked' => true])->save();

        try {
            $vipService->createVietQrOrder($lockedUser, $vipThang, 'vietqr-locked-key');
            $this->fail('Expected withdrawal-locked user to be blocked from VietQR VIP order');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }

        // 3) Clean user can create 1 pending VietQR order, exact key replays idempotently, 2nd distinct pending order is blocked
        $cleanUser = User::factory()->create();
        $firstOrder = $vipService->createVietQrOrder($cleanUser, $vipThang, 'vietqr-first-pending');
        $replayOrder = $vipService->createVietQrOrder($cleanUser, $vipThang, 'vietqr-first-pending');
        $this->assertSame($firstOrder->id, $replayOrder->id);

        try {
            $vipService->createVietQrOrder($cleanUser, $vipThang, 'vietqr-second-concurrent');
            $this->fail('Expected second concurrent pending_payment VietQR order to be blocked');
        } catch (DomainException $e) {
            $this->assertStringContainsString('đang có một đơn thanh toán VIP', $e->getMessage());
        }

        $this->assertSame(1, VipSubscription::query()->where('user_id', $cleanUser->id)->count());
    }
}

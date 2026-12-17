<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AdminAuditLogService;
use App\Services\CheckinMissionService;
use App\Services\ProfileSecurity;
use App\Services\PromoFlashService;
use App\Services\ReferralFraudService;
use App\Services\ReferralService;
use App\Services\ShopeeReportImportService;
use App\Services\VipService;
use App\Services\WalletService;
use Database\Seeders\MonetizationDefaultsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class MonetizationRedTeamSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        $this->seed(MonetizationDefaultsSeeder::class);

        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
            'first_withdrawal_min_vnd' => 50_000,
            'subsequent_withdrawal_min_vnd' => 10_000,
            'withdrawal_fee_vnd' => 0,
        ]);
        $settings->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_hold_days' => 7,
            'referral_activation_bonus_enabled' => false,
            'referral_auto_flag_ip_daily_limit' => 2,
            'referral_block_same_bank_account' => true,
        ]);
        $settings->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_wallet_conversion_enabled' => true,
            'vip_wallet_discount_percent' => 10,
            'vip_vietqr_enabled' => true,
            'vip_receiving_bank_code' => 'VCB',
            'vip_receiving_bank_account' => '998877665544',
            'vip_receiving_bank_name' => 'CONG TY VIP',
            'vip_transfer_prefix' => 'VIP',
        ]);
    }

    public function test_anti_self_referral_blocks_own_code_gmail_canonical_collision_and_same_google_or_telegram_id(): void
    {
        $fraudService = app(ReferralFraudService::class);
        $referralService = app(ReferralService::class);

        // 1) Own code blocked via both evaluateSignupFraud and bindPostSignup
        $selfUser = User::factory()->create(['email' => 'alice.smith@gmail.com']);
        $selfEval = $fraudService->evaluateSignupFraud($selfUser, $selfUser, null, null);
        $this->assertTrue($selfEval['blocked']);
        $this->assertSame('self_referral', $selfEval['block_reason']);

        try {
            $referralService->bindPostSignup($selfUser, $selfUser->referral_code, Request::create('/moi-ban/nhap-ma', 'POST'));
            $this->fail('Self referral post-signup bind must throw RuntimeException');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('chính mình', $exception->getMessage());
        }

        // 2) Gmail dot / +tag / googlemail.com canonical collision hard-blocked
        $gmailAlias = User::factory()->create(['email' => 'alicesmith+promo99@googlemail.com']);
        $this->assertSame('alicesmith@gmail.com', User::canonicalizeEmail($selfUser->email));
        $this->assertSame('alicesmith@gmail.com', User::canonicalizeEmail($gmailAlias->email));

        $boundAlias = $referralService->bindOnSignup($gmailAlias, $selfUser->referral_code, null, 'web');
        $this->assertNull($boundAlias);
        $this->assertNull($gmailAlias->fresh()->referred_by_user_id);

        // 3) Same Google ID collision hard-blocked
        $googleReferrer = User::factory()->create(['google_id' => 'shared-google-sub-123']);
        $googleClone = User::factory()->make(['id' => 999001, 'google_id' => 'shared-google-sub-123', 'email' => 'other1@example.test']);
        $googleEval = $fraudService->evaluateSignupFraud($googleReferrer, $googleClone, null, null);
        $this->assertTrue($googleEval['blocked']);
        $this->assertSame('same_google_id', $googleEval['block_reason']);

        // 4) Same Telegram ID collision hard-blocked
        $tgReferrer = User::factory()->create(['telegram_id' => 777123456]);
        $tgClone = User::factory()->make(['id' => 999002, 'telegram_id' => 777123456, 'email' => 'other2@example.test']);
        $tgEval = $fraudService->evaluateSignupFraud($tgReferrer, $tgClone, null, null);
        $this->assertTrue($tgEval['blocked']);
        $this->assertSame('same_telegram_id', $tgEval['block_reason']);
    }

    public function test_circular_referral_loops_two_hop_and_three_hop_are_hard_blocked(): void
    {
        $referralService = app(ReferralService::class);
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userC = User::factory()->create();

        // Build chain A -> B
        $refAB = $referralService->bindOnSignup($userB, $userA->referral_code, null, 'web');
        $this->assertNotNull($refAB);

        // Attempt 2-hop cycle: B -> A must be hard-blocked
        $cycleAB = $referralService->bindOnSignup($userA, $userB->referral_code, null, 'web');
        $this->assertNull($cycleAB);
        $this->assertNull($userA->fresh()->referred_by_user_id);

        // Extend chain A -> B -> C
        $refBC = $referralService->bindOnSignup($userC, $userB->referral_code, null, 'web');
        $this->assertNotNull($refBC);

        // Attempt 3-hop cycle: C -> A must be hard-blocked!
        $cycleCA = $referralService->bindOnSignup($userA, $userC->referral_code, null, 'web');
        $this->assertNull($cycleCA);
        $this->assertNull($userA->fresh()->referred_by_user_id);
        $this->assertDatabaseMissing('referrals', [
            'referrer_id' => $userC->id,
            'referred_user_id' => $userA->id,
        ]);
    }

    public function test_ip_velocity_device_collision_and_bank_update_collision_auto_flag_referral_and_block_commission_release(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-01 09:00:00');

        $fraudService = app(ReferralFraudService::class);
        $referralService = app(ReferralService::class);

        // 1) Same signup IP + same server-issued sp_dev_id cookie auto-flagging
        $referrer = User::factory()->create([
            'bank_code' => 'VCB',
            'bank_account_number' => '555666777888',
            'bank_account_name' => 'NGUYEN REFERRER',
        ]);
        $sameReq = Request::create('/register', 'POST', [], [
            ReferralService::DEVICE_COOKIE => 'shared-device-cookie-abc123',
        ], [], [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_USER_AGENT' => 'SharedBrowserUA/1.0',
            'HTTP_ACCEPT_LANGUAGE' => 'vi-VN,vi;q=0.9',
        ]);
        // Persist referrer's signup IP & device fingerprints through the real signup hook
        $referralService->bindOnSignup($referrer, null, $sameReq, 'web');

        $sameIpDeviceUser = User::factory()->create();
        $flaggedRef = $referralService->bindOnSignup($sameIpDeviceUser, $referrer->referral_code, $sameReq, 'web');
        $this->assertNotNull($flaggedRef);
        $this->assertSame(Referral::FRAUD_FLAGGED, $flaggedRef->fraud_status);
        $this->assertContains('same_signup_ip', $flaggedRef->risk_flags_json ?? []);
        $this->assertContains('same_signup_device', $flaggedRef->risk_flags_json ?? []);

        // 2) IP velocity auto-flagging (limit = 2/24h -> 3rd referral from same IP triggers ip_velocity_exceeded)
        $cleanReferrer = User::factory()->create([
            'bank_code' => 'TCB',
            'bank_account_number' => '190012345678',
            'bank_account_name' => 'TRAN CLEAN REF',
        ]);
        $burstIp = '198.51.100.88';

        for ($i = 1; $i <= 3; $i++) {
            $u = User::factory()->create();
            $req = Request::create('/register', 'POST', [], [], [], [
                'REMOTE_ADDR' => $burstIp,
                'HTTP_USER_AGENT' => "UniqueDeviceAgent/{$i}",
            ]);
            $r = $referralService->bindOnSignup($u, $cleanReferrer->referral_code, $req, 'web');
            $this->assertNotNull($r);
            if ($i < 3) {
                $this->assertSame(Referral::FRAUD_CLEAN, $r->fraud_status);
            } else {
                $this->assertSame(Referral::FRAUD_FLAGGED, $r->fraud_status);
                $this->assertContains('ip_velocity_exceeded', $r->risk_flags_json ?? []);
            }
        }

        // 3) Clean referral earns holding commission, then referee updates bank via PUT /profile/bank to match referrer's bank
        //    -> checkBankCollisionForUser() flags referral AND referrals:release-matured refuses to release!
        $cleanReferee = User::factory()->create(['telegram_id' => 9112233]);
        $cleanReq = Request::create('/register', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.200',
            'HTTP_USER_AGENT' => 'CleanRefereeDevice/1.0',
        ]);
        $cleanReferral = $referralService->bindOnSignup($cleanReferee, $cleanReferrer->referral_code, $cleanReq, 'web');
        $this->assertNotNull($cleanReferral);
        $this->assertSame(Referral::FRAUD_CLEAN, $cleanReferral->fraud_status);

        $admin = User::factory()->create(['is_admin' => true]);
        app(ShopeeReportImportService::class)->commitParsed([
            'filename' => 'bank_collision.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => [[
                'line_number' => 2,
                'order_id' => 'ORD-BANK-COLLIDE',
                'item_id' => '5001',
                'model_id' => '',
                'unique_item_key' => 'ORD-BANK-COLLIDE:5001:nomodel',
                'item_name' => 'Sản phẩm đối soát',
                'shopee_status' => 'Hoàn thành',
                'item_status' => 'Hoàn thành',
                'order_amount_vnd' => 1_000_000,
                'net_commission_float' => 100_000.0,
                'net_commission_vnd' => 100_000,
                'sub1' => $cleanReferee->attribution_code,
                'sub2' => 'cb',
                'sub3' => 'web',
                'sub4' => '',
                'sub5' => '',
                'ordered_at' => now()->format('Y-m-d H:i:s'),
                'raw_row' => ['order_id' => 'ORD-BANK-COLLIDE'],
            ]],
        ], $admin);

        $commission = ReferralCommission::query()->where('referred_user_id', $cleanReferee->id)->firstOrFail();
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commission->status);

        // Referee updates bank to EXACT SAME bank_code + bank_account_number as referrer via HTTP PUT /profile/bank
        $this->actingAs($cleanReferee)->get(route('profile.edit', ['section' => 'bank']))->assertOk();
        app(ProfileSecurity::class)->grant(request(), 'bank');

        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'TCB',
            'bank_account_number' => '1900 1234 5678',
            'bank_account_name' => 'NGUYEN REFEREE COLLIDE',
            'confirmed' => true,
        ])->assertOk();

        $cleanReferral->refresh();
        $this->assertSame(Referral::FRAUD_FLAGGED, $cleanReferral->fraud_status);
        $this->assertContains('same_bank_account', $cleanReferral->risk_flags_json ?? []);

        // Fast-forward past hold_days (10 days) -> referrals:release-matured MUST NOT release the commission!
        $this->travelTo('2026-12-11 10:00:00');
        $this->artisan('referrals:release-matured')->assertSuccessful();

        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commission->fresh()->status);
        $this->assertSame(0, $cleanReferrer->fresh()->available_balance);
    }

    public function test_frozen_referrer_is_blocked_from_withdrawal_wallet_vip_promo_checkin_and_commission_release(): void
    {
        $this->travelTo('2026-12-02 10:00:00');

        $admin = User::factory()->create(['is_admin' => true]);
        $frozenUser = User::factory()->create([
            'email_verified_at' => now(),
            'telegram_id' => 9223344,
            'bank_code' => 'VCB',
            'bank_account_number' => '4455667788',
            'bank_account_name' => 'FROZEN USER',
        ]);
        app(WalletService::class)->adjustBalance($frozenUser, WalletTransaction::BUCKET_AVAILABLE, 200_000, 'Seed balance', $admin);

        // Create a matured holding commission for $frozenUser
        $referee = User::factory()->create();
        $referral = Referral::query()->create([
            'referrer_id' => $frozenUser->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $frozenUser->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);
        $order = CashbackOrder::query()->create([
            'unique_item_key' => 'ORD-FROZEN:1:nomodel',
            'user_id' => $referee->id,
            'order_id' => 'ORD-FROZEN',
            'item_id' => '1',
            'item_name' => 'Frozen Order',
            'shopee_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'has_clawback' => false,
            'order_amount_vnd' => 500_000,
            'net_commission_vnd' => 100_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 70_000,
            'unlocked_amount_vnd' => 70_000,
        ]);
        $holdingComm = ReferralCommission::query()->create([
            'idempotency_key' => "ref_order:{$order->id}",
            'referral_id' => $referral->id,
            'referrer_id' => $frozenUser->id,
            'referred_user_id' => $referee->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $order->id,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 5,
            'base_amount_vnd' => 100_000,
            'raw_commission_vnd' => 5_000,
            'commission_vnd' => 5_000,
            'status' => ReferralCommission::STATUS_HOLDING,
            'hold_until' => now()->subHour(),
        ]);
        app(WalletService::class)->addReferralPending($frozenUser, 5_000, $holdingComm, 'Pending comm');

        // Freeze referrer
        app(ReferralService::class)->setReferrerFrozen($frozenUser, true, $admin, 'Nghi vấn trục lợi');
        $frozenUser->refresh();

        // 1) Referral freeze is decoupled from withdrawing user's own legitimate Shopee cashback,
        //    while withdrawal_locked strictly blocks withdrawal!
        $this->assertTrue(app(WalletService::class)->getWithdrawalEligibility($frozenUser)['can_withdraw']);

        $frozenUser->forceFill(['withdrawal_locked' => true])->save();
        $this->assertFalse(app(WalletService::class)->getWithdrawalEligibility($frozenUser->fresh())['can_withdraw']);
        try {
            app(WalletService::class)->createWithdrawal($frozenUser->fresh(), 50_000);
            $this->fail('Withdrawal-locked user must be blocked from withdrawal');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }
        $frozenUser->forceFill(['withdrawal_locked' => false])->save();
        $frozenUser->refresh();

        // 2) Blocked from Wallet-to-VIP spend
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        try {
            app(VipService::class)->purchaseWithWallet($frozenUser, $vipThang, 'frozen-vip-attempt');
            $this->fail('Frozen referrer must be blocked from Wallet-to-VIP');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }

        // 3) Blocked from Promo redemption & Check-in when those features are enabled
        AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
            'promo_codes_enabled' => true,
            'missions_enabled' => true,
        ]);

        PromoCode::query()->create([
            'code' => 'FROZENTEST',
            'name' => 'Frozen Promo',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 5_000,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        try {
            app(PromoFlashService::class)->redeemPromoCode($frozenUser, 'FROZENTEST', 'frozen-promo-attempt');
            $this->fail('Frozen referrer must be blocked from promo redemption');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }

        // 4) Blocked from Check-in
        try {
            app(CheckinMissionService::class)->performCheckin($frozenUser, 'web');
            $this->fail('Frozen referrer must be blocked from check-in');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }

        // 5) Blocked from commission release
        $this->artisan('referrals:release-matured')->assertSuccessful();
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $holdingComm->fresh()->status);
        $this->assertSame(200_000, $frozenUser->fresh()->available_balance);
    }

    public function test_twenty_request_idempotency_stress_on_withdrawal_and_wallet_vip_never_overdraws_or_breaks_ledger_sum(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);

        // Part A: 20 withdrawal requests (10 same key + 10 distinct keys) against 60,000 VND (covers max 1 withdrawal of 50,000)
        $withdrawUser = User::factory()->create([
            'telegram_id' => 9334455,
            'bank_code' => 'VCB',
            'bank_account_number' => '7788990011',
            'bank_account_name' => 'STRESS WITHDRAW',
        ]);
        $walletService = app(WalletService::class);
        $walletService->adjustBalance($withdrawUser, WalletTransaction::BUCKET_AVAILABLE, 60_000, 'Seed 60k', $admin);

        $sharedKey = '11111111-1111-4111-8111-111111111111';
        $wdSuccessIds = [];

        for ($i = 1; $i <= 20; $i++) {
            $key = $i <= 10 ? $sharedKey : sprintf('22222222-2222-4222-8222-%012d', $i);
            $confirmation = [
                'key' => $key,
                'expires' => now()->addMinutes(5)->timestamp,
                'balance' => 60_000,
                'fee' => 0,
                'minimum' => 50_000,
            ];

            try {
                $wd = $walletService->createWithdrawal(
                    $withdrawUser,
                    50_000,
                    'VCB',
                    '7788990011',
                    'STRESS WITHDRAW',
                    $confirmation,
                );
                $wdSuccessIds[] = $wd->id;
            } catch (DomainException) {
                // Expected once first withdrawal holds funds or creates pending withdrawal
            }
        }

        $this->assertSame(1, Withdrawal::query()->where('user_id', $withdrawUser->id)->count());
        $this->assertCount(1, array_unique($wdSuccessIds));

        $withdrawUser->refresh();
        $this->assertSame(10_000, $withdrawUser->available_balance);
        $this->assertGreaterThanOrEqual(0, $withdrawUser->available_balance);

        $withdrawLedgerSum = (int) WalletTransaction::query()
            ->where('user_id', $withdrawUser->id)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->sum('amount_vnd');
        $this->assertSame($withdrawUser->available_balance, $withdrawLedgerSum);

        // Part B: 20 wallet-to-VIP requests (10 same key + 10 distinct keys) against 50,000 VND (VIP Tháng paid = 44,100)
        $vipUser = User::factory()->create();
        $walletService->adjustBalance($vipUser, WalletTransaction::BUCKET_AVAILABLE, 50_000, 'Seed 50k', $admin);
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $vipService = app(VipService::class);
        $vipSubIds = [];

        for ($i = 1; $i <= 20; $i++) {
            $key = $i <= 10 ? 'vip-stress-shared-key' : "vip-stress-distinct-{$i}";
            try {
                $sub = $vipService->purchaseWithWallet($vipUser, $vipThang, $key);
                $vipSubIds[] = $sub->id;
            } catch (RuntimeException|DomainException) {
                // Expected once remaining balance (5,900) < 44,100
            }
        }

        $this->assertSame(1, VipSubscription::query()->where('user_id', $vipUser->id)->count());
        $this->assertCount(1, array_unique($vipSubIds));

        $vipUser->refresh();
        $this->assertSame(5_900, $vipUser->available_balance);
        $this->assertGreaterThanOrEqual(0, $vipUser->available_balance);

        $vipLedgerSum = (int) WalletTransaction::query()
            ->where('user_id', $vipUser->id)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->sum('amount_vnd');
        $this->assertSame($vipUser->available_balance, $vipLedgerSum);
    }

    public function test_five_x_replay_of_import_sync_unlock_release_and_clawback_produces_zero_duplicate_rows(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-01 09:00:00');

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

        // Give buyer active VIP Tháng (+5% boost)
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        VipSubscription::query()->create([
            'user_id' => $buyer->id,
            'vip_plan_id' => $vipThang->id,
            'idempotency_key' => 'replay-vip-sub',
            'payment_method' => VipSubscription::METHOD_WALLET,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 49_000,
            'discount_vnd' => 4_900,
            'paid_amount_vnd' => 44_100,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 100_000,
            'boost_used_this_month_vnd' => 0,
            'boost_month_key' => '2026-12',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);

        $importService = app(ShopeeReportImportService::class);

        $makePayload = static fn (string $status, int $netComm): array => [
            'filename' => 'replay.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => [[
                'line_number' => 2,
                'order_id' => 'ORD-REPLAY-5X',
                'item_id' => '7001',
                'model_id' => '',
                'unique_item_key' => 'ORD-REPLAY-5X:7001:nomodel',
                'item_name' => 'Replay Item',
                'shopee_status' => $status,
                'item_status' => $status,
                'order_amount_vnd' => 1_000_000,
                'net_commission_float' => (float) $netComm,
                'net_commission_vnd' => $netComm,
                'sub1' => $buyer->attribution_code,
                'sub2' => 'cb',
                'sub3' => 'web',
                'sub4' => '',
                'sub5' => '',
                'ordered_at' => '2026-12-01 09:00:00',
                'raw_row' => ['order_id' => 'ORD-REPLAY-5X'],
            ]],
        ];

        // 5x Pending sync replay
        for ($i = 0; $i < 5; $i++) {
            $importService->commitParsed($makePayload('Đang chờ', 100_000), $admin);
        }
        $this->assertSame(1, CashbackOrder::query()->where('order_id', 'ORD-REPLAY-5X')->count());
        $this->assertSame(1, ReferralCommission::query()->where('referrer_id', $referrer->id)->count());
        $this->assertSame(5_000, $referrer->fresh()->pending_balance);

        // 5x Completed (auto-unlock) replay
        for ($i = 0; $i < 5; $i++) {
            $importService->commitParsed($makePayload('Hoàn thành', 100_000), $admin);
        }
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $buyer->id)->where('type', WalletTransaction::TYPE_PROMO_BONUS_CREDIT)->count());
        $this->assertSame(75_000, $buyer->fresh()->available_balance); // 70,000 base + 5,000 VIP boost

        // 5x Maturity release replay
        $this->travelTo('2026-12-09 10:00:00');
        for ($i = 0; $i < 5; $i++) {
            $this->artisan('referrals:release-matured')->assertSuccessful();
        }
        $this->assertSame(2, WalletTransaction::query()->where('user_id', $referrer->id)->where('type', WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE)->count());
        $this->assertSame(5_000, $referrer->fresh()->available_balance);
        $this->assertSame(0, $referrer->fresh()->pending_balance);

        // 5x Clawback replay
        for ($i = 0; $i < 5; $i++) {
            $importService->commitParsed($makePayload('Đã hủy', 0), $admin);
        }
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $buyer->id)->where('type', WalletTransaction::TYPE_PROMO_BONUS_REVERSE)->count());
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $referrer->id)->where('type', WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT)->count());
        $this->assertSame(0, $buyer->fresh()->available_balance);
        $this->assertSame(0, $referrer->fresh()->available_balance);
    }

    public function test_server_side_truth_ignores_forged_client_pricing_and_non_admin_pages_never_leak_internal_margin_secrets(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();
        app(WalletService::class)->adjustBalance($member, WalletTransaction::BUCKET_AVAILABLE, 100_000, 'Seed', $admin);

        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail(); // 99,000 VND, wallet 10% off = 89,100 VND

        // Client forges price_vnd=1, discount_vnd=98999, paid_amount_vnd=1, rate=99 on /vip/quote
        $quote = $this->actingAs($member)
            ->postJson('/vip/quote', [
                'vip_plan_id' => $vipQuy->id,
                'payment_method' => VipSubscription::METHOD_WALLET,
                'price_vnd' => 1,
                'discount_vnd' => 98_999,
                'paid_amount_vnd' => 1,
                'rate' => 99,
            ])
            ->assertOk()
            ->json('quote');

        $this->assertSame(99_000, $quote['price_vnd']);
        $this->assertSame(89_100, $quote['paid_amount_vnd']);

        // Client forges price_vnd=1, paid_amount_vnd=1, cashback_boost_percent_snapshot=99 on /vip/mua-vi
        $this->actingAs($member)
            ->post('/vip/mua-vi', [
                'vip_plan_id' => $vipQuy->id,
                'idempotency_key' => 'forged-client-vip-purchase',
                'price_vnd' => 1,
                'discount_vnd' => 98_999,
                'paid_amount_vnd' => 1,
                'cashback_boost_percent_snapshot' => 99,
            ])
            ->assertRedirect(route('vip.index'));

        $sub = VipSubscription::query()->where('idempotency_key', 'forged-client-vip-purchase')->firstOrFail();
        $this->assertSame(99_000, $sub->price_vnd);
        $this->assertSame(89_100, $sub->paid_amount_vnd);
        $this->assertSame(8, $sub->cashback_boost_percent_snapshot);
        $this->assertSame(10_900, $member->fresh()->available_balance);

        // Enable missions_enabled to inspect /nhiem-vu alongside /, /moi-ban, /vip
        AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
            'missions_enabled' => true,
        ]);

        // Non-admin HTML on /, /moi-ban, /vip, /nhiem-vu NEVER leaks internal margin guardrail keys or VIP bank ciphertext/plaintext
        foreach (['/', '/moi-ban', '/vip', '/nhiem-vu'] as $path) {
            $html = $this->actingAs($member)->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('min_platform_margin_percent', $html);
            $this->assertStringNotContainsString('margin_alert_buffer_percent', $html);
            $this->assertStringNotContainsString('margin_guardrail', $html);
            $this->assertStringNotContainsString('shopee_data_api_base_rate', $html);
            $this->assertStringNotContainsString('vip_receiving_bank_account_encrypted', $html);
        }
    }

    public function test_strict_admin_rbac_blocks_guests_and_non_admin_web_users_on_all_monetization_admin_routes(): void
    {
        $nonAdmin = User::factory()->create(['is_admin' => false]);

        $adminPaths = [
            '/admin/executive-profit',
            '/admin/referrals',
            '/admin/referral-commissions',
            '/admin/vip-plans',
            '/admin/vip-subscriptions',
            '/admin/promo-codes',
            '/admin/flash-campaigns',
            '/admin/missions',
            '/admin/admin-audit-logs',
            '/admin/manage-settings/margin_guardrails',
        ];

        foreach ($adminPaths as $path) {
            $guestStatus = $this->get($path)->getStatusCode();
            $this->assertContains($guestStatus, [302, 403], "Guest must be blocked on {$path}, got {$guestStatus}");

            $memberStatus = $this->actingAs($nonAdmin, 'web')->get($path)->getStatusCode();
            $this->assertContains($memberStatus, [302, 403], "Non-admin web user must be blocked on {$path}, got {$memberStatus}");
        }
    }

    public function test_app_setting_cross_validation_encrypted_vip_bank_redacted_audit_log_and_audit_log_immutability(): void
    {
        $settings = AppSetting::current(fresh: true);
        $settings->update(['default_cashback_rate' => 70]);

        // 1) Cross-validation rejects min_platform_margin_percent=35 when default_cashback_rate=70 (70 > 100 - 35 = 65)
        try {
            $settings->applySectionPayload('margin_guardrails', [
                'min_platform_margin_percent' => 35,
            ]);
            $this->fail('Expected ValidationException when default_cashback_rate > 100 - min_platform_margin_percent');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('data.min_platform_margin_percent', $e->errors());
        }

        // Cross-validation also rejects saving cashback default_cashback_rate=90 when min_platform_margin_percent=15 (90 > 85)
        try {
            $settings->applySectionPayload('cashback', [
                'default_cashback_rate' => 90,
            ]);
            $this->fail('Expected ValidationException when cashback rate breaches margin ceiling');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('data.default_cashback_rate', $e->errors());
        }

        // 2) vip_receiving_bank_account is stored encrypted (no plaintext in raw DB)
        $secretAccount = '00112233445566';
        $settings->applySectionPayload('vip_membership', [
            'vip_receiving_bank_account' => $secretAccount,
        ]);

        $rawExtraJson = (string) DB::table('app_settings')->where('id', $settings->id)->value('extra_settings');
        $this->assertStringNotContainsString($secretAccount, $rawExtraJson);
        $this->assertStringContainsString('vip_receiving_bank_account_encrypted', $rawExtraJson);
        $this->assertSame($secretAccount, AppSetting::current(fresh: true)->decryptedVipReceivingBankAccount());

        // 3) AdminAuditLogService recursively redacts sensitive keys including vip_receiving_bank_account & secrets
        $admin = User::factory()->create(['is_admin' => true]);
        $log = app(AdminAuditLogService::class)->record(
            action: 'settings.updated',
            admin: $admin,
            subject: $settings,
            oldValues: ['vip_receiving_bank_account' => '111122223333', 'api_secret' => 'redacted_val'],
            newValues: ['bank_account_number' => $secretAccount, 'nested' => ['private_token' => 'sample_val']],
            reason: 'Cập nhật STK nhận VIP',
        );

        $this->assertSame('[REDACTED]', $log->old_values_json['vip_receiving_bank_account']);
        $this->assertSame('[REDACTED]', $log->old_values_json['api_secret']);
        $this->assertSame('[REDACTED]', $log->new_values_json['bank_account_number']);
        $this->assertSame('[REDACTED]', $log->new_values_json['nested']['private_token']);

        // 4) AdminAuditLog is strictly immutable: update() and delete() MUST throw LogicException!
        try {
            $log->update(['reason' => 'Tampered reason']);
            $this->fail('Expected LogicException when updating AdminAuditLog');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        try {
            $log->delete();
            $this->fail('Expected LogicException when deleting AdminAuditLog');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->assertModelExists($log);
    }

    public function test_alphanumeric_vanity_bank_account_hash_collides_across_formatting_and_distinguishes_distinct_letters(): void
    {
        // Formatted vanity alphanumeric accounts normalize identically and never collapse to null
        $hashUpperSpaced = User::computeBankAccountHash('VCB', 'AB 1234');
        $hashLowerDashed = User::computeBankAccountHash('vcb', 'ab-1234');
        $hashDistinctLetters = User::computeBankAccountHash('VCB', 'CD1234');
        $hashPureAlpha = User::computeBankAccountHash('MB', 'VIPSHOP');
        $hashPureAlphaFormatted = User::computeBankAccountHash('MB', 'vip shop');

        $this->assertNotNull($hashUpperSpaced);
        $this->assertSame(64, strlen($hashUpperSpaced));
        $this->assertSame($hashUpperSpaced, $hashLowerDashed);
        $this->assertNotSame($hashUpperSpaced, $hashDistinctLetters);
        $this->assertNotNull($hashPureAlpha);
        $this->assertSame($hashPureAlpha, $hashPureAlphaFormatted);

        // End-to-end collision flagging with pure-letter vanity account
        $referrer = User::factory()->create([
            'bank_code' => 'MB',
            'bank_account_number' => 'VIPSHOP',
            'bank_account_name' => 'VANITY REFERRER',
        ]);
        $referee = User::factory()->create();
        $referee->forceFill(['referred_by_user_id' => $referrer->id])->save();
        $referral = Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        $referee->update([
            'bank_code' => 'MB',
            'bank_account_number' => 'vip shop',
            'bank_account_name' => 'VANITY REFEREE',
        ]);

        $collided = app(ReferralFraudService::class)->checkBankCollisionForUser($referee->fresh());
        $this->assertTrue($collided);
        $this->assertSame(Referral::FRAUD_FLAGGED, $referral->fresh()->fraud_status);
        $this->assertContains('same_bank_account', $referral->fresh()->risk_flags_json ?? []);
    }

    public function test_forged_x_device_id_header_cannot_bypass_server_observed_device_fingerprint_collision(): void
    {
        $referralService = app(ReferralService::class);
        $referrer = User::factory()->create();
        $cleanStranger = User::factory()->create();
        $sameBrowserClone = User::factory()->create();

        // Referrer signs up with common browser headers + server-issued sp_dev_id cookie + custom X-Device-Id #1
        $referrerReq = Request::create('/register', 'POST', [], [
            ReferralService::DEVICE_COOKIE => 'server-issued-device-token-001',
        ], [], [
            'REMOTE_ADDR' => '203.0.113.71',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 SameDeviceBrowser/9.0',
            'HTTP_ACCEPT_LANGUAGE' => 'vi-VN,vi;q=0.9',
            'HTTP_SEC_CH_UA' => '"Chromium";v="130"',
            'HTTP_SEC_CH_UA_PLATFORM' => '"Windows"',
            'HTTP_X_DEVICE_ID' => 'attacker-random-device-111',
            'HTTP_X_DEVICE_FINGERPRINT' => 'attacker-fp-111',
        ]);
        $referralService->bindOnSignup($referrer, null, $referrerReq, 'web');

        // Anti-false-positive proof: a stranger with identical UA/Accept-Language/Sec-Ch-Ua headers
        // and NO shared sp_dev_id cookie MUST NOT be flagged as same_signup_device.
        $strangerReq = Request::create('/register', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.70',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 SameDeviceBrowser/9.0',
            'HTTP_ACCEPT_LANGUAGE' => 'vi-VN,vi;q=0.9',
            'HTTP_SEC_CH_UA' => '"Chromium";v="130"',
            'HTTP_SEC_CH_UA_PLATFORM' => '"Windows"',
        ]);
        $cleanReferral = $referralService->bindOnSignup($cleanStranger, $referrer->referral_code, $strangerReq, 'web');
        $this->assertNotNull($cleanReferral);
        $this->assertSame(Referral::FRAUD_CLEAN, $cleanReferral->fraud_status);
        $this->assertNotContains('same_signup_device', $cleanReferral->risk_flags_json ?? []);

        // Same-browser attacker signs up referee from a different IP with forged different X-Device-Id headers,
        // while carrying the same server-issued sp_dev_id cookie -> MUST STILL FLAG same_signup_device!
        $refereeReq = Request::create('/register', 'POST', [], [
            ReferralService::DEVICE_COOKIE => 'server-issued-device-token-001',
        ], [], [
            'REMOTE_ADDR' => '198.51.100.72',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 DifferentUA/10.0',
            'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
            'HTTP_X_DEVICE_ID' => 'attacker-spoofed-device-999',
            'HTTP_X_DEVICE_FINGERPRINT' => 'attacker-fp-999',
        ]);
        $referral = $referralService->bindOnSignup($sameBrowserClone, $referrer->referral_code, $refereeReq, 'web');

        $this->assertNotNull($referral);
        $this->assertSame(Referral::FRAUD_FLAGGED, $referral->fraud_status);
        $this->assertContains('same_signup_device', $referral->risk_flags_json ?? []);
    }
}

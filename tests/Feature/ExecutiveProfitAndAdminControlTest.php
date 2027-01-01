<?php

namespace Tests\Feature;

use App\Filament\Pages\ExecutiveProfit;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AdminAuditLogs\AdminAuditLogResource;
use App\Filament\Resources\AdminAuditLogs\Pages\ListAdminAuditLogs;
use App\Filament\Resources\AdminAuditLogs\Pages\ViewAdminAuditLog;
use App\Filament\Resources\FlashCampaigns\Pages\CreateFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\EditFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\ListFlashCampaigns;
use App\Filament\Resources\Missions\Pages\CreateMission;
use App\Filament\Resources\Missions\Pages\EditMission;
use App\Filament\Resources\Missions\Pages\ListMissions;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\ReferralCommissions\Pages\ListReferralCommissions;
use App\Filament\Resources\ReferralCommissions\Pages\ViewReferralCommission;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\Referrals\Pages\ViewReferral;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\VipPlans\Pages\CreateVipPlan;
use App\Filament\Resources\VipPlans\Pages\EditVipPlan;
use App\Filament\Resources\VipPlans\Pages\ListVipPlans;
use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Filament\Resources\VipSubscriptions\Pages\ViewVipSubscription;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\FlashCampaign;
use App\Models\Mission;
use App\Models\MissionClaim;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\Referral;
use App\Models\ReferralClick;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\ExecutiveProfitService;
use App\Services\PromoFlashService;
use App\Services\ShopeeReportImportService;
use App\Services\VipService;
use App\Services\WalletService;
use Database\Seeders\MonetizationDefaultsSeeder;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ExecutiveProfitAndAdminControlTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        $this->seed(MonetizationDefaultsSeeder::class);

        $this->admin = User::factory()->create([
            'name' => 'Executive Admin',
            'email' => 'exec-admin@example.test',
            'is_admin' => true,
        ]);

        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => true,
            'default_cashback_rate' => 70,
        ]);
        AppSetting::current(fresh: true)->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_vietqr_enabled' => true,
            'vip_receiving_bank_code' => 'VCB',
            'vip_receiving_bank_account' => '012345678900',
            'vip_receiving_bank_name' => 'CONG TY HOAN TIEN',
            'vip_transfer_prefix' => 'VIP',
        ]);
    }

    public function test_executive_profit_service_calculates_exact_pnl_margin_alert_top_referrers_funnel_and_csv_export(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'margin_alert_buffer_percent' => 5, // Alert threshold = 20%
        ]);

        // Seed page views in analytics_daily
        DB::table('analytics_daily')->insert([
            'period' => '2026-12-15',
            'metric' => 'page_view',
            'dimension' => 'home',
            'count' => 120,
        ]);

        // Two referrers: Referrer High Profit (refA) vs Referrer Low Profit (refB)
        $refA = User::factory()->create(['name' => 'Referrer Alpha', 'created_at' => now()->subDays(2)]);
        $refB = User::factory()->create(['name' => 'Referrer Beta', 'created_at' => now()->subDays(2)]);
        $buyerA = User::factory()->create(['name' => 'Buyer A', 'created_at' => now()->subDay()]);
        $buyerB = User::factory()->create(['name' => 'Buyer B', 'created_at' => now()->subDay()]);

        $buyerA->forceFill(['referred_by_user_id' => $refA->id])->save();
        $buyerB->forceFill(['referred_by_user_id' => $refB->id])->save();

        ReferralClick::query()->create([
            'referrer_id' => $refA->id,
            'referral_code' => $refA->referral_code,
            'landing_path' => '/',
            'created_at' => now()->subDay(),
        ]);
        ReferralClick::query()->create([
            'referrer_id' => $refB->id,
            'referral_code' => $refB->referral_code,
            'landing_path' => '/',
            'created_at' => now()->subDay(),
        ]);

        $referralA = Referral::query()->create([
            'referrer_id' => $refA->id,
            'referred_user_id' => $buyerA->id,
            'referral_code_used' => $refA->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'qualified_at' => now()->subHours(6),
            'created_at' => now()->subDay(),
        ]);
        $referralB = Referral::query()->create([
            'referrer_id' => $refB->id,
            'referred_user_id' => $buyerB->id,
            'referral_code_used' => $refB->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'created_at' => now()->subDay(),
        ]);

        ConvertedLink::query()->create([
            'user_id' => $buyerA->id,
            'affiliate_id' => '17300001111',
            'country' => 'VN',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=x',
            'sub_id' => 'u'.$buyerA->id.'-cb-web-alpha1',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
        ]);

        // Order 1 (Buyer A, unlocked): GMV 2,000,000, net_comm 200,000, base 140,000, boost 10,000
        $orderA = CashbackOrder::query()->create([
            'unique_item_key' => 'PNL-A:1:nomodel',
            'user_id' => $buyerA->id,
            'order_id' => 'PNL-A',
            'item_id' => '1',
            'item_name' => 'Alpha Item',
            'shopee_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'has_clawback' => false,
            'order_amount_vnd' => 2_000_000,
            'net_commission_vnd' => 200_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 140_000,
            'unlocked_amount_vnd' => 140_000,
            'boost_amount_vnd' => 10_000,
            'boost_source' => 'vip',
            'ordered_at' => now()->subHours(5),
        ]);

        // Order-referenced boost WalletTransaction MUST NOT be double-counted in promo_mission_bonus_cost_vnd!
        app(WalletService::class)->creditPromoBonus($buyerA, 10_000, $orderA, 'VIP order boost');

        // Order 2 (Buyer B, pending): GMV 500,000, net_comm 50,000, base 35,000, boost 0
        $orderB = CashbackOrder::query()->create([
            'unique_item_key' => 'PNL-B:2:nomodel',
            'user_id' => $buyerB->id,
            'order_id' => 'PNL-B',
            'item_id' => '2',
            'item_name' => 'Beta Item',
            'shopee_status' => 'Đang chờ',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 500_000,
            'net_commission_vnd' => 50_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 35_000,
            'unlocked_amount_vnd' => 0,
            'boost_amount_vnd' => 0,
            'ordered_at' => now()->subHours(4),
        ]);

        // Order 3 (Guest 100% platform commission): GMV 300,000, net_comm 30,000, base 0
        CashbackOrder::query()->create([
            'unique_item_key' => 'PNL-GUEST:3:nomodel',
            'user_id' => null,
            'order_id' => 'PNL-GUEST',
            'item_id' => '3',
            'item_name' => 'Guest Item',
            'shopee_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 300_000,
            'net_commission_vnd' => 30_000,
            'cashback_rate_percent' => 0,
            'cashback_amount_vnd' => 0,
            'unlocked_amount_vnd' => 0,
            'boost_amount_vnd' => 0,
            'ordered_at' => now()->subHours(3),
        ]);

        // Cancelled order MUST be excluded from GMV/net_comm/cashback
        CashbackOrder::query()->create([
            'unique_item_key' => 'PNL-CANCEL:4:nomodel',
            'user_id' => $buyerA->id,
            'order_id' => 'PNL-CANCEL',
            'item_id' => '4',
            'item_name' => 'Cancelled Item',
            'shopee_status' => 'Đã hủy',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'order_amount_vnd' => 999_000,
            'net_commission_vnd' => 99_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 0,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subHours(2),
        ]);

        // Cash VietQR VIP active = 99,000 (counted); Wallet VIP = 44,100 (NOT cash revenue!)
        $vipQuy = VipPlan::query()->where('slug', 'vip-quy')->firstOrFail();
        VipSubscription::query()->create([
            'user_id' => $buyerA->id,
            'vip_plan_id' => $vipQuy->id,
            'idempotency_key' => 'pnl-vip-cash',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 99_000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 99_000,
            'cashback_boost_percent_snapshot' => 8,
            'monthly_boost_cap_vnd_snapshot' => 250_000,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->addDays(89),
            'approved_at' => now()->subHours(2),
        ]);
        VipSubscription::query()->create([
            'user_id' => $buyerB->id,
            'vip_plan_id' => $vipQuy->id,
            'idempotency_key' => 'pnl-vip-wallet',
            'payment_method' => VipSubscription::METHOD_WALLET,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 99_000,
            'discount_vnd' => 9_900,
            'paid_amount_vnd' => 89_100,
            'cashback_boost_percent_snapshot' => 8,
            'monthly_boost_cap_vnd_snapshot' => 250_000,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->addDays(89),
            'approved_at' => now()->subHours(2),
        ]);

        // Paid withdrawal with fee_vnd = 3,300
        Withdrawal::query()->create([
            'user_id' => $buyerB->id,
            'amount_vnd' => 50_000,
            'fee_vnd' => 3_300,
            'net_amount_vnd' => 46_700,
            'bank_code' => 'VCB',
            'bank_account_number' => '12345678',
            'bank_account_name' => 'BUYER B',
            'transfer_code' => 'RT0000000001',
            'status' => Withdrawal::STATUS_PAID,
            'processed_at' => now()->subHour(),
        ]);

        // Referral commissions: refA = 10,000 (holding), refB = 2,500 (pending), plus a reversed 8,000 (excluded!)
        ReferralCommission::query()->create([
            'idempotency_key' => "ref_order:{$orderA->id}",
            'referral_id' => $referralA->id,
            'referrer_id' => $refA->id,
            'referred_user_id' => $buyerA->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $orderA->id,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 5,
            'base_amount_vnd' => 200_000,
            'raw_commission_vnd' => 10_000,
            'commission_vnd' => 10_000,
            'status' => ReferralCommission::STATUS_HOLDING,
        ]);
        ReferralCommission::query()->create([
            'idempotency_key' => "ref_order:{$orderB->id}",
            'referral_id' => $referralB->id,
            'referrer_id' => $refB->id,
            'referred_user_id' => $buyerB->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $orderB->id,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 5,
            'base_amount_vnd' => 50_000,
            'raw_commission_vnd' => 2_500,
            'commission_vnd' => 2_500,
            'status' => ReferralCommission::STATUS_PENDING,
        ]);
        ReferralCommission::query()->create([
            'idempotency_key' => 'ref_reversed_ignored',
            'referral_id' => $referralB->id,
            'referrer_id' => $refB->id,
            'referred_user_id' => $buyerB->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => 99999,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 5,
            'base_amount_vnd' => 160_000,
            'raw_commission_vnd' => 8_000,
            'commission_vnd' => 8_000,
            'status' => ReferralCommission::STATUS_REVERSED,
        ]);

        // Standalone promo/mission bonus = 5,000 (non-order reference -> counted) & clawback recovered = 2,000
        app(WalletService::class)->creditPromoBonus($buyerB, 5_000, null, 'Check-in / mission bonus');
        app(WalletService::class)->deductClawback($buyerB, 2_000, null, 'Clawback recovery');

        $service = app(ExecutiveProfitService::class);
        $report = $service->report(now()->subDays(2), now());
        $pnl = $report['pnl'];

        // Exact P&L waterfall assertions (clawbacks_recovered_vnd is a memo KPI, NOT double-subtracted!):
        // GMV = 2,000,000 + 500,000 + 300,000 = 2,800,000
        // Shopee Net Comm = 200,000 + 50,000 + 30,000 = 280,000 (guest = 30,000)
        // Cash VIP = 99,000; Withdrawal Fee = 3,300
        // Gross Revenue = 280,000 + 99,000 + 3,300 = 382,300
        // Costs = Base 175,000 + Boost 10,000 + Ref 12,500 + Promo/Mission 5,000 = 202,500
        // Net Profit = 382,300 - 202,500 = 179,800 (47.0% margin -> margin_alert = false)
        $this->assertSame(2_800_000, $pnl['shopee_gmv_vnd']);
        $this->assertSame(280_000, $pnl['shopee_net_commission_vnd']);
        $this->assertSame(30_000, $pnl['guest_100pct_commission_vnd']);
        $this->assertSame(99_000, $pnl['cash_vip_revenue_vnd']);
        $this->assertSame(3_300, $pnl['withdrawal_fee_revenue_vnd']);
        $this->assertSame(382_300, $pnl['gross_platform_revenue_vnd']);
        $this->assertSame(175_000, $pnl['buyer_base_cashback_vnd']);
        $this->assertSame(10_000, $pnl['buyer_boost_cost_vnd']);
        $this->assertSame(12_500, $pnl['referral_commission_cost_vnd']);
        $this->assertSame(5_000, $pnl['promo_mission_bonus_cost_vnd']);
        $this->assertSame(2_000, $pnl['clawbacks_recovered_vnd']);
        $this->assertSame(202_500, $pnl['total_incentive_cost_vnd']);
        $this->assertSame(179_800, $pnl['net_platform_profit_vnd']);
        $this->assertSame(47.0, $pnl['net_margin_percent']);
        $this->assertFalse($pnl['margin_alert']);

        // Top Referrers ranked by net_profit_contributed DESC:
        // refA: 200,000 - 140,000 - 10,000 - 10,000 = 40,000
        // refB: 50,000 - 35,000 - 0 - 2,500 = 12,500
        $this->assertCount(2, $report['top_referrers']);
        $this->assertSame($refA->id, $report['top_referrers'][0]['user_id']);
        $this->assertSame(40_000, $report['top_referrers'][0]['net_profit_contributed']);
        $this->assertSame($refB->id, $report['top_referrers'][1]['user_id']);
        $this->assertSame(12_500, $report['top_referrers'][1]['net_profit_contributed']);

        // 8-step Conversion Funnel
        $funnel = $report['funnel'];
        $this->assertCount(8, $funnel['steps']);
        $this->assertSame(120, $funnel['page_views']);
        $this->assertSame(2, $funnel['referral_clicks']);
        $this->assertSame(4, $funnel['signups_total']);
        $this->assertSame(2, $funnel['signups_referred']);
        $this->assertSame(1, $funnel['first_link_converted']);
        $this->assertSame(3, $funnel['verified_orders']);
        $this->assertSame(1, $funnel['unlocked_orders']);
        $this->assertSame(2, $funnel['vip_or_first_withdrawal']);

        // CSV Export matches exact P&L totals on summary row
        $csvRows = $service->exportCsvRows(now()->subDays(2), now());
        $this->assertSame('Ngày', $csvRows[0][0]);
        $summaryRow = $csvRows[array_key_last($csvRows)];
        $this->assertSame('TỔNG CỘNG', $summaryRow[0]);
        $this->assertSame(2_800_000, $summaryRow[1]);
        $this->assertSame(382_300, $summaryRow[2]);
        $this->assertSame(202_500, $summaryRow[3]);
        $this->assertSame(179_800, $summaryRow[4]);

        // Verify daily_series sum matches P&L total cost & profit (no clawback double-subtraction in daily series either)
        $this->assertSame(202_500, array_sum(array_column($report['daily_series'], 'cost_vnd')));
        $this->assertSame(179_800, array_sum(array_column($report['daily_series'], 'net_profit_vnd')));

        // Trigger margin alert by raising alert_threshold above 47.6% (min=40% + buffer=10% = 50% > 47.6%)
        AppSetting::current(fresh: true)->update(['default_cashback_rate' => 55]);
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 40,
            'margin_alert_buffer_percent' => 10,
        ]);
        $alertReport = $service->report(now()->subDays(2), now());
        $this->assertTrue($alertReport['pnl']['margin_alert']);
    }

    public function test_filament_executive_profit_page_renders_across_presets_and_exports_csv(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $this->get('/admin/executive-profit')
            ->assertOk()
            ->assertSee('Lợi nhuận & Tăng trưởng');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ExecutiveProfit::class)
            ->call('preset', 'today')
            ->assertSet('activePreset', 'today')
            ->call('preset', '7d')
            ->assertSet('activePreset', '7d')
            ->call('preset', '14d')
            ->assertSet('activePreset', '14d')
            ->call('preset', '30d')
            ->assertSet('activePreset', '30d')
            ->call('preset', '90d')
            ->assertSet('activePreset', '90d')
            ->call('preset', 'month')
            ->assertSet('activePreset', 'month')
            ->call('export')
            ->assertFileDownloaded();
    }

    public function test_filament_manage_settings_saves_resets_flushes_cache_and_writes_redacted_audit_logs_for_all_four_monetization_sections(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);

        $sections = ['margin_guardrails', 'referral', 'vip_membership', 'promotions_missions'];
        foreach ($sections as $section) {
            $this->get('/admin/manage-settings/'.$section)->assertOk();
        }

        // Prime caches that AppSetting::clearCache() must flush
        Cache::put('growth.tiers.v1', 'stale', 300);
        Cache::put(VipService::CACHE_PLANS_KEY, 'stale', 300);
        Cache::put(PromoFlashService::CACHE_FLASH_KEY, 'stale', 300);
        Cache::put('growth.missions_active.v1', 'stale', 300);

        // 1) Save margin_guardrails
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'margin_guardrails'])
            ->fillForm([
                'min_platform_margin_percent' => 18,
                'max_buyer_boost_percent' => 10,
                'max_order_bonus_vnd' => 80_000,
                'promo_daily_budget_vnd' => 600_000,
                'promo_monthly_budget_vnd' => 12_000_000,
                'margin_alert_buffer_percent' => 6,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $this->assertFalse(Cache::has('growth.tiers.v1'));
        $this->assertFalse(Cache::has(VipService::CACHE_PLANS_KEY));
        $this->assertFalse(Cache::has(PromoFlashService::CACHE_FLASH_KEY));
        $this->assertFalse(Cache::has('growth.missions_active.v1'));
        $this->assertSame(18, AppSetting::current(fresh: true)->effectiveMinPlatformMarginPercent());

        // 2) Save referral section
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'referral'])
            ->fillForm([
                'referral_attribution_mode' => 'last_touch',
                'referral_hold_days' => 10,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $this->assertSame('last_touch', AppSetting::current(fresh: true)->effectiveReferralAttributionMode());
        $this->assertSame(10, AppSetting::current(fresh: true)->effectiveReferralHoldDays());

        // 3) Save vip_membership with secret bank account -> audit log MUST redact secret, never store plaintext!
        $newSecretBankAccount = '990011223344';
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'vip_membership'])
            ->fillForm([
                'vip_wallet_discount_percent' => 12,
                'vip_receiving_bank_code' => 'MB',
                'vip_receiving_bank_account' => $newSecretBankAccount,
                'vip_receiving_bank_name' => 'CTY VIP MOI',
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $freshVip = AppSetting::current(fresh: true);
        $this->assertSame(12, $freshVip->effectiveVipWalletDiscountPercent());
        $this->assertSame($newSecretBankAccount, $freshVip->decryptedVipReceivingBankAccount());

        $vipAudit = AdminAuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString($newSecretBankAccount, json_encode($vipAudit->new_values_json, JSON_THROW_ON_ERROR));

        // 4) Save promotions_missions (tests bidirectional day_1..day_7 <-> 7-int list mapping)
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'promotions_missions'])
            ->fillForm([
                'missions_daily_budget_vnd' => 350_000,
                'checkin_streak_rewards' => [
                    'day_1' => 100,
                    'day_2' => 200,
                    'day_3' => 300,
                    'day_4' => 400,
                    'day_5' => 500,
                    'day_6' => 600,
                    'day_7' => 1_500,
                ],
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $this->assertSame([100, 200, 300, 400, 500, 600, 1_500], AppSetting::current(fresh: true)->effectiveCheckinStreakRewards());

        // 5) Reset vip_membership preserves encrypted bank account and records settings.reset audit log
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'vip_membership'])
            ->callAction('resetSectionDefaults')
            ->assertHasNoActionErrors();

        $afterReset = AppSetting::current(fresh: true);
        $this->assertSame(10, $afterReset->effectiveVipWalletDiscountPercent());
        $this->assertSame($newSecretBankAccount, $afterReset->decryptedVipReceivingBankAccount());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'settings.reset']);
    }

    public function test_filament_operational_resources_actions_across_referrals_commissions_vip_subscriptions_audit_logs_withdrawals_and_users(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->travelTo('2026-12-10 10:00:00');

        $referrer = User::factory()->create([
            'bank_code' => 'VCB',
            'bank_account_number' => '8888777766',
            'bank_account_name' => 'NGUYEN REF ADMIN',
        ]);
        $referee = User::factory()->create([
            'bank_code' => 'VCB',
            'bank_account_number' => '8888777766',
            'bank_account_name' => 'TRAN COLLIDE ADMIN',
        ]);

        // 1) ReferralResource: List, View, approveFlagged, toggleFreezeReferrer, rejectFraud
        $flaggedReferral = Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
            'fraud_score' => 60,
            'risk_flags_json' => ['same_bank_account'],
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListReferrals::class)
            ->assertCanSeeTableRecords([$flaggedReferral]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewReferral::class, ['record' => $flaggedReferral->getKey()])
            ->callAction('approveFlagged', data: [
                'confirmation_password' => 'password',
                'note' => 'Đã xác minh người dùng thật',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(Referral::FRAUD_CLEAN, $flaggedReferral->fresh()->fraud_status);

        // Freeze referrer from ViewReferral (reuses AdminStepUp grace window!)
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewReferral::class, ['record' => $flaggedReferral->getKey()])
            ->callAction('toggleFreezeReferrer', data: ['reason' => 'Đóng băng test từ ReferralResource'])
            ->assertHasNoActionErrors();

        $this->assertTrue($referrer->fresh()->isReferralFrozen());

        // Unfreeze back for commission test
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewReferral::class, ['record' => $flaggedReferral->getKey()])
            ->callAction('toggleFreezeReferrer', data: ['reason' => 'Mở băng test từ ReferralResource'])
            ->assertHasNoActionErrors();

        $this->assertFalse($referrer->fresh()->isReferralFrozen());

        // 2) ReferralCommissionResource: List, View, releaseMatured header action, reverseCommission action
        $order = CashbackOrder::query()->create([
            'unique_item_key' => 'ADM-COMM:1:nomodel',
            'user_id' => $referee->id,
            'order_id' => 'ADM-COMM',
            'item_id' => '1',
            'item_name' => 'Admin Comm Item',
            'shopee_status' => 'Hoàn thành',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'has_clawback' => false,
            'order_amount_vnd' => 500_000,
            'net_commission_vnd' => 100_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 70_000,
            'unlocked_amount_vnd' => 70_000,
        ]);
        $commission = ReferralCommission::query()->create([
            'idempotency_key' => "ref_order:{$order->id}",
            'referral_id' => $flaggedReferral->id,
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $order->id,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 5,
            'base_amount_vnd' => 100_000,
            'raw_commission_vnd' => 5_000,
            'commission_vnd' => 5_000,
            'status' => ReferralCommission::STATUS_HOLDING,
            'hold_until' => now()->subMinute(),
        ]);
        app(WalletService::class)->addReferralPending($referrer, 5_000, $commission, 'Seed pending ref comm');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListReferralCommissions::class)
            ->assertCanSeeTableRecords([$commission])
            ->callAction('releaseMatured', data: [])
            ->assertHasNoActionErrors();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewReferralCommission::class, ['record' => $commission->getKey()])
            ->callAction('reverseCommission', data: ['reason' => 'Thu hồi hoa hồng từ Filament'])
            ->assertHasNoActionErrors();

        $this->assertSame(ReferralCommission::STATUS_REVERSED, $commission->fresh()->status);

        // Reject referral as fraud
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewReferral::class, ['record' => $flaggedReferral->getKey()])
            ->callAction('rejectFraud', data: ['reason' => 'Từ chối gian lận STK trùng'])
            ->assertHasNoActionErrors();

        $this->assertSame(Referral::STATUS_REJECTED_FRAUD, $flaggedReferral->fresh()->status);

        // 3) VipSubscriptionResource: approveVietQr, rejectVietQr, grantTrialDays (separate buyers per max-1-pending rule)
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $vipBuyerApprove = User::factory()->create();
        $vipBuyerReject = User::factory()->create();
        $pendingApprove = app(VipService::class)->createVietQrOrder($vipBuyerApprove, $vipThang, 'adm-vip-approve-1');
        $pendingReject = app(VipService::class)->createVietQrOrder($vipBuyerReject, $vipThang, 'adm-vip-reject-1');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListVipSubscriptions::class)
            ->assertCanSeeTableRecords([$pendingApprove, $pendingReject])
            ->callAction('grantTrialDays', data: [
                'user_id' => $vipBuyerApprove->id,
                'days' => 5,
                'reason' => 'Tặng dùng thử CSKH',
            ])
            ->assertHasNoActionErrors();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewVipSubscription::class, ['record' => $pendingApprove->getKey()])
            ->callAction(TestAction::make('approveVietQr')->schemaComponent('vip-payment-evidence', schema: 'infolist'), data: ['note' => 'Đã khớp sao kê'])
            ->assertHasNoActionErrors();

        $this->assertSame(VipSubscription::STATUS_ACTIVE, $pendingApprove->fresh()->status);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewVipSubscription::class, ['record' => $pendingReject->getKey()])
            ->callAction(TestAction::make('rejectVietQr')->schemaComponent('vip-payment-evidence', schema: 'infolist'), data: ['reason' => 'Khách không chuyển khoản'])
            ->assertHasNoActionErrors();

        $this->assertSame(VipSubscription::STATUS_REJECTED, $pendingReject->fresh()->status);

        // 4) WithdrawalsTable: renders risk badges & executes toggleFreezeReferrer action
        $withdrawal = Withdrawal::query()->create([
            'user_id' => $referrer->id,
            'amount_vnd' => 50_000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50_000,
            'bank_code' => 'VCB',
            'bank_account_number' => '8888777766',
            'bank_account_name' => 'NGUYEN REF ADMIN',
            'transfer_code' => 'RT8888777766',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->assertCanSeeTableRecords([$withdrawal])
            ->assertSee('Trùng tài khoản ngân hàng')
            ->callAction(TestAction::make('toggleFreezeReferrer')->table($withdrawal), data: [
                'reason' => 'Đóng băng từ bảng rút tiền',
            ])
            ->assertHasNoActionErrors();

        $this->assertTrue($referrer->fresh()->isReferralFrozen());

        // 5) EditUser: tier override & unfreeze writes AdminAuditLog
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $referrer->getKey()])
            ->fillForm([
                'confirmation_password' => 'password',
                'referral_tier' => ReferralCommission::TIER_GOLD,
                'referral_frozen' => false,
                'referral_moderation_reason' => 'Nâng hạng KOC đối tác & mở băng',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $referrer->refresh();
        $this->assertSame(ReferralCommission::TIER_GOLD, $referrer->referral_tier);
        $this->assertFalse($referrer->isReferralFrozen());
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'referral.tier_overridden',
            'subject_id' => $referrer->id,
        ]);

        // 6) AdminAuditLogResource: strictly read-only, renders list & view
        $this->assertFalse(AdminAuditLogResource::canCreate());
        $this->assertFalse(AdminAuditLogResource::canDeleteAny());
        $latestAudit = AdminAuditLog::query()->latest('id')->firstOrFail();
        $this->assertFalse(AdminAuditLogResource::canEdit($latestAudit));
        $this->assertFalse(AdminAuditLogResource::canDelete($latestAudit));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListAdminAuditLogs::class)
            ->assertCanSeeTableRecords([$latestAudit]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewAdminAuditLog::class, ['record' => $latestAudit->getKey()])
            ->assertOk();
    }

    public function test_filament_crud_resources_vip_plans_promo_codes_flash_campaigns_and_missions_create_edit_delete_and_audit(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        // 1) VipPlanResource CRUD + cache flush + audit log
        Cache::put(VipService::CACHE_PLANS_KEY, 'warm', 300);

        Livewire::actingAs($this->admin, 'admin')
            ->test(CreateVipPlan::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'name' => 'VIP Siêu Tốc',
                'slug' => 'vip-sieu-toc',
                'duration_days' => 60,
                'price_vnd' => 79_000,
                'cashback_boost_percent' => 7,
                'monthly_boost_cap_vnd' => 150_000,
                'zero_withdrawal_fee' => true,
                'is_active' => true,
                'sort_order' => 10,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = VipPlan::query()->where('slug', 'vip-sieu-toc')->firstOrFail();
        $this->assertFalse(Cache::has(VipService::CACHE_PLANS_KEY));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'vip_plan.created', 'subject_id' => $plan->id]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListVipPlans::class)
            ->assertCanSeeTableRecords([$plan]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditVipPlan::class, ['record' => $plan->getKey()])
            ->fillForm(['confirmation_password' => 'password', 'price_vnd' => 85_000])
            ->call('save')
            ->assertHasNoFormErrors()
            ->callAction(DeleteAction::class)
            ->assertHasNoActionErrors();

        $this->assertModelMissing($plan);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'vip_plan.updated', 'subject_id' => $plan->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'vip_plan.deleted', 'subject_id' => $plan->id]);

        // 2) PromoCodeResource CRUD + uppercase normalization + audit log
        Livewire::actingAs($this->admin, 'admin')
            ->test(CreatePromoCode::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'code' => 'tet2027',
                'name' => 'Ưu đãi Tết 2027',
                'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
                'reward_value' => 6,
                'min_commission_vnd' => 0,
                'ticket_ttl_hours' => 48,
                'max_uses_per_user' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $promo = PromoCode::query()->where('code', 'TET2027')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'promo_code.created', 'subject_id' => $promo->id]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListPromoCodes::class)
            ->searchTable($promo->name)
            ->assertCanSeeTableRecords([$promo])
            ->assertCanNotRenderTableColumn('name')
            ->assertCanNotRenderTableColumn('reward_type')
            ->assertTableColumnHasDescription('code', $promo->name, $promo)
            ->assertTableColumnHasDescription('reward_value', $promo->rewardTypeLabel(), $promo)
            ->toggleAllTableColumns()
            ->assertCanRenderTableColumn('name')
            ->assertCanRenderTableColumn('reward_type')
            ->assertTableColumnDoesNotHaveDescription('code', $promo->name, $promo)
            ->assertTableColumnDoesNotHaveDescription('reward_value', $promo->rewardTypeLabel(), $promo)
            ->searchTable($promo->code)
            ->assertCanSeeTableRecords([$promo]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditPromoCode::class, ['record' => $promo->getKey()])
            ->fillForm(['confirmation_password' => 'password', 'reward_value' => 8])
            ->call('save')
            ->assertHasNoFormErrors()
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertModelMissing($promo);

        // 3) FlashCampaignResource CRUD + cache flush + audit log
        Cache::put(PromoFlashService::CACHE_FLASH_KEY, 'warm', 300);

        Livewire::actingAs($this->admin, 'admin')
            ->test(CreateFlashCampaign::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'title' => 'Flash Sale Siêu Hội',
                'slug' => 'flash-sieu-hoi',
                'boost_percent' => 6,
                'max_bonus_per_order_vnd' => 40_000,
                'min_order_amount_vnd' => 100_000,
                'is_active' => true,
                'starts_at' => now()->subHour()->format('Y-m-d H:i:s'),
                'ends_at' => now()->addHours(6)->format('Y-m-d H:i:s'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $flash = FlashCampaign::query()->where('slug', 'flash-sieu-hoi')->firstOrFail();
        $this->assertFalse(Cache::has(PromoFlashService::CACHE_FLASH_KEY));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'flash_campaign.created', 'subject_id' => $flash->id]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListFlashCampaigns::class)
            ->assertCanSeeTableRecords([$flash]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditFlashCampaign::class, ['record' => $flash->getKey()])
            ->fillForm(['confirmation_password' => 'password', 'boost_percent' => 9])
            ->call('save')
            ->assertHasNoFormErrors()
            ->callAction(DeleteAction::class)
            ->assertHasNoActionErrors();

        $this->assertModelMissing($flash);

        // 4) MissionResource CRUD + audit log
        Livewire::actingAs($this->admin, 'admin')
            ->test(CreateMission::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'title' => 'Cài đặt tài khoản ngân hàng',
                'key' => 'setup-bank-crud',
                'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
                'target_count' => 1,
                'min_net_commission_vnd' => 0,
                'period' => Mission::PERIOD_ONCE,
                'reward_type' => Mission::REWARD_WALLET_BONUS,
                'reward_value' => 2_500,
                'boost_ticket_ttl_hours' => 24,
                'sort_order' => 9,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $mission = Mission::query()->where('key', 'setup-bank-crud')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'mission.created', 'subject_id' => $mission->id]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListMissions::class)
            ->assertCanSeeTableRecords([$mission])
            ->assertTableColumnFormattedStateSet('is_active', 'Đang kích hoạt', $mission)
            ->assertCanNotRenderTableColumn('sort_order')
            ->assertCanNotRenderTableColumn('reward_type')
            ->assertTableColumnHasDescription('reward_value', $mission->rewardTypeLabel(), $mission)
            ->toggleAllTableColumns()
            ->assertCanRenderTableColumn('sort_order')
            ->assertCanRenderTableColumn('reward_type')
            ->assertTableColumnDoesNotHaveDescription('reward_value', $mission->rewardTypeLabel(), $mission)
            ->sortTable('sort_order', 'desc')
            ->assertCanSeeTableRecords([$mission]);

        $mission->update(['is_active' => false]);
        Livewire::actingAs($this->admin, 'admin')
            ->test(ListMissions::class)
            ->assertTableColumnFormattedStateSet('is_active', 'Tạm tắt', $mission)
            ->assertCanSeeTableRecords([$mission]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditMission::class, ['record' => $mission->getKey()])
            ->fillForm(['confirmation_password' => 'password', 'reward_value' => 3_500])
            ->call('save')
            ->assertHasNoFormErrors()
            ->callAction(DeleteAction::class)
            ->assertHasNoActionErrors();

        $this->assertModelMissing($mission);
    }

    public function test_clawback_zeroes_order_boost_amount_so_executive_pnl_reports_zero_net_cost_without_double_subtraction(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-16 10:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);

        $buyer = User::factory()->create();
        $vipThang = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        VipSubscription::query()->create([
            'user_id' => $buyer->id,
            'vip_plan_id' => $vipThang->id,
            'idempotency_key' => 'pnl-clawback-vip',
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
        $makeRow = static fn (string $status, int $netComm): array => [
            'filename' => 'clawback_pnl.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => [[
                'line_number' => 2,
                'order_id' => 'ORD-PNL-CLAWBACK',
                'item_id' => '6001',
                'model_id' => '',
                'unique_item_key' => 'ORD-PNL-CLAWBACK:6001:nomodel',
                'item_name' => 'Clawback PNL Item',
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
                'ordered_at' => now()->format('Y-m-d H:i:s'),
                'raw_row' => ['order_id' => 'ORD-PNL-CLAWBACK'],
            ]],
        ];

        // 1) Auto-unlock order: 70,000 base + 5,000 VIP boost = 75,000 paid
        $importService->commitParsed($makeRow('Hoàn thành', 100_000), $this->admin);
        $order = CashbackOrder::query()->where('order_id', 'ORD-PNL-CLAWBACK')->firstOrFail();
        $this->assertSame(5_000, $order->boost_amount_vnd);

        // 2) Full clawback: zeroes boost_amount_vnd & cashback_amount_vnd; executive P&L shows 0 cost & 0 profit (not inflated!)
        $importService->commitParsed($makeRow('Đã hủy', 0), $this->admin);
        $order->refresh();

        $this->assertSame(CashbackOrder::PAYOUT_CLAWBACK, $order->payout_status);
        $this->assertSame(0, $order->boost_amount_vnd);
        $this->assertSame(0, $order->cashback_amount_vnd);

        $pnl = app(ExecutiveProfitService::class)->report(now()->startOfDay(), now()->endOfDay())['pnl'];
        $this->assertSame(0, $pnl['shopee_net_commission_vnd']);
        $this->assertSame(0, $pnl['buyer_base_cashback_vnd']);
        $this->assertSame(0, $pnl['buyer_boost_cost_vnd']);
        $this->assertSame(70_000, $pnl['clawbacks_recovered_vnd']);
        $this->assertSame(0, $pnl['total_incentive_cost_vnd']);
        $this->assertSame(0, $pnl['net_platform_profit_vnd']);
    }

    public function test_withdrawals_table_batches_risk_queries_without_n_plus_one_for_fifteen_distinct_users(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        // Seed 15 distinct users with pending withdrawals (including some with referrals & frozen flags)
        $referrer = User::factory()->create();
        for ($i = 1; $i <= 15; $i++) {
            $user = User::factory()->create([
                'bank_code' => 'VCB',
                'bank_account_number' => sprintf('10000000%04d', $i),
                'bank_account_name' => "USER {$i}",
                'referral_frozen' => $i === 1,
            ]);

            if ($i <= 5) {
                $user->forceFill(['referred_by_user_id' => $referrer->id])->save();
                Referral::query()->create([
                    'referrer_id' => $referrer->id,
                    'referred_user_id' => $user->id,
                    'referral_code_used' => $referrer->referral_code,
                    'source' => 'web',
                    'status' => Referral::STATUS_REGISTERED,
                    'fraud_status' => $i === 2 ? Referral::FRAUD_FLAGGED : Referral::FRAUD_CLEAN,
                    'risk_flags_json' => $i === 2 ? ['same_bank_account'] : [],
                ]);
            }

            Withdrawal::query()->create([
                'user_id' => $user->id,
                'amount_vnd' => 50_000,
                'fee_vnd' => 0,
                'net_amount_vnd' => 50_000,
                'bank_code' => 'VCB',
                'bank_account_number' => sprintf('10000000%04d', $i),
                'bank_account_name' => "USER {$i}",
                'transfer_code' => sprintf('RTNPLUS1%04d', $i),
                'status' => Withdrawal::STATUS_PENDING,
            ]);
        }

        // Test with referral enabled (exercises full batched risk summaries)
        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => true]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->assertOk();

        $queriesEnabled = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThan(35, count($queriesEnabled), 'WithdrawalsTable must batch risk queries (expected < 35 queries for 15 users, not 150+).');

        // Also test with referral disabled
        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => false]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->assertOk();

        $queriesDisabled = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThan(35, count($queriesDisabled), 'WithdrawalsTable must remain bounded when referral is disabled.');
    }

    public function test_executive_profit_separates_monotone_funnels_excludes_admin_liability_and_matches_pnl_summary(): void
    {
        $this->travelTo('2026-12-16 12:00:00');

        // Admin holds huge balances -> MUST be excluded from liability monitor
        $this->admin->forceFill([
            'available_balance' => 50_000_000,
            'pending_balance' => 10_000_000,
        ])->save();

        // Regular members hold 120k available & 30k pending
        $memberA = User::factory()->create([
            'available_balance' => 120_000,
            'pending_balance' => 30_000,
            'created_at' => now()->subHours(5),
        ]);
        $memberB = User::factory()->create([
            'available_balance' => 0,
            'pending_balance' => 0,
            'created_at' => now()->subHours(4),
        ]);

        // Stress-test funnel monotonicity: fewer page_views than clicks/orders, multiple orders per user
        DB::table('analytics_daily')->insert([
            'period' => '2026-12-16',
            'metric' => 'page_view',
            'dimension' => 'home',
            'count' => 1,
        ]);

        for ($i = 1; $i <= 5; $i++) {
            ReferralClick::query()->create([
                'referrer_id' => $memberA->id,
                'referral_code' => $memberA->referral_code,
                'landing_path' => '/',
                'created_at' => now()->subHours(3),
            ]);
            CashbackOrder::query()->create([
                'unique_item_key' => "MONO-{$i}:1:nomodel",
                'user_id' => $memberA->id,
                'order_id' => "MONO-{$i}",
                'item_id' => (string) $i,
                'item_name' => "Mono Item {$i}",
                'shopee_status' => 'Hoàn thành',
                'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
                'order_amount_vnd' => 200_000,
                'net_commission_vnd' => 20_000,
                'cashback_rate_percent' => 70,
                'cashback_amount_vnd' => 14_000,
                'unlocked_amount_vnd' => 14_000,
                'ordered_at' => now()->subHours(2),
            ]);
        }

        $memberB->forceFill(['referred_by_user_id' => $memberA->id])->save();
        Referral::query()->create([
            'referrer_id' => $memberA->id,
            'referred_user_id' => $memberB->id,
            'referral_code_used' => $memberA->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'qualified_at' => now()->subHour(),
            'created_at' => now()->subHours(2),
        ]);

        $service = app(ExecutiveProfitService::class);
        $start = now()->startOfDay();
        $end = now()->endOfDay();

        $report = $service->report($start, $end);
        $summary = $service->pnlSummary($start, $end);

        // 1) Admin balances strictly excluded from liability monitor
        $this->assertSame(120_000, $report['liability']['available_balance_vnd']);
        $this->assertSame(30_000, $report['liability']['pending_balance_vnd']);

        // 2) Separated core_funnel and referral_funnel rates are strictly bounded in [0.0, 100.0]
        $this->assertNotEmpty($report['core_funnel']['steps']);
        $this->assertNotEmpty($report['referral_funnel']['steps']);

        foreach (['core_funnel', 'referral_funnel'] as $funnelKey) {
            foreach ($report[$funnelKey]['steps'] as $step) {
                $rate = $step['conversion_rate_percent'];
                if ($rate !== null) {
                    $this->assertGreaterThanOrEqual(0.0, $rate, "{$funnelKey}.{$step['key']} rate must be >= 0.0");
                    $this->assertLessThanOrEqual(100.0, $rate, "{$funnelKey}.{$step['key']} rate must be <= 100.0");
                }
            }
        }

        // 3) Lightweight pnlSummary() matches full report()['pnl'] identically
        $this->assertSame($report['pnl'], $summary);
    }

    public function test_cascade_delete_guards_admin_step_up_and_monetization_settings_validation(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $member = User::factory()->create();

        // 1) Used PromoCode cannot be deleted (even with valid AdminStepUp password)
        $usedPromo = PromoCode::query()->create([
            'code' => 'USEDGUARD1',
            'name' => 'Used Promo',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 5_000,
            'used_count' => 1,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        PromoRedemption::query()->create([
            'promo_code_id' => $usedPromo->id,
            'user_id' => $member->id,
            'idempotency_key' => 'guard-promo-redemption-1',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_amount_vnd' => 5_000,
            'status' => PromoRedemption::STATUS_APPLIED,
            'created_at' => now(),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditPromoCode::class, ['record' => $usedPromo->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password']);
        $this->assertModelExists($usedPromo);

        // 2) Claimed Mission cannot be deleted
        $claimedMission = Mission::query()->create([
            'title' => 'Claimed Mission Guard',
            'key' => 'claimed-mission-guard',
            'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
            'target_count' => 1,
            'period' => Mission::PERIOD_ONCE,
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 2_000,
            'is_active' => true,
        ]);
        MissionClaim::query()->create([
            'mission_id' => $claimedMission->id,
            'user_id' => $member->id,
            'period_key' => 'once',
            'idempotency_key' => 'guard-mission-claim-1',
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 2_000,
            'claimed_at' => now(),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditMission::class, ['record' => $claimedMission->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password']);
        $this->assertModelExists($claimedMission);

        // 3) Used FlashCampaign (claimed_count > 0) cannot be deleted
        $usedFlash = FlashCampaign::query()->create([
            'title' => 'Used Flash Guard',
            'slug' => 'used-flash-guard',
            'boost_percent' => 5,
            'claimed_count' => 1,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(2),
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditFlashCampaign::class, ['record' => $usedFlash->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password']);
        $this->assertModelExists($usedFlash);

        // 4) Unused PromoCode / Mission / FlashCampaign delete REQUIRES AdminStepUp password (without prior grace session)
        session()->forget('admin_operational_reauth_at');
        $unusedPromo = PromoCode::query()->create([
            'code' => 'UNUSEDSTEPUP',
            'name' => 'Unused Promo',
            'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
            'reward_value' => 2_000,
            'used_count' => 0,
            'max_uses_per_user' => 1,
            'is_active' => true,
        ]);
        $unusedMission = Mission::query()->create([
            'title' => 'Unused Mission StepUp',
            'key' => 'unused-mission-stepup',
            'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
            'target_count' => 1,
            'period' => Mission::PERIOD_ONCE,
            'reward_type' => Mission::REWARD_WALLET_BONUS,
            'reward_value' => 2_000,
            'is_active' => true,
        ]);
        $unusedFlash = FlashCampaign::query()->create([
            'title' => 'Unused Flash StepUp',
            'slug' => 'unused-flash-stepup',
            'boost_percent' => 4,
            'claimed_count' => 0,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(2),
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditPromoCode::class, ['record' => $unusedPromo->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasActionErrors(['confirmation_password']);
        $this->assertModelExists($unusedPromo);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditMission::class, ['record' => $unusedMission->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasActionErrors(['confirmation_password']);
        $this->assertModelExists($unusedMission);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditFlashCampaign::class, ['record' => $unusedFlash->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasActionErrors(['confirmation_password']);
        $this->assertModelExists($unusedFlash);

        // 5) vip_vietqr_enabled = true rejected without receiving bank details
        $settings = AppSetting::current(fresh: true);
        $settings->applySectionPayload('vip_membership', [
            'vip_vietqr_enabled' => false,
            'vip_receiving_bank_code' => '',
            'vip_receiving_bank_name' => '',
        ]);
        // Clear encrypted receiving account as well
        $extra = is_array($settings->extra_settings) ? $settings->extra_settings : [];
        unset($extra['vip_receiving_bank_account_encrypted']);
        $settings->forceFill(['extra_settings' => $extra])->save();
        AppSetting::clearCache();

        try {
            AppSetting::current(fresh: true)->applySectionPayload('vip_membership', [
                'vip_vietqr_enabled' => true,
            ]);
            $this->fail('Expected ValidationException when enabling VietQR without receiving bank details.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.vip_vietqr_enabled', $exception->errors());
        }

        // 6) Budget hierarchy missions_daily <= promo_daily <= promo_monthly enforced strictly
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 500_000,
            'promo_monthly_budget_vnd' => 5_000_000,
        ]);

        try {
            AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
                'missions_daily_budget_vnd' => 600_000,
            ]);
            $this->fail('Expected ValidationException when missions_daily_budget_vnd > promo_daily_budget_vnd.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.missions_daily_budget_vnd', $exception->errors());
        }

        try {
            AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
                'promo_daily_budget_vnd' => 6_000_000,
                'promo_monthly_budget_vnd' => 5_000_000,
            ]);
            $this->fail('Expected ValidationException when promo_daily_budget_vnd > promo_monthly_budget_vnd.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.promo_daily_budget_vnd', $exception->errors());
        }
    }
}

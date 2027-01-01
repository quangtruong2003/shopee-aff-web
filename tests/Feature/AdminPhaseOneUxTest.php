<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminSettings;
use App\Filament\Pages\OperationsDashboard;
use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use App\Services\AdminOverviewService;
use App\Support\AdminInitialsAvatarProvider;
use App\Support\AdminPreferences;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class AdminPhaseOneUxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::current(fresh: true);

        $this->admin = User::factory()->create([
            'name' => 'Admin QA',
            'email' => 'phase-one-admin@example.test',
            'referral_code' => 'PH1ADMN01',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van Thanh',
            'email' => 'phase-one-member@example.test',
            'referral_code' => 'PH1MEMBER',
            'is_admin' => false,
            'available_balance' => 300000,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400009999',
            'bank_account_name' => 'NGUYEN VAN THANH',
        ]);
    }

    public function test_cashback_navigation_badges_count_owner_order_groups_without_hydrating_orders(): void
    {
        AdminNavigationBadgeService::flush();
        $zero = [
            'all' => 0,
            'pending' => 0,
            'ready' => 0,
            'confirmed' => 0,
            'review' => 0,
            'clawback' => 0,
            'unattributed' => 0,
        ];
        $this->assertSame($zero, AdminNavigationBadgeService::cashbackOrderTabCounts());

        $other = User::factory()->create();
        $this->makeOrder('GROUP-A-READY-1', 'SHARED-ORDER', '1', $this->member->id, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('GROUP-A-READY-2', 'SHARED-ORDER', '2', $this->member->id, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('GROUP-A-CLAW', 'SHARED-ORDER', '3', $this->member->id, CashbackOrder::PAYOUT_CLAWBACK, ['has_clawback' => true]);
        $this->makeOrder('GROUP-B-PENDING', 'SHARED-ORDER', '4', $other->id, CashbackOrder::PAYOUT_PENDING);
        $this->makeOrder('GROUP-B-UNLOCKED', 'SHARED-ORDER', '5', $other->id, CashbackOrder::PAYOUT_UNLOCKED);
        $this->makeOrder('UNOWNED-REVIEW', 'SHARED-ORDER', '6', null, CashbackOrder::PAYOUT_PENDING, ['attribution_review' => true]);
        $unowned = $this->makeOrder('UNOWNED-READY', 'SHARED-ORDER', '7', null, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('CANCELLED-ONLY', 'OTHER-ORDER', '8', $this->member->id, CashbackOrder::PAYOUT_CANCELLED);

        $hydrated = 0;
        Event::listen('eloquent.retrieved: '.CashbackOrder::class, function () use (&$hydrated): void {
            $hydrated++;
        });

        AdminNavigationBadgeService::flush();
        $expected = [
            'all' => 5,
            'pending' => 2,
            'ready' => 2,
            'confirmed' => 1,
            'review' => 1,
            'clawback' => 1,
            'unattributed' => 2,
        ];
        $this->assertSame($expected, AdminNavigationBadgeService::cashbackOrderTabCounts());
        $this->assertSame(0, $hydrated, 'Badge aggregates must not hydrate cashback-order models.');

        // A fresh request receives the same cached totals.
        $this->app->forgetInstance(AdminNavigationBadgeService::class);
        $this->assertSame($expected, AdminNavigationBadgeService::cashbackOrderTabCounts());

        // Normal model changes still invalidate the existing badge cache.
        $unowned->update(['payout_status' => CashbackOrder::PAYOUT_CANCELLED]);
        $expected['ready'] = 1;
        $this->assertSame($expected, AdminNavigationBadgeService::cashbackOrderTabCounts());
        $this->assertSame(1, AdminNavigationBadgeService::readyCashbackOrdersCount());
    }

    public function test_dashboard_aggregates_work_with_matching_scope_and_clear_counts(): void
    {
        $this->freezeTime();
        $this->actingAsVerifiedAdmin($this->admin);

        $oldest = $this->makeWithdrawal('WD-OLDEST', 400000, 2000, now()->subHours(5));
        $second = $this->makeWithdrawal('WD-SECOND', 350000, 2000, now()->subHours(3));
        $third = $this->makeWithdrawal('WD-THIRD', 500000, 4000, now()->subHour());
        $this->makeWithdrawal('WD-PAID', 200000, 2000, now()->subDays(2), Withdrawal::STATUS_PAID);

        $this->makeOrder('G1-READY', 'ORD-G1', '1', $this->member->id, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('G1-CLAW', 'ORD-G1', '2', $this->member->id, CashbackOrder::PAYOUT_CLAWBACK, ['has_clawback' => true]);
        $this->makeOrder('G2-READY-1', 'ORD-G2', '3', $this->member->id, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('G2-READY-2', 'ORD-G2', '4', $this->member->id, CashbackOrder::PAYOUT_READY);
        $this->makeOrder('G3-REVIEW', 'ORD-G3', '5', null, CashbackOrder::PAYOUT_PENDING, ['attribution_review' => true]);
        $this->makeOrder('G4-PENDING', 'ORD-G4', '6', $this->member->id, CashbackOrder::PAYOUT_PENDING);

        $this->makePrivacyRequest('access', 'received', now()->subDay());
        $this->makePrivacyRequest('correct', 'reviewing', now()->addDays(3));
        $closed = $this->makePrivacyRequest('erase', 'closed', now()->subDay());
        $closed->forceFill(['closed_at' => now()->subHour()])->save();

        $service = app(AdminOverviewService::class);

        $withdrawals = $service->withdrawalsWork();
        $this->assertTrue($withdrawals['accessible']);
        $this->assertSame(3, $withdrawals['pending']);
        $this->assertSame(1250000, $withdrawals['gross']);
        $this->assertSame(8000, $withdrawals['fee']);
        $this->assertSame(1242000, $withdrawals['net']);
        $this->assertSame('WD-OLDEST', $withdrawals['oldest'][0]['transfer_code']);
        $this->assertCount(3, $withdrawals['oldest']);
        $this->assertStringContainsString('tab=pending', $withdrawals['pendingUrl']);
        $this->assertStringContainsString('from=overview', $withdrawals['pendingUrl']);
        $this->assertStringContainsString('tab=all', $withdrawals['allUrl']);

        $orders = $service->ordersWork();
        $this->assertSame(2, $orders['ready']);
        $this->assertSame(1, $orders['review']);
        $this->assertSame(1, $orders['clawback']);
        $this->assertSame(1, $orders['clawback_overlap_ready']);
        $this->assertNotSame($orders['ready'], $orders['ready_products']);
        $this->assertSame(4, $orders['ready_products']);
        $this->assertSame(2, $orders['clawback_products']);
        $this->assertStringContainsString('tab=ready', $orders['urls']['ready']);
        $this->assertStringContainsString('tab=review', $orders['urls']['review']);
        $this->assertStringContainsString('tab=clawback', $orders['urls']['clawback']);
        $this->assertStringContainsString('from=overview', $orders['urls']['ready']);

        $privacy = $service->privacyWork();
        $this->assertSame(2, $privacy['open']);
        $this->assertSame(1, $privacy['overdue']);
        $this->assertStringContainsString('tab=open', $privacy['openUrl']);
        $this->assertStringContainsString('tab=overdue', $privacy['overdueUrl']);
        $this->assertStringContainsString('from=overview', $privacy['overdueUrl']);

        // Order groups sharing the same owner order id cover both ready and clawback without double-counting tabs as total.
        $this->assertSame([
            'all' => 4,
            'pending' => 2,
            'ready' => 2,
            'confirmed' => 0,
            'review' => 1,
            'clawback' => 1,
            'unattributed' => 1,
        ], AdminNavigationBadgeService::cashbackOrderTabCounts());

        $this->assertSame([
            'all' => 4,
            'pending' => 3,
            'paid' => 1,
            'rejected' => 0,
        ], AdminNavigationBadgeService::withdrawalTabCounts());

        $this->assertSame($oldest->id, $withdrawals['oldest'][0]['id']);
        $this->assertSame($second->id, $withdrawals['oldest'][1]['id']);
        $this->assertSame($third->id, $withdrawals['oldest'][2]['id']);

        // Monetization section stays hidden while both features are disabled and empty.
        $this->assertFalse($service->monetizationWork()['visible']);
    }

    public function test_withdrawals_oldest_panel_caps_six_while_summary_covers_all_pending(): void
    {
        $this->freezeTime();
        $this->actingAsVerifiedAdmin($this->admin);

        $codes = [];
        foreach (range(1, 7) as $index) {
            $codes[$index] = 'WD-CAP-'.$index;
            $this->makeWithdrawal($codes[$index], $index * 100000, 0, now()->subHours(10 - $index));
        }

        $withdrawals = app(AdminOverviewService::class)->withdrawalsWork();

        $this->assertSame(7, $withdrawals['pending']);
        $this->assertSame(2800000, $withdrawals['gross']);
        $this->assertCount(6, $withdrawals['oldest']);
        $this->assertSame($codes[1], $withdrawals['oldest'][0]['transfer_code']);
        $this->assertSame($codes[6], $withdrawals['oldest'][5]['transfer_code']);
        $this->assertNotContains($codes[7], array_column($withdrawals['oldest'], 'transfer_code'));
    }

    public function test_vip_and_referral_tabs_split_filters_and_union_counts(): void
    {
        $plan = VipPlan::create([
            'slug' => 'fixture-vip',
            'name' => 'VIP Fixture',
            'duration_days' => 30,
            'price_vnd' => 99000,
            'cashback_boost_percent' => 5,
            'monthly_boost_cap_vnd' => 50000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $vip1 = VipSubscription::create([
            'user_id' => $this->member->id,
            'vip_plan_id' => $plan->id,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 50000,
            'idempotency_key' => 'vip-1',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 99000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 0,
            'transfer_code' => 'VIP-QR-1',
        ]);
        $vip2 = VipSubscription::create([
            'user_id' => $this->member->id,
            'vip_plan_id' => $plan->id,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 50000,
            'idempotency_key' => 'vip-2',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 99000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 0,
            'transfer_code' => 'VIP-QR-2',
        ]);
        VipSubscription::create([
            'user_id' => $this->member->id,
            'vip_plan_id' => $plan->id,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 50000,
            'idempotency_key' => 'vip-3',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_ACTIVE,
            'price_vnd' => 99000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 99000,
            'transfer_code' => 'VIP-QR-ACTIVE',
        ]);
        $vipWallet = VipSubscription::create([
            'user_id' => $this->member->id,
            'vip_plan_id' => $plan->id,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 50000,
            'idempotency_key' => 'vip-4',
            'payment_method' => VipSubscription::METHOD_WALLET,
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 99000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 0,
            'transfer_code' => 'VIP-WALLET',
        ]);

        $referred = User::factory()->count(4)->create();
        $fraudOnly = Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[0]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ]);
        $statusOnly = Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[1]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);
        $both = Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[2]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ]);
        $clean = Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[3]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        ReferralCommission::create([
            'idempotency_key' => 'holding-commission-1',
            'referral_id' => $clean->id,
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[3]->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => 1001,
            'amount_vnd' => 15000,
            'status' => ReferralCommission::STATUS_HOLDING,
        ]);

        $this->assertSame(['all' => 4, 'pending_vietqr' => 2], AdminNavigationBadgeService::vipTabCounts());
        $this->assertSame([
            'all' => 4,
            'fraud_flagged' => 2,
            'status_flagged' => 2,
            'flagged_any' => 3,
        ], AdminNavigationBadgeService::referralTabCounts());
        $this->assertSame(1, AdminNavigationBadgeService::holdingReferralCommissionsCount());

        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListVipSubscriptions::class)
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$vip1, $vip2, $vipWallet]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'pending_vietqr'])
            ->test(ListVipSubscriptions::class)
            ->assertSet('activeTab', 'pending_vietqr')
            ->assertCanSeeTableRecords([$vip1, $vip2])
            ->assertCanNotSeeTableRecords([$vipWallet]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'unknown-tab'])
            ->test(ListVipSubscriptions::class)
            ->assertSet('activeTab', 'all');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListVipSubscriptions::class)
            ->set('activeTab', 'pending_vietqr')
            ->filterTable('payment_method', VipSubscription::METHOD_WALLET)
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$vipWallet]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'flagged_any'])
            ->test(ListReferrals::class)
            ->assertSet('activeTab', 'flagged_any')
            ->assertCanSeeTableRecords([$fraudOnly, $statusOnly, $both])
            ->assertCanNotSeeTableRecords([$clean]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'fraud_flagged'])
            ->test(ListReferrals::class)
            ->assertSet('activeTab', 'fraud_flagged')
            ->assertCanSeeTableRecords([$fraudOnly, $both])
            ->assertCanNotSeeTableRecords([$statusOnly, $clean]);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'not-a-tab'])
            ->test(ListReferrals::class)
            ->assertSet('activeTab', 'all');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListReferrals::class)
            ->set('activeTab', 'flagged_any')
            ->filterTable('status', Referral::STATUS_QUALIFIED)
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$fraudOnly, $clean]);
    }

    public function test_overview_service_isolates_block_failures_and_retries_cleanly(): void
    {
        $this->freezeTime();
        $this->actingAsVerifiedAdmin($this->admin);

        $this->makeWithdrawal('WD-PARTIAL', 250000, 1000, now()->subHour());

        $failing = new class(app(AdminNavigationBadgeService::class)) extends AdminOverviewService
        {
            public function ordersWork(): array
            {
                throw new \RuntimeException('Simulated orders outage');
            }
        };

        $work = $failing->workData();
        $this->assertArrayHasKey('orders', $work['errors']);
        $this->assertNull($work['orders']);
        $this->assertIsArray($work['withdrawals']);
        $this->assertSame(1, $work['withdrawals']['pending']);
        $this->assertIsArray($work['privacy']);
        $this->assertIsArray($work['monetization']);

        $real = app(AdminOverviewService::class);
        $workPayload = $real->workData();
        $workPayload['withdrawals'] = null;
        $workPayload['errors']['withdrawals'] = 'Không tải được dữ liệu phần này.';
        $period = $real->periodData(30);

        $mock = Mockery::mock(AdminOverviewService::class);
        $mock->shouldReceive('workData')->andReturn($workPayload);
        $mock->shouldReceive('periodData')->andReturn($period);
        $mock->shouldReceive('sessionStatus')->andReturn($real->sessionStatus());
        $mock->shouldReceive('integrationsData')->andReturn($real->integrationsData());
        $mock->shouldReceive('lastImportData')->andReturn($real->lastImportData());
        $mock->shouldReceive('toolsData')->andReturn($real->toolsData());
        $mock->shouldReceive('serviceStatusRows')->andReturn($real->serviceStatusRows());
        $mock->shouldReceive('balanceData')->andReturn($real->balanceData());
        $mock->shouldReceive('quickAccessData')->andReturn($real->quickAccessData());
        $this->app->instance(AdminOverviewService::class, $mock);

        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(OperationsDashboard::class)
            ->assertSee('Không tải được lệnh rút chờ duyệt.')
            ->assertSee('Thử lại')
            ->assertSee('Chờ xác nhận hoa hồng')
            ->assertSee('Tổng quan vận hành');
    }

    public function test_operations_dashboard_renders_states_without_secrets_or_side_effects(): void
    {
        Http::preventStrayRequests();

        $this->actingAsVerifiedAdmin($this->admin);
        $this->freezeTime();

        $this->makeWithdrawal('WD-OVERVIEW-1', 400000, 2000, now()->subHours(5));
        $this->makeWithdrawal('WD-OVERVIEW-2', 350000, 2000, now()->subHours(3));
        $this->makeWithdrawal('WD-OVERVIEW-3', 500000, 4000, now()->subHour());
        $this->makeWithdrawal('WD-OVERVIEW-PAID', 200000, 2000, now()->subDays(2), Withdrawal::STATUS_PAID);

        $service = app(AdminOverviewService::class);

        $unconfigured = $service->sessionStatus();
        $this->assertSame('unconfigured', $unconfigured['state']);
        $this->assertSame('Chưa cấu hình phiên', $unconfigured['label']);

        $settings = AppSetting::current(fresh: true);
        $settings->saveShopeePortalCookie('SPC_SECRET=super-secret-cookie-value', [
            'status' => 'cookie_expired',
            'last_error_code' => 'SESSION_EXPIRED',
        ]);

        $reauth = $service->sessionStatus();
        $this->assertSame('reauth', $reauth['state']);
        $this->assertStringContainsString('hết hạn', $reauth['detail']);
        $this->assertStringNotContainsString('super-secret-cookie-value', json_encode($reauth));

        $settings->updateShopeePortalCookieMeta(['status' => 'timeout', 'last_error_code' => 'E_TEMP']);
        $this->assertSame('temp_error', $service->sessionStatus()['state']);
        $this->assertStringContainsString('(E_TEMP)', $service->sessionStatus()['detail']);

        $settings->updateShopeePortalCookieMeta(['status' => 'ready', 'last_error_code' => '']);
        $healthy = $service->sessionStatus();
        $this->assertSame('healthy', $healthy['state']);
        $this->assertSame('Đang hoạt động', $healthy['label']);

        $settings->updateShopeePortalCookieMeta(['status' => 'unverified', 'last_error_code' => '<script>alert(1)</script>']);
        $unknown = $service->sessionStatus();
        $this->assertSame('unknown', $unknown['state']);
        $this->assertStringNotContainsString('<script>', $unknown['detail']);
        $this->assertStringNotContainsString('super-secret-cookie-value', json_encode($unknown));

        // Dashboard reads only: no transactions, no status change, no outbound HTTP requests.
        $beforeTransactions = WalletTransaction::count();
        $beforeStatuses = Withdrawal::query()->pluck('status')->all();

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Tổng quan vận hành')
            ->assertSee('Việc cần xử lý')
            ->assertSee('1.250.000', false)
            ->assertSee('Trạng thái dịch vụ')
            ->assertSee('Số dư ví thành viên')
            ->assertDontSee('super-secret-cookie-value')
            ->assertDontSee('SPC_SECRET');

        $this->assertSame($beforeTransactions, WalletTransaction::count());
        $this->assertSame($beforeStatuses, Withdrawal::query()->pluck('status')->all());
        $this->assertSame('pending', Withdrawal::query()->firstOrFail()->status);
    }

    public function test_integrations_distinguish_configured_from_verified_and_hide_secrets(): void
    {
        $service = app(AdminOverviewService::class);

        $items = collect($service->integrationsData())->keyBy('key');
        $this->assertSame('Chưa cấu hình', $items['telegram']['status']);
        $this->assertSame('Chưa cấu hình', $items['shopee']['status']);
        $this->assertSame('Chưa cấu hình', $items['gmail']['status']);

        AppSetting::current(fresh: true)->forceFill([
            'telegram_bot_token' => '123456:fixture-secret-token',
            'telegram_bot_username' => 'ShopeeFixtureBot',
            'shopee_data_api_key' => 'fixture-shopee-api-key',
        ])->save();

        $items = collect($service->integrationsData())->keyBy('key');
        $this->assertSame('Đã cấu hình', $items['telegram']['status']);
        $this->assertStringContainsString('@ShopeeFixtureBot', $items['telegram']['note']);
        $this->assertStringNotContainsString('fixture-secret-token', json_encode($items['telegram']));
        $this->assertSame('Đã cấu hình', $items['shopee']['status']);
        $this->assertStringContainsString('chưa có lần đồng bộ', $items['shopee']['note']);
        $this->assertStringNotContainsString('fixture-shopee-api-key', json_encode($items['shopee']));

        AppSetting::current(fresh: true)->recordOrderSyncTelemetry('ok', 'shopee_data_api');
        $verified = collect($service->integrationsData())->keyBy('key')['shopee'];
        $this->assertSame('Đã kiểm tra', $verified['status']);
        $this->assertStringContainsString('Đồng bộ gần nhất', $verified['note']);

        AppSetting::current(fresh: true)->recordOrderSyncTelemetry('error', 'shopee_data_api', 'Raw error with secret', '<bad>');
        $errored = collect($service->integrationsData())->keyBy('key')['shopee'];
        $this->assertSame('Đã cấu hình · Lỗi đồng bộ', $errored['status']);
        $this->assertStringNotContainsString('Raw error with secret', $errored['note']);
        $this->assertStringNotContainsString('<bad>', $errored['note']);
    }

    public function test_overview_period_only_changes_period_metrics_and_normalizes_invalid_days(): void
    {
        $this->freezeTime();

        WalletTransaction::create([
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 150000,
            'balance_before' => 0,
            'balance_after' => 150000,
            'note' => 'unlock recent',
        ]);
        $older = WalletTransaction::create([
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 70000,
            'balance_before' => 0,
            'balance_after' => 70000,
            'note' => 'unlock older',
        ]);
        $older->forceFill(['created_at' => now()->subDays(15)])->saveQuietly();

        $recentLink = $this->makeConvertedLink(1, now()->subDays(2));
        $olderLink = $this->makeConvertedLink(2, now()->subDays(20));

        $service = app(AdminOverviewService::class);
        $seven = $service->periodData(7);
        $thirty = $service->periodData(30);

        $this->assertSame('7', $seven['range']);
        $this->assertCount(7, $seven['series']);
        $this->assertSame(150000, $seven['credited']);
        $this->assertSame(1, $seven['linkCount']);

        $this->assertSame('30', $thirty['range']);
        $this->assertCount(30, $thirty['series']);
        $this->assertSame(220000, $thirty['credited']);
        $this->assertSame(2, $thirty['linkCount']);

        $this->assertSame($seven['executiveProfitUrl'], $thirty['executiveProfitUrl']);
        $this->assertSame($seven['importUrl'], $thirty['importUrl']);
        $this->assertNotNull($recentLink->id);
        $this->assertNotNull($olderLink->id);

        $this->actingAsVerifiedAdmin($this->admin);

        $rangeLabel = now()->startOfDay()->subDays(13)->format('d/m').' – '.now()->format('d/m/Y');

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['days' => '14'])
            ->test(OperationsDashboard::class)
            ->assertSet('days', '14')
            ->assertSee($rangeLabel);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['days' => '999'])
            ->test(OperationsDashboard::class)
            ->assertSet('days', '30');
    }

    public function test_admin_settings_is_guarded_hidden_from_sidebar_and_writes_no_system_settings(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $panel = Filament::getPanel('admin');
        $menu = $panel->getUserMenuItems();

        $this->assertArrayHasKey('adminSettings', $menu);
        $this->assertArrayHasKey('accountSecurity', $menu);
        $this->assertArrayHasKey('systemSettings', $menu);
        $this->assertSame('Cài đặt admin', $menu['adminSettings']->getLabel());
        $this->assertSame('Bảo mật tài khoản', $menu['accountSecurity']->getLabel());
        $this->assertSame('Cài đặt hệ thống', $menu['systemSettings']->getLabel());

        $navLabels = collect(Filament::getNavigation())
            ->flatMap(fn ($group): array => collect($group->getItems())->map(
                fn ($item): string => $item->getLabel() instanceof Htmlable
                    ? strip_tags($item->getLabel()->toHtml())
                    : (string) $item->getLabel()
            )->all())
            ->values()
            ->all();

        $this->assertNotContains('Cài đặt admin', $navLabels);
        $this->assertFalse(AdminSettings::shouldRegisterNavigation());
        $this->assertTrue(AdminSettings::canAccess());

        $prefs = AdminPreferences::build();
        $this->assertSame('shopeeAdminPrefs:v1:admin:'.$this->admin->id, $prefs['storageKey']);
        $this->assertSame((string) $this->admin->id, (string) $prefs['adminId']);
        $this->assertSame('Admin QA', $prefs['adminName']);
        $entryKeys = array_column($prefs['entries'], 'key');
        $this->assertContains('overview', $entryKeys);
        $this->assertContains('admin-settings', $entryKeys);
        $this->assertContains('cashback-orders', $entryKeys);
        foreach ($prefs['entries'] as $entry) {
            $this->assertStringStartsWith('http', $entry['url']);
            $this->assertStringNotContainsString('login', $entry['path']);
            $this->assertStringNotContainsString('logout', $entry['path']);
        }

        $before = AppSetting::current(fresh: true)->getAttributes();
        ksort($before);

        $this->get('/admin/admin-settings')
            ->assertOk()
            ->assertSee('Cài đặt admin')
            ->assertSee('Các tùy chọn chỉ áp dụng trên trình duyệt này.')
            ->assertSee('Giao diện')
            ->assertSee('Điều hướng')
            ->assertSee('Bảng dữ liệu')
            ->assertSee('Xem trước')
            ->assertSee('Khôi phục mặc định');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Cài đặt admin')
            ->assertSee('Bảo mật tài khoản')
            ->assertSee('Cài đặt hệ thống');

        $after = AppSetting::current(fresh: true)->getAttributes();
        ksort($after);
        $this->assertSame($before, $after);

        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAsVerifiedAdmin($member)->get('/admin/admin-settings')->assertForbidden();

        auth('admin')->logout();
        $this->get('/admin/admin-settings')->assertRedirect();
    }

    public function test_safe_intended_admin_url_filters_forged_or_private_redirects(): void
    {
        $panelBase = rtrim(preg_replace('/\/admin\/?$/', '', rtrim(Filament::getUrl(), '/')) ?? '', '/');
        $adminUrl = $panelBase.'/admin';
        $scheme = parse_url($adminUrl, PHP_URL_SCHEME) ?: 'http';
        $host = parse_url($adminUrl, PHP_URL_HOST) ?: 'localhost';
        $port = parse_url($adminUrl, PHP_URL_PORT);
        $origin = $scheme.'://'.$host.($port !== null ? ':'.$port : '');
        $request = Request::create($origin.'/admin/login', 'GET');

        $this->assertSame(
            $origin.'/admin/withdrawals?tab=pending',
            AdminPreferences::safeIntendedAdminUrl('/admin/withdrawals?tab=pending', $request),
        );
        $this->assertSame(
            $origin.'/admin/withdrawals?tab=pending',
            AdminPreferences::safeIntendedAdminUrl($origin.'/admin/withdrawals?tab=pending', $request),
        );

        foreach ([
            'https://evil.test/admin/withdrawals',
            '//evil.test/admin/withdrawals',
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            '/admin/login',
            '/admin/logout',
            '/admin2/withdrawals',
            '/member/withdrawals',
            '/admin/withdrawals\\evil',
            "/admin/withdrawals\r\nX-Test: 1",
            $origin.'/admin/login',
            $origin.'/admin/logout',
            $origin.'/otheradmin',
            'http://user:pass@'.$host.'/admin/withdrawals',
            '',
            null,
        ] as $candidate) {
            $this->assertNull(
                AdminPreferences::safeIntendedAdminUrl($candidate, $request),
                'Expected rejected redirect: '.json_encode($candidate),
            );
        }
    }

    public function test_table_defaults_disable_session_persistence_and_use_shared_pagination(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        foreach (range(1, 26) as $index) {
            $this->makeConvertedLink($index, now()->subDays($index % 12));
        }

        $this->get('/admin/converted-links')
            ->assertOk()
            ->assertSee('Lịch sử đổi link');

        $component = Livewire::actingAs($this->admin, 'admin')->test(ListConvertedLinks::class);
        $table = $component->instance()->getTable();

        $this->assertSame([5, 10, 25, 50], $table->getPaginationPageOptions());
        $this->assertSame(10, $table->getDefaultPaginationPageOption());
        $this->assertFalse($table->persistsRecordsPerPageInSession());
        $this->assertFalse($table->persistsColumnsInSession());
        $this->assertSame(26, $table->getRecords()->total());
        $this->assertCount(10, $table->getRecords()->items());
        $this->assertSame(1, $table->getRecords()->currentPage());
    }

    public function test_shell_markup_avatar_provider_and_login_are_scoped(): void
    {
        $avatar = (new AdminInitialsAvatarProvider)->get($this->admin);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $avatar);
        $this->assertStringNotContainsString('ui-avatars.com', $avatar);
        $decoded = base64_decode(substr($avatar, strlen('data:image/svg+xml;base64,')), true);
        $this->assertIsString($decoded);
        $this->assertStringContainsString('AQ', $decoded);

        $this->actingAsVerifiedAdmin($this->admin);
        $this->get('/admin')
            ->assertOk()
            ->assertSee('window.__ADMIN_PREFS_RUNTIME', false)
            ->assertSee('data-admin-action="toggle-pin"', false)
            ->assertSee('data-admin-action="toggle-sidebar"', false)
            ->assertSee('data-admin-action="theme-menu"', false)
            ->assertSee('data-admin-sidebar-footer', false)
            ->assertSee('shopeeAdminPrefs:v1:admin:'.$this->admin->id)
            ->assertDontSee('ui-avatars.com');

        auth('admin')->logout();
        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee('window.__ADMIN_PREFS_RUNTIME', false)
            ->assertDontSee('data-admin-brand-box', false)
            ->assertDontSee('data-admin-sidebar-footer', false);
    }

    public function test_empty_work_state_collapses_to_single_panel_with_useful_links(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Không có việc đang chờ')
            ->assertSee('Xem tất cả lệnh rút');

        Livewire::actingAs($this->admin, 'admin')
            ->test(OperationsDashboard::class)
            ->assertSee('Không có việc đang chờ')
            ->assertSee('Xem tất cả lệnh rút');
    }

    public function test_monetization_overview_visibility_respects_flags_and_scope_links(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        AppSetting::current(fresh: true)->applySectionPayload('vip_membership', ['vip_enabled' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => true]);

        $plan = VipPlan::create([
            'slug' => 'visibility-vip',
            'name' => 'VIP Visibility',
            'duration_days' => 30,
            'price_vnd' => 99000,
            'cashback_boost_percent' => 5,
            'monthly_boost_cap_vnd' => 50000,
            'is_active' => true,
        ]);
        VipSubscription::create([
            'user_id' => $this->member->id,
            'vip_plan_id' => $plan->id,
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 50000,
            'idempotency_key' => 'visibility-vip-1',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 99000,
            'paid_amount_vnd' => 0,
        ]);

        $referred = User::factory()->count(2)->create();
        Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[0]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
        ]);
        Referral::create([
            'referrer_id' => $this->member->id,
            'referred_user_id' => $referred[1]->id,
            'referral_code_used' => $this->member->referral_code,
            'status' => Referral::STATUS_QUALIFIED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        $monetization = app(AdminOverviewService::class)->monetizationWork();

        $this->assertTrue($monetization['visible']);
        $this->assertTrue($monetization['vip']['visible']);
        $this->assertSame(1, $monetization['vip']['pending']);
        $this->assertStringContainsString('tab=pending_vietqr', $monetization['vip']['url']);
        $this->assertStringContainsString('from=overview', $monetization['vip']['url']);
        $this->assertTrue($monetization['referrals']['visible']);
        $this->assertSame(1, $monetization['referrals']['fraud_flagged']);
        $this->assertSame(0, $monetization['referrals']['status_flagged']);
        $this->assertSame(1, $monetization['referrals']['flagged_any']);
        $this->assertStringContainsString('tab=fraud_flagged', $monetization['referrals']['urls']['fraud_flagged']);
    }

    private function makeWithdrawal(
        string $transferCode,
        int $amount,
        int $fee,
        mixed $createdAt,
        string $status = Withdrawal::STATUS_PENDING,
    ): Withdrawal {
        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => $amount,
            'fee_vnd' => $fee,
            'net_amount_vnd' => $amount - $fee,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400009999',
            'bank_account_name' => 'NGUYEN VAN THANH',
            'transfer_code' => $transferCode,
            'status' => $status,
            'processed_by' => $status === Withdrawal::STATUS_PENDING ? null : $this->admin->id,
            'processed_at' => $status === Withdrawal::STATUS_PENDING ? null : now(),
        ]);
        $withdrawal->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

        return $withdrawal;
    }

    private function makeOrder(
        string $uniqueKey,
        string $orderId,
        string $itemId,
        ?int $userId,
        string $payoutStatus,
        array $extra = [],
    ): CashbackOrder {
        return CashbackOrder::create(array_merge([
            'unique_item_key' => $uniqueKey,
            'user_id' => $userId,
            'order_id' => $orderId,
            'item_id' => $itemId,
            'item_name' => 'Sản phẩm '.$uniqueKey,
            'shopee_status' => $payoutStatus === CashbackOrder::PAYOUT_PENDING ? 'Pending' : 'Completed',
            'payout_status' => $payoutStatus,
            'order_amount_vnd' => 200000,
            'cashback_amount_vnd' => 14000,
            'ordered_at' => now()->subDay(),
        ], $extra));
    }

    private function makePrivacyRequest(string $kind, string $status, mixed $dueAt): PrivacyRequest
    {
        return PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => $kind,
            'status' => $status,
            'message' => 'Fixture privacy request',
            'response_due_at' => $dueAt,
        ]);
    }

    private function makeConvertedLink(int $index, mixed $createdAt): ConvertedLink
    {
        $link = ConvertedLink::create([
            'user_id' => $this->member->id,
            'affiliate_id' => '17335480149',
            'country' => 'vn',
            'shop_id' => '123456789',
            'item_id' => '45364504028',
            'product_name' => 'Sản phẩm mẫu '.$index,
            'product_price_vnd' => 100000 + ($index * 1000),
            'raw_input' => 'https://shopee.vn/product/123456789/45364504028',
            'clean_landing_url' => 'https://shopee.vn/product/123456789/45364504028',
            'affiliate_link' => 'https://s.shopee.vn/fixture'.$index,
            'short_code' => sprintf('phtest%06d', $index),
            'shortlink_provider' => 'internal_go',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 50,
        ]);
        $link->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

        return $link;
    }
}

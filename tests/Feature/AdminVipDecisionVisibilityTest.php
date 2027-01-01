<?php

namespace Tests\Feature;

use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Filament\Resources\VipSubscriptions\Pages\ViewVipSubscription;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use Database\Seeders\MonetizationDefaultsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminVipDecisionVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_wallet_order_never_offers_manual_bank_decisions_but_pending_vietqr_does(): void
    {
        $this->seed(MonetizationDefaultsSeeder::class);
        $admin = User::factory()->create(['is_admin' => true]);
        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $pendingOrder = [
            'vip_plan_id' => $plan->getKey(),
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 50_000,
            'cashback_boost_percent_snapshot' => 0,
            'monthly_boost_cap_vnd_snapshot' => 0,
        ];
        $wallet = VipSubscription::query()->create($pendingOrder + [
            'idempotency_key' => 'visibility-wallet',
            'user_id' => User::factory()->create()->getKey(),
            'payment_method' => VipSubscription::METHOD_WALLET,
            'paid_amount_vnd' => 0,
            'discount_vnd' => 50_000,
        ]);
        $bank = VipSubscription::query()->create($pendingOrder + [
            'idempotency_key' => 'visibility-bank',
            'user_id' => User::factory()->create()->getKey(),
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'paid_amount_vnd' => 50_000,
        ]);

        $list = Livewire::actingAs($admin, 'admin')->test(ListVipSubscriptions::class);
        $walletDetail = Livewire::actingAs($admin, 'admin')->test(ViewVipSubscription::class, ['record' => $wallet->getKey()]);
        $bankDetail = Livewire::actingAs($admin, 'admin')->test(ViewVipSubscription::class, ['record' => $bank->getKey()]);

        $bankDetail->assertSeeInOrder(['Tiền thanh toán', 'Thanh toán qua', 'Mã VietQR', 'Duyệt VietQR', 'Từ chối VietQR']);
        foreach (['approveVietQr', 'rejectVietQr'] as $decision) {
            $list->assertActionHidden(TestAction::make($decision)->table($wallet))
                ->assertActionVisible(TestAction::make($decision)->table($bank));
            $walletDetail->assertActionDoesNotExist(TestAction::make($decision)->schemaComponent('vip-payment-evidence', schema: 'infolist'));
            $bankDetail->assertActionVisible(TestAction::make($decision)->schemaComponent('vip-payment-evidence', schema: 'infolist'));
        }
    }
}

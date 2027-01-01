<?php

namespace Tests\Feature;

use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\ReferralCommissions\Pages\ListReferralCommissions;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminFinancialListTaskOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_financial_column_order_prioritizes_decisions_without_changing_the_column_manager_contract(): void
    {
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
        $admin = User::factory()->create(['is_admin' => true]);

        $cases = [
            ListCashbackOrders::class => [
                ['group_image_url', 'order_id', 'item_name', 'payout_status', 'cashback_amount_vnd', 'user.name', 'shopee_status', 'shopee_item_status', 'commission_certainty', 'sync_source', 'attribution_review', 'has_clawback', 'gross_commission_vnd', 'shopee_commission_vnd', 'xtra_commission_vnd', 'mcn_fee_vnd', 'net_commission_vnd', 'cashback_rate_percent', 'boost_amount_vnd', 'ordered_at', 'last_synced_at', 'last_reconciled_checked_at'],
                ['shopee_item_status', 'commission_certainty', 'sync_source', 'attribution_review', 'has_clawback', 'gross_commission_vnd', 'shopee_commission_vnd', 'xtra_commission_vnd', 'mcn_fee_vnd', 'cashback_rate_percent', 'boost_amount_vnd', 'ordered_at', 'last_synced_at', 'last_reconciled_checked_at'],
                [],
            ],
            ListWithdrawals::class => [
                ['transfer_code', 'amount_vnd', 'net_amount_vnd', 'status', 'risk_badges', 'user.name', 'bank_code', 'fee_vnd', 'created_at', 'processed_at'],
                ['fee_vnd', 'processed_at'],
                [],
            ],
            ListVipSubscriptions::class => [
                ['user.name', 'paid_amount_vnd', 'status', 'transfer_code', 'payment_method', 'plan.name', 'cashback_boost_percent_snapshot', 'boost_used_this_month_vnd', 'starts_at', 'ends_at', 'created_at'],
                ['cashback_boost_percent_snapshot', 'boost_used_this_month_vnd', 'created_at'],
                ['starts_at'],
            ],
            ListReferrals::class => [
                ['referrer.name', 'referredUser.name', 'fraud_score', 'status', 'fraud_status', 'referral_code_used', 'source', 'qualified_at', 'created_at'],
                ['qualified_at'],
                [],
            ],
            ListReferralCommissions::class => [
                ['referrer.name', 'commission_vnd', 'status', 'hold_until', 'referredUser.name', 'source_type', 'tier_key', 'rate_percent', 'base_amount_vnd', 'margin_guardrail_applied', 'reversal_reason', 'created_at'],
                ['margin_guardrail_applied', 'reversal_reason', 'created_at'],
                [],
            ],
        ];

        foreach ($cases as $pageClass => [$expectedOrder, $defaultHidden, $defaultVisibleToggleable]) {
            $table = Livewire::actingAs($admin, 'admin')->test($pageClass)->instance()->getTable();
            $columns = $table->getColumns();
            $this->assertSame($expectedOrder, array_keys($columns), $pageClass);
            foreach ($columns as $name => $column) {
                $this->assertSame(in_array($name, $defaultHidden, true), $column->isToggledHiddenByDefault(), $name);
                $this->assertSame(in_array($name, [...$defaultHidden, ...$defaultVisibleToggleable], true), $column->isToggleable(), $name);
            }
        }
    }
}

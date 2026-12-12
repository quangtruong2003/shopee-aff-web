<?php

namespace Tests\Feature;

use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function order(User $user, string $key, array $overrides = []): CashbackOrder
    {
        return CashbackOrder::create(array_replace([
            'unique_item_key' => $user->id.':'.$key,
            'user_id' => $user->id,
            'order_id' => $key,
            'item_name' => 'Bình giữ nhiệt '.$key,
            'shopee_status' => 'Pending',
            'payout_status' => 'pending',
            'order_amount_vnd' => 100000,
            'cashback_amount_vnd' => 10000,
            'ordered_at' => now()->subDay(),
        ], $overrides));
    }

    private function ledger(User $user, CashbackOrder $item, string $type, string $bucket, int $amount): void
    {
        WalletTransaction::create([
            'user_id' => $user->id, 'reference_type' => $item->getMorphClass(), 'reference_id' => $item->id,
            'type' => $type, 'balance_bucket' => $bucket, 'amount_vnd' => $amount, 'balance_before' => 0, 'balance_after' => $amount,
        ]);
    }

    public function test_orders_group_products_before_pagination_and_scope_filters_to_owner(): void
    {
        $this->freezeTime();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->order($member, 'first', ['order_id' => 'MIXED', 'item_name' => 'Đèn bàn', 'cashback_amount_vnd' => 15000]);
        $this->order($member, 'second', ['order_id' => 'MIXED', 'payout_status' => 'unlocked', 'cashback_amount_vnd' => 25000, 'unlocked_amount_vnd' => 25000]);
        $this->order($other, 'foreign', ['order_id' => 'MIXED', 'item_name' => 'PRIVATE OTHER ITEM']);
        foreach (range(1, 10) as $i) {
            $this->order($member, 'EXTRA-'.$i, ['ordered_at' => now()->subDays(5 + $i)]);
        }
        $this->actingAs($member);
        $response = $this->get(route('orders.index'))->assertOk()->assertSee('11 đơn phù hợp')->assertSee('Nhiều trạng thái')->assertDontSee('PRIVATE OTHER ITEM');
        $this->assertCount(10, $response->viewData('orders'));
        $this->assertSame(12, $response->viewData('summary')['items']);
        $this->assertSame(11, $response->viewData('counts')['all']);
        $this->assertSame(11, $response->viewData('counts')['pending']);
        $this->assertSame(1, $response->viewData('counts')['unlocked']);
        $this->get(route('orders.index', ['page' => 2]))->assertOk()->assertSee('EXTRA-10')->assertDontSee('data-order-id="MIXED"', false);
        $this->get(route('orders.index', ['q' => 'den ban', 'status' => 'pending']))->assertOk()->assertSee('1 đơn phù hợp')->assertSee('40.000đ')->assertSee('Nhiều trạng thái');
        $this->get(route('orders.index', ['range' => '7']))->assertOk()->assertSee('2 đơn phù hợp');
        $this->get(route('orders.index', ['sort' => 'high']))->assertOk()->assertSeeInOrder(['data-order-id="MIXED"', 'data-order-id="EXTRA-1"'], false);
        $this->get(route('orders.show', ['order_id' => 'MIXED']))->assertOk()->assertSee('Đèn bàn')->assertSee('Bình giữ nhiệt second')->assertDontSee('PRIVATE OTHER ITEM');
    }

    public function test_summary_and_clawback_use_available_ledger_without_double_counting(): void
    {
        $member = User::factory()->create();
        $item = $this->order($member, 'CLAW', ['payout_status' => 'clawback', 'cashback_amount_vnd' => 25000, 'unlocked_amount_vnd' => 25000, 'has_clawback' => true]);
        $this->ledger($member, $item, 'unlock_to_available', 'pending', -35000);
        $this->ledger($member, $item, 'unlock_to_available', 'available', 35000);
        $this->ledger($member, $item, 'clawback_deduct', 'available', -10000);
        $this->order($member, 'PARTIAL', ['payout_status' => 'ready', 'cashback_amount_vnd' => 20000, 'unlocked_amount_vnd' => 5000]);
        $this->order($member, 'PENDING', ['cashback_amount_vnd' => 9000]);
        $this->actingAs($member);
        $response = $this->get(route('orders.index'))->assertOk();
        $summary = $response->viewData('summary');
        $this->assertSame(25000, $summary['net']);
        $this->assertSame(15000, $summary['ready']);
        $this->assertSame(9000, $summary['pending']);
        $this->assertTrue($summary['ledger_mismatch']);
        $this->get(route('orders.show', ['order_id' => 'CLAW']), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee('35.000đ')->assertSee('−10.000đ')->assertSee('25.000đ')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_export_rate_limit_is_independent_of_order_reads(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);
        for ($i = 0; $i < 6; $i++) {
            $this->get(route('orders.index'))->assertOk();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->get(route('orders.export'))->assertOk()->assertDownload('don-hang-hoan-tien.csv');
        }
        $this->get(route('orders.export'))->assertTooManyRequests();
        $this->get(route('orders.index'))->assertOk();
    }

    public function test_export_is_scoped_and_formula_safe_and_detail_requires_ownership(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->order($member, 'MINE', ['item_name' => '=1+1', 'raw_row_json' => ['secret' => 'DO NOT EXPORT']]);
        $this->order($other, 'SECRET', ['item_name' => 'PRIVATE OTHER ITEM']);
        $this->get(route('orders.export'))->assertRedirect(route('login'));
        $this->get(route('orders.show', ['order_id' => 'MINE']))->assertRedirect(route('login'));
        $this->actingAs($member)->get(route('orders.show', ['order_id' => 'SECRET']))->assertNotFound();
        $response = $this->get(route('orders.export'))->assertOk()->assertDownload('don-hang-hoan-tien.csv')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString('MINE', $csv);
        $this->assertStringNotContainsString('PRIVATE OTHER ITEM', $csv);
        $this->assertStringNotContainsString('DO NOT EXPORT', $csv);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get(route('orders.index', ['q' => '%']))->assertOk()->assertSee('Không có đơn hàng phù hợp');
    }
}

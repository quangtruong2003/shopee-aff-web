<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AdminAuditLog;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AdminAuditLogService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class WalletAuditContractTest extends TestCase
{
    use RefreshDatabase;

    private function makeReadyOrder(User $user, string $orderId, int $cashbackVnd): CashbackOrder
    {
        return CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => "audit-contract-{$orderId}",
            'order_id' => $orderId,
            'item_id' => '101',
            'item_name' => 'Audit Contract Item',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 0,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => $cashbackVnd,
            'unlocked_amount_vnd' => 0,
            'has_clawback' => false,
        ]);
    }

    public function test_single_unlock_records_admin_audit_inside_the_money_transaction(): void
    {
        $member = User::factory()->create(['pending_balance' => 30000, 'available_balance' => 0]);
        $admin = User::factory()->create(['is_admin' => true]);
        $order = $this->makeReadyOrder($member, 'AUDIT-SINGLE-1', 30000);

        $this->assertTrue(app(WalletService::class)->unlockOrder($order, $admin, notifyTelegram: false));

        $log = AdminAuditLog::query()->where('action', 'cashback_order.unlocked')->sole();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame($order->getMorphClass(), $log->subject_type);
        $this->assertSame($order->id, $log->subject_id);
        $this->assertSame(CashbackOrder::PAYOUT_READY, $log->old_values_json['payout_status']);
        $this->assertSame(0, $log->old_values_json['unlocked_amount_vnd']);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $log->new_values_json['payout_status']);
        $this->assertSame(30000, $log->new_values_json['unlocked_amount_vnd']);
        $this->assertSame('Mở khóa đơn hàng #AUDIT-SINGLE-1', $log->reason);
    }

    public function test_single_unlock_audit_failure_rolls_back_unlock_and_ledger(): void
    {
        $member = User::factory()->create(['pending_balance' => 30000, 'available_balance' => 0]);
        $admin = User::factory()->create(['is_admin' => true]);
        $order = $this->makeReadyOrder($member, 'AUDIT-SINGLE-FAIL', 30000);
        $this->mock(AdminAuditLogService::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit storage unavailable'));
        });

        try {
            app(WalletService::class)->unlockOrder($order, $admin, notifyTelegram: false);
            $this->fail('Expected audit failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }

        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
        $this->assertSame(0, (int) $order->fresh()->unlocked_amount_vnd);
        $this->assertSame(30000, (int) $member->fresh()->pending_balance);
        $this->assertSame(0, (int) $member->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, CashbackOrderEvent::count());
        $this->assertSame(0, AdminAuditLog::count());
    }

    public function test_bulk_unlock_writes_one_bulk_audit_and_no_per_order_admin_audits(): void
    {
        $member = User::factory()->create(['pending_balance' => 50000, 'available_balance' => 0, 'telegram_id' => '123456789']);
        $admin = User::factory()->create(['is_admin' => true]);
        $first = $this->makeReadyOrder($member, 'AUDIT-BULK-1', 30000);
        $second = $this->makeReadyOrder($member, 'AUDIT-BULK-2', 20000);

        $result = app(WalletService::class)->unlockOrders([$first, $second], $admin, notifyTelegram: false);

        $this->assertSame(['unlocked_count' => 2, 'skipped_count' => 0, 'total_unlocked_vnd' => 50000], $result);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'cashback_order.unlocked')->count());

        $log = AdminAuditLog::query()->where('action', 'cashback_orders.bulk_unlocked')->sole();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertNull($log->subject_type);
        $this->assertSame([$first->id, $second->id], $log->old_values_json['order_ids']);
        $this->assertSame(2, $log->new_values_json['unlocked_count']);
        $this->assertSame(0, $log->new_values_json['skipped_count']);
        $this->assertSame(50000, $log->new_values_json['total_unlocked_vnd']);
        $this->assertSame('Chốt kỳ & mở khóa tiền hàng loạt', $log->reason);
        $this->assertSame(0, (int) $member->fresh()->pending_balance);
        $this->assertSame(50000, (int) $member->fresh()->available_balance);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $first->fresh()->payout_status);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $second->fresh()->payout_status);
    }

    public function test_bulk_unlock_dispatches_one_telegram_notification_per_unlocked_order(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        config([
            'services.telegram.bot_token' => 'fixture-token',
            'services.telegram.bot_username' => 'FixtureBot',
        ]);
        $member = User::factory()->create(['pending_balance' => 50000, 'available_balance' => 0, 'telegram_id' => '123456789']);
        $admin = User::factory()->create(['is_admin' => true]);
        $first = $this->makeReadyOrder($member, 'AUDIT-BULK-NOTIFY-1', 30000);
        $second = $this->makeReadyOrder($member, 'AUDIT-BULK-NOTIFY-2', 20000);

        app(WalletService::class)->unlockOrders([$first, $second], $admin);

        Queue::assertPushed(SendTelegramMessageJob::class, 2);
        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => str_contains($job->htmlMessage, 'AUDIT-BULK-NOTIFY-1'));
        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => str_contains($job->htmlMessage, 'AUDIT-BULK-NOTIFY-2'));
    }

    public function test_bulk_unlock_audit_failure_rolls_back_every_order_and_skips_notifications(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        config([
            'services.telegram.bot_token' => 'fixture-token',
            'services.telegram.bot_username' => 'FixtureBot',
        ]);
        $member = User::factory()->create(['pending_balance' => 50000, 'available_balance' => 0, 'telegram_id' => '123456789']);
        $admin = User::factory()->create(['is_admin' => true]);
        $first = $this->makeReadyOrder($member, 'AUDIT-BULK-FAIL-1', 30000);
        $second = $this->makeReadyOrder($member, 'AUDIT-BULK-FAIL-2', 20000);
        $this->mock(AdminAuditLogService::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit storage unavailable'));
        });

        try {
            app(WalletService::class)->unlockOrders([$first, $second], $admin);
            $this->fail('Expected audit failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }

        foreach ([$first, $second] as $order) {
            $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
            $this->assertSame(0, (int) $order->fresh()->unlocked_amount_vnd);
        }
        $this->assertSame(50000, (int) $member->fresh()->pending_balance);
        $this->assertSame(0, (int) $member->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, CashbackOrderEvent::count());
        $this->assertSame(0, AdminAuditLog::count());
        Queue::assertNothingPushed();
    }

    public function test_auto_unlock_with_source_auto_does_not_write_admin_unlock_audit(): void
    {
        $member = User::factory()->create(['pending_balance' => 30000, 'available_balance' => 0]);
        $admin = User::factory()->create(['is_admin' => true]);
        $order = $this->makeReadyOrder($member, 'AUDIT-AUTO-1', 30000);

        $this->assertTrue(app(WalletService::class)->unlockOrder(
            $order,
            $admin,
            notifyTelegram: false,
            runMonetizationHooks: false,
            unlockSource: CashbackOrderEvent::SOURCE_AUTO_UNLOCK,
        ));

        $this->assertSame(0, AdminAuditLog::query()->where('action', 'cashback_order.unlocked')->count());
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->fresh()->payout_status);
        $this->assertSame(30000, (int) $member->fresh()->available_balance);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletOpeningReconciliation;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\LedgerIntegrity;
use App\Services\WalletOpeningReconciliationService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class WalletOpeningReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Reconciler',
            'email' => 'admin-reconcile@example.test',
            'is_admin' => true,
        ]);
    }

    /**
     * Replicates a pre-ledger opening balance (e.g. +100,000 VND) followed by a clean net-zero withdrawal/refund chain.
     *
     * @return array{user: User, first_tx_id: int}
     */
    private function seedOpeningBalanceMember(int $openingVnd = 100000): array
    {
        $user = User::factory()->create([
            'available_balance' => $openingVnd,
            'pending_balance' => 0,
        ]);

        $tx1 = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -50000,
            'balance_before' => $openingVnd,
            'balance_after' => $openingVnd - 50000,
            'note' => 'Hold 1',
        ]);

        WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 50000,
            'balance_before' => $openingVnd - 50000,
            'balance_after' => $openingVnd,
            'note' => 'Refund 1',
        ]);

        return ['user' => $user, 'first_tx_id' => (int) $tx1->id];
    }

    public function test_option_a_dry_run_apply_idempotency_immutability_and_down_guard(): void
    {
        ['user' => $user, 'first_tx_id' => $firstTxId] = $this->seedOpeningBalanceMember(100000);
        $integrity = app(LedgerIntegrity::class);
        $opId = (string) Str::uuid();

        $this->assertFalse($integrity->matches($user));
        $this->assertSame(1, $integrity->mismatchedCount());

        // Dry-run succeeds without mutating database.
        $exitDry = Artisan::call('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => WalletOpeningReconciliationService::MODE_REVERSE_TEST,
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--actor' => 'owner-cli',
            '--reason' => 'Kiểm tra đối soát thu hồi số dư thử nghiệm 100000 VND',
        ]);
        $this->assertSame(0, $exitDry);
        $dryPayload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('dry_run', $dryPayload['status']);
        $this->assertSame(0, $dryPayload['post_balance_vnd']);
        $this->assertSame(0, $dryPayload['conservation_delta_vnd']);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 0);
        $this->assertSame(100000, $user->fresh()->available_balance);

        // Apply without --approved-by is rejected.
        $exitNoAdmin = Artisan::call('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => WalletOpeningReconciliationService::MODE_REVERSE_TEST,
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--actor' => 'owner-cli',
            '--reason' => 'Thiếu approved-by phải bị chặn khi apply đối soát',
            '--apply' => true,
        ]);
        $this->assertSame(1, $exitNoAdmin);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 0);

        // Apply with valid admin --approved-by succeeds atomically and clears mismatch.
        $exitApply = Artisan::call('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => WalletOpeningReconciliationService::MODE_REVERSE_TEST,
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--approved-by' => (string) $this->admin->id,
            '--actor' => 'owner-cli',
            '--reason' => 'Thu hồi số dư test 100000 VND theo xác nhận của chủ hệ thống',
            '--apply' => true,
        ]);
        $this->assertSame(0, $exitApply);
        $applied = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('reconciled', $applied['status']);
        $this->assertSame(0, $applied['post_balance_vnd']);
        $this->assertSame(0, $applied['conservation_delta_vnd']);
        $this->assertTrue($applied['ledger_matches']);
        $this->assertSame(0, $applied['global_mismatched_count']);
        $this->assertSame($firstTxId, $applied['anchor_transaction_id']);

        $fresh = $user->fresh();
        $this->assertSame(0, $fresh->available_balance);
        $this->assertTrue($integrity->matches($fresh));
        $this->assertSame(0, $integrity->mismatchedCount());

        // Replaying the same operation-id is idempotent.
        $exitReplay = Artisan::call('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => WalletOpeningReconciliationService::MODE_REVERSE_TEST,
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--approved-by' => (string) $this->admin->id,
            '--actor' => 'owner-cli',
            '--reason' => 'Thu hồi số dư test 100000 VND theo xác nhận của chủ hệ thống',
            '--apply' => true,
        ]);
        $this->assertSame(0, $exitReplay);
        $replayed = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('already_reconciled', $replayed['status']);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 1);

        // Anchor model is immutable (update and delete both throw LogicException).
        $anchor = WalletOpeningReconciliation::query()->firstOrFail();
        try {
            $anchor->update(['reason' => 'Attempted tamper']);
            $this->fail('Expected LogicException on update.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        try {
            $anchor->delete();
            $this->fail('Expected LogicException on delete.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // Migration down() refuses to drop non-empty wallet_opening_reconciliations.
        $migration = require database_path('migrations/2026_12_15_065000_create_wallet_opening_reconciliations_table.php');
        try {
            $migration->down();
            $this->fail('Expected RuntimeException when dropping non-empty reconciliations table.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Restore verified backup', $e->getMessage());
        }
    }

    public function test_option_b_retain_liability_preserves_balance_and_clears_integrity_mismatch(): void
    {
        ['user' => $user] = $this->seedOpeningBalanceMember(100000);
        $service = app(WalletOpeningReconciliationService::class);
        $integrity = app(LedgerIntegrity::class);

        $result = $service->reconcile(
            userId: $user->id,
            bucket: WalletTransaction::BUCKET_AVAILABLE,
            mode: WalletOpeningReconciliationService::MODE_RETAIN_LIABILITY,
            expectedOpening: 100000,
            operationId: (string) Str::uuid(),
            actorLabel: 'owner-cli',
            reason: 'Xác nhận giữ nguyên nghĩa vụ số dư đầu kỳ 100000 VND',
            approvedBy: $this->admin->id,
            apply: true,
        );

        $this->assertSame('reconciled', $result['status']);
        $this->assertSame(100000, $result['post_balance_vnd']);
        $this->assertNull($result['reversing_transaction_id']);
        $this->assertTrue($result['ledger_matches']);
        $this->assertSame(0, $result['global_mismatched_count']);
        $this->assertSame(100000, $user->fresh()->available_balance);
        $this->assertTrue($integrity->matches($user->fresh()));
    }

    public function test_rejects_pending_withdrawal_and_mid_chain_breaks(): void
    {
        ['user' => $userWithPending] = $this->seedOpeningBalanceMember(100000);
        Withdrawal::create([
            'user_id' => $userWithPending->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN TEST',
            'transfer_code' => 'RT0000009999',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $service = app(WalletOpeningReconciliationService::class);
        try {
            $service->reconcile(
                userId: $userWithPending->id,
                bucket: WalletTransaction::BUCKET_AVAILABLE,
                mode: WalletOpeningReconciliationService::MODE_REVERSE_TEST,
                expectedOpening: 100000,
                operationId: (string) Str::uuid(),
                actorLabel: 'owner-cli',
                reason: 'Không cho đối soát khi còn lệnh rút đang chờ duyệt',
                approvedBy: $this->admin->id,
                apply: true,
            );
            $this->fail('Expected DomainException for pending withdrawal.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('chờ duyệt', $e->getMessage());
        }

        // Mid-chain break: sum equals balance, but running chain has a discontinuity.
        $brokenUser = User::factory()->create(['available_balance' => 100000, 'pending_balance' => 0]);
        WalletTransaction::create([
            'user_id' => $brokenUser->id,
            'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 60000,
            'balance_before' => 0,
            'balance_after' => 60000,
            'note' => 'Leg 1',
        ]);
        WalletTransaction::create([
            'user_id' => $brokenUser->id,
            'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 40000,
            'balance_before' => 70000,
            'balance_after' => 110000,
            'note' => 'Discontinuity leg 2',
        ]);

        $integrity = app(LedgerIntegrity::class);
        $this->assertFalse($integrity->matches($brokenUser));
        // Pass 2 detects mid-chain break even when SUM(amount_vnd) === available_balance!
        $this->assertGreaterThanOrEqual(1, $integrity->mismatchedCount());
    }
}

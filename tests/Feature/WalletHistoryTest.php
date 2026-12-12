<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WalletHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function data(array $overrides = []): array
    {
        return array_replace(['amount_vnd' => 50001, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'Nguyễn Văn An', 'save_bank_info' => false], $overrides);
    }

    private function preview(User $user, array $overrides = []): array
    {
        $this->actingAs($user)->postJson(route('profile.reauth'), ['scope' => 'bank', 'current_password' => 'password'])->assertOk();

        return $this->postJson(route('wallet.preview'), $this->data($overrides))->assertOk()->json();
    }

    private function confirm(array $preview): TestResponse
    {
        return $this->postJson(route('wallet.withdraw'), ['confirmation' => $preview['token']]);
    }

    public function test_preview_is_required_and_replay_after_processing_never_debits_twice(): void
    {
        Queue::fake();
        $user = User::factory()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($user)->postJson(route('wallet.withdraw'), $this->data())->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $preview = $this->preview($user);
        $this->assertSame(50001, $preview['net']);
        $this->assertSame(149999, $preview['balance_after']);
        $this->assertSame(0, $user->withdrawals()->count());
        $created = $this->confirm($preview)->assertOk()->assertJsonPath('status', 'pending')->json();
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->confirm($preview)->assertOk()->assertJsonPath('id', $created['id']);
        app(WalletService::class)->approveWithdrawal(Withdrawal::findOrFail($created['id']), $admin);
        $this->travel(10)->minutes();
        $this->confirm($preview)->assertOk()->assertJsonPath('id', $created['id'])->assertJsonPath('status', 'paid');
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(1, $user->walletTransactions()->where('type', 'withdrawal_hold')->count());
        $this->assertSame('0123456789', $user->fresh()->bank_account_number);
        $this->postJson(route('wallet.status'), ['key' => $preview['key']])->assertOk()->assertJsonPath('found', true)->assertJsonPath('id', $created['id']);
    }

    public function test_notification_dispatch_failure_does_not_change_committed_withdrawal_result(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_id' => 987654321]);
        $user = User::factory()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $preview = $this->preview($user);
        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue temporarily unavailable'));
        });
        $created = $this->confirm($preview)->assertOk()->assertJsonPath('status', 'pending')->json();
        $this->confirm($preview)->assertOk()->assertJsonPath('id', $created['id']);
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(1, $user->walletTransactions()->where('type', 'withdrawal_hold')->count());
    }

    public function test_stale_confirmation_and_other_account_cannot_create_a_withdrawal(): void
    {
        $user = User::factory()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $other = User::factory()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $preview = $this->preview($user);
        $this->actingAs($other);
        $this->confirm($preview)->assertUnprocessable();
        $this->postJson(route('wallet.status'), ['key' => $preview['key']])->assertOk()->assertJsonPath('found', false);
        $this->actingAs($user);
        AppSetting::current()->update(['withdrawal_fee_vnd' => 2000]);
        $this->confirm($preview)->assertConflict();
        $preview = $this->preview($user);
        $user->update(['available_balance' => 199999]);
        $this->confirm($preview)->assertConflict();
        $preview = $this->preview($user);
        $this->travel(6)->minutes();
        $this->confirm($preview)->assertConflict();
        $this->assertSame(0, $user->withdrawals()->count());
        $this->assertSame(0, $user->walletTransactions()->count());
    }

    public function test_pending_request_blocks_second_key_and_rejection_refunds_full_amount(): void
    {
        Queue::fake();
        AppSetting::current()->update(['withdrawal_fee_vnd' => 2000]);
        $user = User::factory()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $admin = User::factory()->create(['is_admin' => true]);
        $one = $this->preview($user);
        $two = $this->preview($user);
        $id = $this->confirm($one)->assertOk()->assertJsonPath('net', 48001)->json('id');
        $this->confirm($two)->assertConflict();
        $this->get(route('wallet.index', ['tab' => 'withdrawals']))->assertOk()->assertSee('50.001đ')->assertSee('•••• 6789')->assertDontSee('0123456789');
        app(WalletService::class)->rejectWithdrawal(Withdrawal::findOrFail($id), $admin, 'Sai thông tin tài khoản');
        $this->assertSame(200000, $user->fresh()->available_balance);
        $this->get(route('wallet.withdrawal', $id))->assertOk()->assertSee('Đã hoàn lại theo sổ ví')->assertSee('50.001đ')->assertSee('Sai thông tin tài khoản');
        $this->confirm($one)->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(200000, $user->fresh()->available_balance);
        $this->get(route('wallet.export', ['tab' => 'withdrawals']))->assertDownload('lich-su-rut-tien.csv');
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('wallet.withdrawal', $id))->assertNotFound();
        $this->postJson(route('wallet.status'), ['key' => $one['key']])->assertOk()->assertJsonPath('found', false);
    }

    public function test_paired_transfers_are_one_event_but_export_and_bucket_filter_keep_original_entries(): void
    {
        $user = User::factory()->create(['pending_balance' => 30000, 'available_balance' => 10000]);
        $order = CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'wallet-pair', 'order_id' => '=ORDER42', 'item_name' => 'Fixture', 'shopee_status' => 'Completed', 'payout_status' => 'ready', 'cashback_amount_vnd' => 30000]);
        $wallet = app(WalletService::class);
        $this->assertTrue($wallet->unlockOrder($order, notifyTelegram: false));
        $entries = $user->walletTransactions()->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertNotNull($entries[0]->operation_id);
        $this->assertSame($entries[0]->operation_id, $entries[1]->operation_id);
        $this->assertSame(40000, $user->fresh()->available_balance);
        $this->assertSame(0, $user->fresh()->pending_balance);
        $this->actingAs($user)->get(route('wallet.index'))->assertOk()->assertSee('1 kết quả')->assertSee('Chờ duyệt → Khả dụng')->assertSee('=ORDER42');
        $this->get(route('wallet.index', ['bucket' => 'pending', 'q' => '=ORDER42']))->assertOk()->assertSee('-30.000đ')->assertDontSee('Chờ duyệt → Khả dụng');
        $this->get(route('wallet.transaction', $entries[1]->id))->assertOk()->assertSee('Ví khả dụng')->assertSee('Ví chờ duyệt')->assertSee('-30.000đ')->assertSee('+30.000đ');
        $csv = $this->get(route('wallet.export'))->assertDownload('giao-dich-vi.csv')->streamedContent();
        $this->assertStringContainsString('-30000', $csv);
        $this->assertSame(2, substr_count($csv, "'=ORDER42"));
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('wallet.transaction', $entries[1]->id))->assertNotFound();
        $this->get(route('wallet.index'))->assertOk()->assertDontSee('=ORDER42');
    }

    public function test_legacy_transfer_pairing_keeps_ambiguous_history_unchanged(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['pending_balance' => 100000, 'available_balance' => 0]);
        $wallet = app(WalletService::class);
        $order = CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'wallet-legacy', 'order_id' => 'LEGACY42', 'shopee_status' => 'Completed', 'payout_status' => 'unlocked']);
        $ambiguous = CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'wallet-ambiguous', 'order_id' => 'AMBIGUOUS', 'shopee_status' => 'Completed', 'payout_status' => 'unlocked']);
        $write = function (CashbackOrder $reference) use ($user, $wallet): array {
            return [
                $wallet->recordLedgerEntry($user, 'unlock_to_available', 'pending', -10000, $reference, "Mở khóa hoàn tiền đơn #{$reference->order_id} sang ví Khả dụng"),
                $wallet->recordLedgerEntry($user, 'unlock_to_available', 'available', 10000, $reference, "Nhận hoàn tiền khả dụng đơn #{$reference->order_id}"),
            ];
        };
        $legacy = $write($order);
        $write($ambiguous);
        $write($ambiguous);
        $this->actingAs($user)->get(route('wallet.index', ['q' => 'LEGACY42']))->assertOk()->assertSee('1 kết quả')->assertSee('Chờ duyệt → Khả dụng');
        $this->get(route('wallet.transaction', $legacy[0]->id))->assertOk()->assertSee('Ví khả dụng')->assertSee('Ví chờ duyệt');
        $this->get(route('wallet.index', ['q' => 'AMBIGUOUS']))->assertOk()->assertSee('4 kết quả')->assertDontSee('Chờ duyệt → Khả dụng');
        $this->assertSame(6, $user->walletTransactions()->count());
        $this->assertSame(6, $user->walletTransactions()->whereNull('operation_id')->count());
    }

    public function test_negative_balance_and_effective_minimum_explain_ineligibility(): void
    {
        $user = User::factory()->create(['available_balance' => -25000]);
        $this->actingAs($user)->get(route('wallet.index'))->assertOk()->assertSee('-25.000đ')->assertSee('Cần thêm 75.000đ')->assertSee('Đang bù trừ tiền hoàn');
        $this->postJson(route('wallet.preview'), $this->data())->assertUnprocessable();
        $user->update(['available_balance' => 60000]);
        AppSetting::current()->update(['withdrawal_fee_vnd' => 60000]);
        $this->get(route('wallet.index'))->assertOk()->assertSee('60.001đ')->assertSee('Cần thêm 1đ');
        $this->postJson(route('wallet.preview'), $this->data(['amount_vnd' => 60000]))->assertUnprocessable();
        $this->assertSame(0, $user->withdrawals()->count());
    }
}

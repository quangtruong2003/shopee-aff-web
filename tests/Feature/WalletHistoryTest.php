<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\ProfileSecurity;
use App\Services\WalletService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Tests\TestCase;

class WalletHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => 'fixture-token',
            'services.telegram.bot_username' => 'FixtureBot',
        ]);
    }

    private function data(array $overrides = []): array
    {
        return array_replace(['amount_vnd' => 50001, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'Nguyễn Văn An', 'save_bank_info' => false], $overrides);
    }

    private function preview(User $user, array $overrides = []): array
    {
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), $this->data($overrides))->assertOk()->json();
        $this->requestOtp($preview);
        $preview['otp'] = $this->capturedOtp();

        return $preview;
    }

    private function confirm(array $preview): TestResponse
    {
        return $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $preview['otp'] ?? '000000']);
    }

    private function requestOtp(array $preview): array
    {
        Queue::fake([SendTelegramMessageJob::class]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        return $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $preview['token']])
            ->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonStructure(['masked_destination', 'expires_at', 'resend_after'])
            ->json();
    }

    private function capturedOtp(): string
    {
        $job = Queue::pushed(SendTelegramMessageJob::class)->last();
        $this->assertNotNull($job, 'Telegram withdrawal OTP was not queued.');
        $this->assertSame(1, preg_match('/<b>(\d{6})<\/b>/', $job->htmlMessage, $matches));

        return $matches[1];
    }

    public function test_preview_is_required_and_replay_after_processing_never_debits_twice(): void
    {
        Queue::fake();
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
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
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $preview = $this->preview($user);
        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->twice()->andThrow(new \RuntimeException('Queue temporarily unavailable'));
        });
        $created = $this->confirm($preview)->assertOk()->assertJsonPath('status', 'pending')->json();
        $this->confirm($preview)->assertOk()->assertJsonPath('id', $created['id']);
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(1, $user->walletTransactions()->where('type', 'withdrawal_hold')->count());
    }

    public function test_stale_confirmation_and_other_account_cannot_create_a_withdrawal(): void
    {
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $other = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $preview = $this->preview($user);
        $this->actingAs($other);
        $this->confirm($preview)->assertUnprocessable();
        $this->postJson(route('wallet.status'), ['key' => $preview['key']])->assertOk()->assertJsonPath('found', false);
        $this->actingAs($user);
        AppSetting::current()->update(['withdrawal_fee_vnd' => 2000]);
        $this->confirm($preview)->assertConflict();
        $this->travel(61)->seconds();
        $preview = $this->preview($user);
        $user->forceFill(['available_balance' => 199999])->save();
        $this->confirm($preview)->assertConflict();
        $this->travel(61)->seconds();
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
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $admin = User::factory()->create(['is_admin' => true]);
        $one = $this->preview($user);
        $this->travel(61)->seconds();
        $two = $this->preview($user);
        $id = $this->confirm($one)->assertOk()->assertJsonPath('net', 48001)->json('id');
        $this->confirm($two)->assertConflict();
        $this->get(route('wallet.index', ['tab' => 'withdrawals']))->assertOk()->assertSee('50.001đ')->assertSee('•••• 6789')->assertDontSee('0123456789');
        app(WalletService::class)->rejectWithdrawal(Withdrawal::findOrFail($id), $admin, 'Sai thông tin tài khoản');
        $this->assertSame(200000, $user->fresh()->available_balance);
        $this->get(route('wallet.withdrawal', $id))->assertOk()->assertSee('Đã hoàn lại theo sổ ví')->assertSee('50.001đ')->assertSee('Sai thông tin tài khoản');
        $refund = $user->walletTransactions()->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)->firstOrFail();
        $this->get(route('wallet.transaction', $refund->id))->assertOk()->assertSee('Lý do giao dịch:')->assertSee('Sai thông tin tài khoản');
        $this->confirm($one)->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(200000, $user->fresh()->available_balance);
        $this->get(route('wallet.export', ['tab' => 'withdrawals']))->assertDownload('lich-su-rut-tien.csv');
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('wallet.withdrawal', $id))->assertNotFound();
        $this->postJson(route('wallet.status'), ['key' => $one['key']])->assertOk()->assertJsonPath('found', false);
    }

    public function test_historical_withdrawal_refund_uses_its_member_facing_ledger_reason(): void
    {
        $user = User::factory()->create();
        $withdrawal = Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'LEGACY1',
            'status' => Withdrawal::STATUS_REJECTED,
            'admin_note' => null,
            'processed_at' => now(),
        ]);
        $reason = 'Tài khoản ngân hàng không hợp lệ <script>alert(1)</script>';
        $transaction = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 50000,
            'balance_before' => 0,
            'balance_after' => 50000,
            'reference_type' => $withdrawal->getMorphClass(),
            'reference_id' => $withdrawal->id,
            'note' => "Hoàn tiền lệnh rút bị từ chối #{$withdrawal->transfer_code}: {$reason}",
        ]);

        $this->actingAs($user)->get(route('wallet.transaction', $transaction->id))
            ->assertOk()
            ->assertSee('Lý do giao dịch:')
            ->assertSee($reason)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_historical_order_transactions_use_recorded_reasons_or_a_generic_adjustment_reason(): void
    {
        $user = User::factory()->create();
        $cancelledOrder = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-cancelled-history',
            'order_id' => 'CANCELLED-HISTORY',
            'shopee_status' => 'Cancelled',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
        ]);
        $staleClawbackOrder = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-stale-clawback-history',
            'order_id' => 'STALE-CLAWBACK-HISTORY',
            'shopee_status' => 'Cancelled',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'has_clawback' => true,
        ]);
        $recordedCancellationOrder = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-recorded-cancellation',
            'order_id' => 'RECORDED-CANCELLATION',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
        ]);
        $recordedClawbackOrder = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-recorded-clawback',
            'order_id' => 'RECORDED-CLAWBACK',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
        ]);
        $cancelledAdjustment = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_PENDING_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $cancelledOrder->getMorphClass(),
            'reference_id' => $cancelledOrder->id,
        ]);
        $staleClawback = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $staleClawbackOrder->getMorphClass(),
            'reference_id' => $staleClawbackOrder->id,
        ]);
        $recordedCancellation = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_PENDING_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $recordedCancellationOrder->getMorphClass(),
            'reference_id' => $recordedCancellationOrder->id,
            'note' => "Hủy hoàn tiền chờ duyệt đơn #{$recordedCancellationOrder->order_id}",
        ]);
        $recordedClawback = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $recordedClawbackOrder->getMorphClass(),
            'reference_id' => $recordedClawbackOrder->id,
            'note' => "Truy thu (Clawback) đơn #{$recordedClawbackOrder->order_id} sau khi Shopee điều chỉnh/hủy",
        ]);

        $this->actingAs($user)->get(route('wallet.transaction', $cancelledAdjustment->id))
            ->assertOk()
            ->assertSee('Tiền chờ duyệt được điều chỉnh theo kết quả đối soát.')
            ->assertDontSee('Đơn đã hủy hoặc không đủ điều kiện hoàn tiền.');
        $this->get(route('wallet.transaction', $staleClawback->id))
            ->assertOk()
            ->assertSee('Tiền hoàn được thu hồi theo kết quả đối soát đơn hàng.')
            ->assertDontSee('Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.');
        $this->get(route('wallet.transaction', $recordedCancellation->id))
            ->assertOk()
            ->assertSee('Đơn đã hủy hoặc không đủ điều kiện hoàn tiền.');
        $this->get(route('wallet.transaction', $recordedClawback->id))
            ->assertOk()
            ->assertSee('Shopee đã điều chỉnh tiền hoàn sau khi cộng ví. Khoản thu hồi không nhất thiết bằng toàn bộ tiền hoàn.');
    }

    public function test_transaction_detail_does_not_render_unclassified_internal_notes(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $adminAdjustment = app(WalletService::class)->adjustBalance($user, WalletTransaction::BUCKET_AVAILABLE, 10000, 'Internal audit note', $admin);
        $order = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-internal-note',
            'order_id' => 'INTERNAL-NOTE',
            'shopee_status' => 'Completed',
            'payout_status' => 'ready',
        ]);
        $pendingAdjustment = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_PENDING_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $order->getMorphClass(),
            'reference_id' => $order->id,
            'note' => 'Internal attribution note',
        ]);

        $this->actingAs($user)->get(route('wallet.transaction', $adminAdjustment->id))
            ->assertOk()
            ->assertDontSee('Internal audit note');
        $this->get(route('wallet.transaction', $pendingAdjustment->id))
            ->assertOk()
            ->assertSee('Tiền chờ duyệt được điều chỉnh theo kết quả đối soát.')
            ->assertDontSee('Internal attribution note');
    }

    public function test_transaction_detail_does_not_read_another_members_order_reason(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $otherOrder = CashbackOrder::create([
            'user_id' => $other->id,
            'unique_item_key' => 'other-wallet-clawback',
            'order_id' => 'OTHER-CLAWBACK',
            'shopee_status' => 'Cancelled',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'has_clawback' => true,
        ]);
        $transaction = WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -10000,
            'balance_before' => 10000,
            'balance_after' => 0,
            'reference_type' => $otherOrder->getMorphClass(),
            'reference_id' => $otherOrder->id,
        ]);

        $this->actingAs($user)->get(route('wallet.transaction', $transaction->id))
            ->assertOk()
            ->assertSee('Tiền hoàn được thu hồi theo kết quả đối soát đơn hàng.')
            ->assertDontSee('OTHER-CLAWBACK')
            ->assertDontSee('Shopee đã điều chỉnh tiền hoàn sau khi cộng ví.');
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

    public function test_withdrawal_requires_correct_bound_telegram_otp_and_replay_never_double_debits(): void
    {
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->json();
        $otpInfo = $this->requestOtp($preview);
        $otp = $this->capturedOtp();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);
        $this->assertStringContainsString('Telegram', $otpInfo['masked_destination']);
        $this->assertStringNotContainsString($otp, json_encode($otpInfo));
        $challenge = WithdrawalOtpChallenge::query()->sole();
        $this->assertNotSame($otp, $challenge->otp_hash);
        $this->assertStringNotContainsString($otp, $challenge->otp_hash);

        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $otp === '000000' ? '111111' : '000000'])->assertConflict()->assertJsonValidationErrors('otp');
        $this->assertSame(0, $user->withdrawals()->count());

        $created = $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $otp])->assertOk()->json();
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $otp])->assertOk()->assertJsonPath('id', $created['id']);
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(1, $user->walletTransactions()->where('type', 'withdrawal_hold')->count());
        $this->assertNotNull($challenge->fresh()->consumed_at);
    }

    public function test_otp_resend_invalidates_previous_code_cooldown_and_attempt_limit(): void
    {
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->json();
        $this->requestOtp($preview);
        $first = $this->capturedOtp();
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->travel(61)->seconds();
        $this->requestOtp($preview);
        $second = $this->capturedOtp();
        if ($second === $first) {
            $second = $first === '123456' ? '654321' : '123456';
        }
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $first === $second ? '999999' : $first])->assertConflict();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $second === '999999' ? '888888' : '999999'])->assertConflict();
        }
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $second])->assertConflict();
        $this->assertSame(0, $user->withdrawals()->count());
    }

    public function test_otp_cooldown_and_hourly_limit_apply_across_withdrawal_previews(): void
    {
        $this->freezeTime();
        Queue::fake([SendTelegramMessageJob::class]);
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $first = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->json('token');
        $second = $this->postJson(route('wallet.preview'), $this->data(['amount_vnd' => 60000]))->assertOk()->json('token');

        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $first])->assertOk();
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $second])
            ->assertUnprocessable()->assertJsonValidationErrors('otp');
        for ($i = 0; $i < 2; $i++) {
            $this->travel(61)->seconds();
            $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $second])->assertOk();
        }
        $this->travel(61)->seconds();
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $first])
            ->assertUnprocessable()->assertJsonPath('errors.otp.0', 'Bạn đã gửi quá nhiều mã trong một giờ. Vui lòng thử lại sau.');
        Queue::assertPushed(SendTelegramMessageJob::class, 3);
    }

    public function test_otp_blocked_for_wrong_provider_other_user_and_expired_challenge(): void
    {
        $unverified = User::factory()->unverified()->create(['available_balance' => 200000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN', 'google_id' => 'google-1']);
        $this->actingAs($unverified);
        AppSetting::current()->update(['google_step_up_enabled' => true]);
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $preview = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->json();
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertUnprocessable();
        $this->assertSame(0, WithdrawalOtpChallenge::count());

        $owner = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $other = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $ownerPreview = $this->preview($owner);
        $this->actingAs($other);
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $ownerPreview['token']])->assertUnprocessable();
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $ownerPreview['token'], 'otp' => $ownerPreview['otp']])->assertUnprocessable();

        $this->actingAs($owner);
        $this->travel(6)->minutes();
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $ownerPreview['token'], 'otp' => $ownerPreview['otp']])->assertConflict();
        $this->assertSame(0, $owner->withdrawals()->count());
    }

    public function test_default_allows_only_google_and_telegram_for_bank_and_withdrawal_verification(): void
    {
        config([
            'services.google.client_id' => 'fixture-google',
            'services.google.client_secret' => 'fixture-secret',
        ]);
        AppSetting::current()->update([
            'profile_reauth_required' => true,
            'telegram_bot_token' => 'test-token',
            'telegram_bot_username' => 'TestBot',
        ]);
        $user = User::factory()->create([
            'available_balance' => 100000, 'google_id' => 'google-owner', 'telegram_id' => 123456789,
            'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        $preview = $this->actingAs($user)->postJson(route('wallet.preview'), $this->data())
            ->assertOk()->assertJsonPath('methods', ['google', 'telegram'])->json();

        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'email', 'confirmation' => $preview['token']])
            ->assertUnprocessable()->assertJsonValidationErrors('method');
        $this->postJson(route('wallet.withdraw.google'), ['confirmation' => $preview['token']])->assertOk();
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'email'])->assertOk();
        config(['mail.default' => 'log']);
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'email'])->assertUnprocessable()->assertJsonValidationErrors('otp');
        config(['mail.default' => 'array']);
        $user->forceFill(['email_verified_at' => null])->save();
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'email'])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertDatabaseCount('withdrawal_otp_challenges', 0);
    }

    public function test_google_proof_is_bound_to_the_reviewed_withdrawal_and_not_the_bank_grant(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        AppSetting::current()->update(['profile_reauth_required' => true, 'google_step_up_enabled' => true]);
        $user = User::factory()->create(['available_balance' => 200000, 'password' => null, 'google_id' => 'google-owner', 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $first = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->assertJsonPath('methods', ['google'])->json();
        $second = $this->postJson(route('wallet.preview'), $this->data(['amount_vnd' => 60000]))->assertOk()->json();
        app(ProfileSecurity::class)->grant(request(), 'bank');
        $this->postJson(route('wallet.withdraw'), ['method' => 'google', 'confirmation' => $first['token']])->assertConflict()->assertJsonValidationErrors('reauth');

        Socialite::fake('google', (new SocialUser)->map(['id' => 'google-owner', 'email' => $user->email]));
        $this->post(route('wallet.withdraw.google'), ['confirmation' => $first['token']])->assertRedirectToRoute('auth.google.redirect');
        $this->get(route('auth.google.redirect'))->assertRedirect();
        $this->get(route('auth.google.callback'))->assertOk()->assertSee('Đã xác minh Google');
        $this->getJson(route('wallet.withdraw.google.status', $first['key']))->assertOk()->assertJsonPath('verified', true);
        $this->getJson(route('wallet.withdraw.google.status', $second['key']))->assertOk()->assertJsonPath('verified', false);
        $this->postJson(route('wallet.withdraw'), ['method' => 'google', 'confirmation' => $second['token']])->assertConflict();
        $this->postJson(route('wallet.withdraw'), ['method' => 'google', 'confirmation' => $first['token']])->assertOk();
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(149999, $user->fresh()->available_balance);
        $this->assertDatabaseCount('withdrawal_otp_challenges', 0);
        $this->get(route('profile.bank'))->assertOk();
    }

    public function test_telegram_only_user_receives_withdrawal_otp_via_bot(): void
    {
        Queue::fake();
        AppSetting::current()->update(['telegram_bot_token' => 'test-token', 'telegram_bot_username' => 'TestBot', 'telegram_step_up_enabled' => true]);
        $user = User::factory()->create(['available_balance' => 200000, 'email' => null, 'email_verified_at' => null, 'password' => null, 'telegram_id' => 555777999, 'telegram_username' => 'memberx', 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->assertJsonPath('methods', ['telegram'])->json();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $info = $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertOk()->assertJsonPath('channel', 'telegram')->json();
        $this->assertStringContainsString('@', $info['masked_destination']);
        Queue::assertPushed(SendTelegramMessageJob::class, fn ($job): bool => (int) $job->chatId === 555777999 && (bool) preg_match('/\b\d{6}\b/', $job->htmlMessage));
        $challenge = WithdrawalOtpChallenge::query()->sole();
        $this->assertSame('telegram', $challenge->channel);
        $otp = null;
        Queue::assertPushed(SendTelegramMessageJob::class, function ($job) use (&$otp): bool {
            preg_match('/<b>(\d{6})<\/b>/', $job->htmlMessage, $m);
            $otp = $m[1] ?? null;

            return $otp !== null;
        });
        $this->assertNotNull($otp);
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $otp])->assertOk();
        $this->assertSame(1, $user->withdrawals()->count());
    }

    public function test_bank_cooldown_blocks_preview_until_hours_pass(): void
    {
        AppSetting::current()->update(['bank_cooldown_hours' => 24]);
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN', 'bank_changed_at' => now()]);
        $this->actingAs($user);
        $this->postJson(route('wallet.preview'), $this->data())->assertUnprocessable()->assertJsonValidationErrors('bank_code');
        $this->travel(23)->hours();
        $this->postJson(route('wallet.preview'), $this->data())->assertUnprocessable();
        $this->travel(2)->hours();
        $this->postJson(route('wallet.preview'), $this->data())->assertOk();
    }

    public function test_session_lifetime_setting_wins_over_env(): void
    {
        AppSetting::current()->update(['session_lifetime_minutes' => 30]);
        $this->assertSame(30, AppSetting::current()->sessionLifetimeMinutes());
    }

    public function test_old_admin_setting_cannot_disable_withdrawal_verification(): void
    {
        AppSetting::current()->update(['withdrawal_otp_required' => false]);
        $user = User::factory()->create(['available_balance' => 200000, 'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999), 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), $this->data())->assertOk()->assertJsonPath('methods', ['telegram'])->json();
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(0, $user->withdrawals()->count());
        $this->assertSame(0, WithdrawalOtpChallenge::count());
    }

    public function test_negative_balance_and_effective_minimum_explain_ineligibility(): void
    {
        $user = User::factory()->create(['available_balance' => -25000]);
        $this->actingAs($user)->get(route('wallet.index'))->assertOk()->assertSee('-25.000đ')->assertSee('Cần thêm 75.000đ')->assertSee('Đang bù trừ tiền hoàn');
        $this->postJson(route('wallet.preview'), $this->data())->assertUnprocessable();
        $user->forceFill(['available_balance' => 60000])->save();
        AppSetting::current()->update(['withdrawal_fee_vnd' => 60000]);
        $this->get(route('wallet.index'))->assertOk()->assertSee('60.001đ')->assertSee('Cần thêm 1đ');
        $this->postJson(route('wallet.preview'), $this->data(['amount_vnd' => 60000]))->assertUnprocessable();
        $this->assertSame(0, $user->withdrawals()->count());
    }
}

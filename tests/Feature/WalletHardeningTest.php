<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\BudgetBucket;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\BudgetGuardService;
use App\Services\OrderMonetizationHookService;
use App\Services\WalletService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class WalletHardeningTest extends TestCase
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

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_replace([
            'available_balance' => 200000,
            'telegram_id' => fake()->unique()->numberBetween(100000000, 199999999),
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
        ], $attributes));
    }

    private function preview(User $user, array $overrides = []): array
    {
        $this->actingAs($user);

        return $this->postJson(route('wallet.preview'), array_replace([
            'amount_vnd' => 50001,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Nguyễn Văn An',
        ], $overrides))->assertOk()->json();
    }

    private function requestOtp(array $preview)
    {
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        return $this->postJson(route('wallet.withdraw.otp'), [
            'method' => 'telegram',
            'confirmation' => $preview['token'],
        ]);
    }

    private function lastOtp(): string
    {
        $job = Queue::pushed(SendTelegramMessageJob::class)->last();
        $this->assertNotNull($job);
        $this->assertSame(1, preg_match('/<b>(\d{6})<\/b>/', $job->htmlMessage, $matches));

        return $matches[1];
    }

    public function test_resend_after_max_attempts_resets_attempts_and_new_code_works(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        $user = $this->member();
        $preview = $this->preview($user);
        $this->requestOtp($preview)->assertOk();
        $first = $this->lastOtp();
        $wrong = $first === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('wallet.withdraw'), [
                'method' => 'telegram',
                'confirmation' => $preview['token'],
                'otp' => $wrong,
            ])->assertConflict();
        }
        $this->assertSame(5, WithdrawalOtpChallenge::query()->sole()->attempts);

        $this->travel(61)->seconds();
        $this->requestOtp($preview)->assertOk();
        $second = $this->lastOtp();
        $this->assertSame(0, WithdrawalOtpChallenge::query()->sole()->attempts);

        $this->postJson(route('wallet.withdraw'), [
            'method' => 'telegram',
            'confirmation' => $preview['token'],
            'otp' => $second,
        ])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(1, $user->withdrawals()->count());
        $this->assertSame(149999, $user->fresh()->available_balance);
    }

    public function test_balance_increase_between_preview_and_submit_does_not_invalidate_confirmation(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        $user = $this->member(['available_balance' => 200000]);
        $preview = $this->preview($user, ['amount_vnd' => 50001]);
        app(WalletService::class)->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_PROMO_BONUS_CREDIT,
            WalletTransaction::BUCKET_AVAILABLE,
            30000,
            null,
            'Balance increased after preview',
        );

        $this->requestOtp($preview)->assertOk();
        $otp = $this->lastOtp();
        $this->postJson(route('wallet.withdraw'), [
            'method' => 'telegram',
            'confirmation' => $preview['token'],
            'otp' => $otp,
        ])->assertOk()->assertJsonPath('amount', 50001)->assertJsonPath('status', 'pending');

        $this->assertSame(179999, $user->fresh()->available_balance);
    }

    public function test_otp_and_google_start_reject_when_withdrawal_state_changed_after_preview(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        $user = $this->member();
        $preview = $this->preview($user);
        $user->forceFill(['withdrawal_locked' => true])->save();

        $this->requestOtp($preview)
            ->assertConflict()
            ->assertJsonPath('message', 'Tài khoản của bạn đang bị tạm khóa chức năng rút tiền. Vui lòng liên hệ CSKH.');
        $this->assertSame(0, WithdrawalOtpChallenge::count());
        Queue::assertNothingPushed();

        $user->forceFill(['withdrawal_locked' => false])->save();
        $pending = Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'PENDING1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $this->requestOtp($preview)
            ->assertConflict()
            ->assertJsonPath('message', 'Bạn đang có một lệnh rút tiền chờ duyệt. Vui lòng đợi xử lý xong trước khi tạo lệnh mới.');
        $this->assertSame(0, WithdrawalOtpChallenge::count());

        $pending->update(['status' => Withdrawal::STATUS_REJECTED]);
        AppSetting::current()->update(['withdrawal_fee_vnd' => 2000]);
        $this->requestOtp($preview)
            ->assertConflict()
            ->assertJsonPath('message', 'Số dư, phí hoặc hạn mức đã thay đổi. Vui lòng kiểm tra lại lệnh rút.');
        $this->assertSame(0, WithdrawalOtpChallenge::count());
        Queue::assertNothingPushed();
    }

    public function test_google_start_rejects_when_account_locked_after_preview(): void
    {
        config([
            'services.google.client_id' => 'fixture-google',
            'services.google.client_secret' => 'fixture-secret',
        ]);
        AppSetting::current()->update(['google_step_up_enabled' => true]);
        $user = $this->member(['google_id' => 'google-wallet-hardening', 'telegram_id' => null]);
        $preview = $this->preview($user);
        $this->assertSame(['google'], $preview['methods']);
        $user->forceFill(['withdrawal_locked' => true])->save();

        $this->postJson(route('wallet.withdraw.google'), ['confirmation' => $preview['token']])
            ->assertConflict()
            ->assertJsonPath('message', 'Tài khoản của bạn đang bị tạm khóa chức năng rút tiền. Vui lòng liên hệ CSKH.');
    }

    public function test_preview_and_otp_return_relative_expiry_for_client_timer(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        AppSetting::current(fresh: true)->applySectionPayload('withdrawals', [
            'withdrawal_otp_ttl_minutes' => 2,
            'withdrawal_confirmation_ttl_minutes' => 5,
        ]);
        $user = $this->member();
        $preview = $this->preview($user);
        $this->assertGreaterThanOrEqual(299, $preview['expires_in']);
        $this->assertLessThanOrEqual(300, $preview['expires_in']);
        $this->assertSame($preview['server_time'] + $preview['expires_in'], $preview['expires']);

        $otp = $this->requestOtp($preview)->assertOk()->json();
        $this->assertLessThanOrEqual(120, $otp['expires_in']);
        $this->assertGreaterThanOrEqual(119, $otp['expires_in']);
        $this->assertSame($otp['server_time'] + $otp['expires_in'], $otp['expires_at']);
        $this->assertLessThan($preview['expires'], $otp['expires_at']);
    }

    public function test_budget_guard_creates_missing_buckets_idempotently_and_enforces_caps(): void
    {
        $guard = app(BudgetGuardService::class);
        $this->assertTrue($guard->consume('hardening_daily', '2026-12-28', 1000, 5000));
        $this->assertTrue($guard->consume('hardening_daily', '2026-12-28', 1000, 5000));
        $bucket = BudgetBucket::query()->where('bucket_key', 'hardening_daily')->sole();
        $this->assertSame(2000, (int) $bucket->spent_vnd);
        $this->assertSame(5000, (int) $bucket->cap_vnd);

        $this->assertFalse($guard->consume('hardening_daily', '2026-12-28', 3001, 5000));
        $this->assertSame(2000, (int) $bucket->fresh()->spent_vnd);

        $this->assertTrue($guard->consumePromoBudget(1000, null, true));
        $day = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $month = now('Asia/Ho_Chi_Minh')->format('Y-m');
        foreach ([
            BudgetBucket::BUCKET_MISSIONS_DAILY => $day,
            BudgetBucket::BUCKET_PROMO_DAILY => $day,
            BudgetBucket::BUCKET_PROMO_MONTHLY => $month,
        ] as $key => $period) {
            $this->assertSame(1000, (int) BudgetBucket::query()->where('bucket_key', $key)->where('period_key', $period)->value('spent_vnd'));
        }
    }

    public function test_index_only_returns_partial_fragment_for_ajax_requests(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $full = $this->get(route('wallet.index', ['partial' => 1]))->assertOk();
        $full->assertSee('<html', false)->assertSee('data-wallet-root', false);

        $fragment = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('wallet.index', ['partial' => 1]))
            ->assertOk();
        $fragment->assertSee('data-wallet-content', false)->assertDontSee('<html', false);
    }

    public function test_transaction_detail_renders_full_layout_on_direct_request_and_fragment_for_ajax(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $transaction = app(WalletService::class)->recordLedgerEntry(
            $user,
            WalletTransaction::TYPE_ADMIN_ADJUST,
            WalletTransaction::BUCKET_AVAILABLE,
            10000,
            null,
            'Direct detail reason',
            $admin,
        );
        $this->actingAs($user);

        $direct = $this->get(route('wallet.transaction', $transaction->id))->assertOk();
        $direct->assertSee('<html', false)
            ->assertSee('data-wallet-detail-page', false)
            ->assertSee('Điều chỉnh số dư');

        $fragment = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('wallet.transaction', $transaction->id))
            ->assertOk();
        $fragment->assertSee('wallet-detail-content', false)->assertDontSee('<html', false);
    }

    public function test_withdrawal_detail_renders_full_layout_on_direct_request_and_fragment_for_ajax(): void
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
            'transfer_code' => 'DETAIL1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $this->actingAs($user);

        $direct = $this->get(route('wallet.withdrawal', $withdrawal->id))->assertOk();
        $direct->assertSee('<html', false)
            ->assertSee('data-wallet-detail-page', false)
            ->assertSee('DETAIL1');

        $fragment = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('wallet.withdrawal', $withdrawal->id))
            ->assertOk();
        $fragment->assertSee('wallet-detail-content', false)->assertDontSee('<html', false);
    }

    public function test_withdrawal_eligibility_exposes_ready_to_withdraw_for_every_required_condition(): void
    {
        $wallet = app(WalletService::class);

        $ready = $this->member();
        $readyEligibility = $wallet->getWithdrawalEligibility($ready);
        $this->assertTrue($readyEligibility['can_withdraw']);
        $this->assertTrue($readyEligibility['ready_to_withdraw']);
        $this->assertTrue($readyEligibility['has_bank_info']);
        $this->assertTrue($readyEligibility['has_verification_method']);

        $noBank = $this->member([
            'bank_code' => null,
            'bank_account_number' => null,
            'bank_account_name' => null,
        ]);
        $noBankEligibility = $wallet->getWithdrawalEligibility($noBank);
        $this->assertFalse($noBankEligibility['ready_to_withdraw']);
        $this->assertFalse($noBankEligibility['has_bank_info']);
        $this->actingAs($noBank)->postJson(route('wallet.preview'), ['amount_vnd' => 50001])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('bank_code');

        $noMethod = $this->member(['telegram_id' => null]);
        $noMethodEligibility = $wallet->getWithdrawalEligibility($noMethod);
        $this->assertFalse($noMethodEligibility['ready_to_withdraw']);
        $this->assertFalse($noMethodEligibility['has_verification_method']);
        $this->actingAs($noMethod)->postJson(route('wallet.preview'), [
            'amount_vnd' => 50001,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Nguyen Van An',
        ])->assertUnprocessable()->assertJsonPath('message', 'Thêm một phương thức xác minh trong hồ sơ trước khi rút tiền.');

        AppSetting::current()->update(['bank_cooldown_hours' => 24]);
        $cooling = $this->member(['bank_changed_at' => now()]);
        $coolingEligibility = $wallet->getWithdrawalEligibility($cooling);
        $this->assertFalse($coolingEligibility['ready_to_withdraw']);
        $this->assertTrue($coolingEligibility['bank_in_cooldown']);
        $this->actingAs($cooling)->postJson(route('wallet.preview'), [
            'amount_vnd' => 50001,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Nguyen Van An',
        ])->assertUnprocessable()->assertJsonValidationErrors('bank_code');

        $this->actingAs($ready)->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Đủ điều kiện rút tiền');
    }

    public function test_wallet_summary_does_not_claim_ready_when_bank_or_verification_method_is_missing(): void
    {
        $noBank = $this->member([
            'bank_code' => null,
            'bank_account_number' => null,
            'bank_account_name' => null,
        ]);
        $this->actingAs($noBank)->get(route('wallet.index'))
            ->assertOk()
            ->assertDontSee('Đủ điều kiện rút tiền')
            ->assertSee('thêm tài khoản ngân hàng nhận tiền');

        $noMethod = $this->member(['telegram_id' => null]);
        $this->actingAs($noMethod)->get(route('wallet.index'))
            ->assertOk()
            ->assertDontSee('Đủ điều kiện rút tiền')
            ->assertSee('thêm phương thức xác minh Google hoặc Telegram');

        AppSetting::current()->update(['bank_cooldown_hours' => 24]);
        $cooling = $this->member(['bank_changed_at' => now()]);
        $this->actingAs($cooling)->get(route('wallet.index'))
            ->assertOk()
            ->assertDontSee('Đủ điều kiện rút tiền')
            ->assertSee('Tài khoản nhận tiền mới khả dụng từ');

        AppSetting::current()->update(['bank_cooldown_hours' => 0]);
        $ready = $this->member();
        $this->actingAs($ready)->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Đủ điều kiện rút tiền');
    }

    public function test_ledger_rejects_amounts_and_balances_beyond_safe_bounds_without_mutation(): void
    {
        $user = User::factory()->create(['available_balance' => 1000]);
        $wallet = app(WalletService::class);

        try {
            $wallet->recordLedgerEntry($user, WalletTransaction::TYPE_ADMIN_ADJUST, WalletTransaction::BUCKET_AVAILABLE, PHP_INT_MAX);
            $this->fail('Expected oversized ledger amount to be rejected.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $this->assertSame(1000, $user->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::count());

        $user->forceFill(['available_balance' => WalletService::MAX_BALANCE_VND])->save();
        try {
            $wallet->recordLedgerEntry($user, WalletTransaction::TYPE_ADMIN_ADJUST, WalletTransaction::BUCKET_AVAILABLE, 1);
            $this->fail('Expected overflowed balance to be rejected.');
        } catch (DomainException) {
            // expected
        }
        $this->assertSame(WalletService::MAX_BALANCE_VND, (int) $user->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_admin_wallet_adjustment_records_admin_audit_log(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create(['available_balance' => 5000]);
        $this->actingAs($admin);

        $transaction = app(WalletService::class)->adjustBalance($user, WalletTransaction::BUCKET_AVAILABLE, 10000, 'Bù đơn thiếu', $admin);

        $log = AdminAuditLog::query()->where('action', 'wallet.adjusted')->sole();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame($user->getMorphClass(), $log->subject_type);
        $this->assertSame($user->id, $log->subject_id);
        $this->assertSame('Bù đơn thiếu', $log->reason);
        $this->assertSame(5000, $log->old_values_json['balance_vnd']);
        $this->assertSame(15000, $log->new_values_json['balance_vnd']);
        $this->assertSame($transaction->id, $log->new_values_json['transaction_id']);
    }

    public function test_admin_unlock_hook_failure_rolls_back_unlock_and_ledger(): void
    {
        $user = User::factory()->create(['pending_balance' => 30000, 'available_balance' => 0]);
        $admin = User::factory()->create(['is_admin' => true]);
        $order = CashbackOrder::create([
            'user_id' => $user->id,
            'unique_item_key' => 'wallet-hardening-unlock',
            'order_id' => 'HARDENING1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'net_commission_vnd' => 0,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 30000,
            'unlocked_amount_vnd' => 0,
        ]);
        $this->mock(OrderMonetizationHookService::class, function ($mock): void {
            $mock->shouldReceive('onOrderUnlocked')->once()->andThrow(new RuntimeException('Hook failed'));
        });

        try {
            app(WalletService::class)->unlockOrder($order, $admin, notifyTelegram: false);
            $this->fail('Expected hook failure to propagate.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
        $this->assertSame(0, (int) $order->fresh()->unlocked_amount_vnd);
        $this->assertSame(30000, $user->fresh()->pending_balance);
        $this->assertSame(0, $user->fresh()->available_balance);
        $this->assertSame(0, WalletTransaction::count());
    }
}

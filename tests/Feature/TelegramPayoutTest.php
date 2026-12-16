<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\SecurityEmailDelivery;
use App\Services\WalletService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class TelegramPayoutTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = '/api/telegram/mini-app/payout';

    private array $codes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123456:payout-fixture', 'services.telegram.mini_app_enabled' => true, 'services.telegram.financial_writes_enabled' => true, 'app.url' => 'https://example.test']);
        AppSetting::clearCache();
        AppSetting::current()->update(['first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000, 'bank_cooldown_hours' => 24]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        $this->mock(SecurityEmailDelivery::class, function ($mock): void {
            $mock->shouldReceive('send')->andReturnUsing(function ($email, $purpose, $otp): void {
                $this->codes[$purpose] = $otp;
            });
        });
    }

    public function test_telegram_only_enrolls_verified_email_then_bank_with_bound_code_and_cooldown(): void
    {
        $user = $this->member(810001, ['email' => null, 'email_verified_at' => null, 'password' => null, 'bank_code' => null, 'bank_account_number' => null, 'bank_account_name' => null]);
        $this->withToken($this->launch($user))->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertForbidden();
        $email = ['email' => 'New@Example.test'];
        $challenge = $this->postJson(self::PREFIX.'/email/send', $email)->assertOk()->json('challenge');
        $this->assertNull($user->fresh()->email);
        $this->postJson(self::PREFIX.'/email/verify', [...$email, 'challenge' => $challenge, 'otp' => $this->wrong($this->codes['xác minh email'])])->assertUnprocessable();
        $this->postJson(self::PREFIX.'/email/verify', [...$email, 'challenge' => $challenge, 'otp' => $this->codes['xác minh email']])->assertOk()->assertJsonPath('verified', true);
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull($user->fresh()->password);
        $this->postJson(self::PREFIX.'/email/send', ['email' => 'different@example.test'])->assertUnprocessable();
        $bank = ['bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'Nguyễn Văn An', 'confirmed' => true];
        $challenge = $this->postJson(self::PREFIX.'/bank/send', $bank)->assertOk()->json('challenge');
        $proof = ['challenge' => $challenge, 'otp' => $this->codes['thay đổi ngân hàng']];
        $this->postJson(self::PREFIX.'/bank/save', [...$bank, ...$proof, 'bank_account_number' => '1234567891'])->assertUnprocessable();
        $this->postJson(self::PREFIX.'/bank/save', [...$bank, ...$proof])->assertOk()->assertJsonPath('bank.number', '•••• 7890')->assertJsonPath('bank.verified', false)->assertDontSee('1234567890');
        $this->assertSame('1234567890', $user->fresh()->bank_account_number);
        $this->assertNotSame('1234567890', $user->fresh()->getRawOriginal('bank_account_number'));
        $this->assertNotNull($user->fresh()->bank_changed_at);
        $this->postJson(self::PREFIX.'/bank/save', [...$bank, ...$proof])->assertUnprocessable();
        $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertConflict();
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_withdrawal_email_otp_is_bound_atomic_idempotent_and_shared_with_web(): void
    {
        $user = $this->member(810002);
        $token = $this->launch($user);
        $this->withToken($token)->getJson(self::PREFIX.'/info')->assertOk()->assertJsonPath('email_verified', true)->assertJsonPath('bank.number', '•••• 7890');
        $preview = $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60001, 'fee_vnd' => 0])->assertOk()->assertJsonPath('fee', 1000)->assertJsonPath('net', 59001)->json();
        $payload = ['confirmation' => $preview['confirmation']];
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => '000000'])->assertConflict();
        $this->postJson(self::PREFIX.'/otp', $payload)->assertOk()->assertJsonPath('channel', 'email');
        $this->postJson(self::PREFIX.'/otp', $payload)->assertUnprocessable();
        $code = $this->codes['rút tiền'];
        $challenge = WithdrawalOtpChallenge::firstOrFail();
        $this->assertNotSame($code, $challenge->otp_hash);
        $this->assertNotNull($challenge->delivered_at);
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $this->wrong($code)])->assertConflict();
        $this->assertSame(1, $challenge->fresh()->attempts);
        $receipt = $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertOk()->assertJsonPath('status', 'pending')->json();
        $this->assertMatchesRegularExpression('/^RT[0-9]{10}$/D', $receipt['code']);
        $this->assertSame(39999, $user->fresh()->available_balance);
        $this->assertNotNull($challenge->fresh()->consumed_at);
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertOk()->assertJsonPath('id', $receipt['id']);
        $this->getJson(self::PREFIX.'/status?key='.$preview['key'])->assertOk()->assertJsonPath('found', true)->assertJsonPath('id', $receipt['id']);
        $this->assertDatabaseCount('withdrawals', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->getJson('/api/telegram/mini-app/finance/wallet')->assertOk()->assertJsonPath('balances.held', 60001)->assertJsonPath('balances.available', 39999);
        $this->actingAs($user)->get(route('wallet.index'))->assertOk();
        $this->assertSame(39999, $user->fresh()->available_balance);
    }

    public function test_failed_delivery_and_five_wrong_attempts_fail_closed(): void
    {
        $user = $this->member(810003);
        $this->withToken($this->launch($user));
        $preview = $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $payload = ['confirmation' => $preview['confirmation']];
        $this->mock(SecurityEmailDelivery::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andThrow(ValidationException::withMessages(['otp' => 'Mail unavailable']));
        });
        $this->postJson(self::PREFIX.'/otp', $payload)->assertUnprocessable();
        $this->assertNull(WithdrawalOtpChallenge::firstOrFail()->delivered_at);
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => '000000'])->assertConflict();
        $this->travel(61)->seconds();
        $this->mock(SecurityEmailDelivery::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($email, $purpose, $otp): void {
                $this->codes[$purpose] = $otp;
            });
        });
        $this->postJson(self::PREFIX.'/otp', $payload)->assertOk();
        $code = $this->codes['rút tiền'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $this->wrong($code)])->assertConflict();
        }
        $this->assertSame(5, WithdrawalOtpChallenge::firstOrFail()->attempts);
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertConflict();
        $this->assertSame(100000, $user->fresh()->available_balance);
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_session_binding_email_uniqueness_and_bank_change_invalidate_preview(): void
    {
        $user = $this->member(810004);
        $other = $this->member(810005, ['email' => null, 'email_verified_at' => null]);
        $token = $this->launch($user);
        $this->withToken($token);
        $preview = $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $this->postJson(self::PREFIX.'/otp', ['confirmation' => $preview['confirmation']])->assertOk();
        $code = $this->codes['rút tiền'];
        $this->withToken($this->launch($user))->postJson(self::PREFIX.'/confirm', ['confirmation' => $preview['confirmation'], 'otp' => $code])->assertUnprocessable();
        $this->withToken($this->launch($other))->postJson(self::PREFIX.'/email/send', ['email' => strtoupper($user->email)])->assertUnprocessable();
        $this->getJson(self::PREFIX.'/status?key='.$preview['key'])->assertOk()->assertJsonPath('found', false);
        $user->update(['bank_account_number' => '9999999999']);
        $this->withToken($token)->postJson(self::PREFIX.'/confirm', ['confirmation' => $preview['confirmation'], 'otp' => $code])->assertConflict();
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertSame(100000, $user->fresh()->available_balance);
        config(['services.telegram.financial_writes_enabled' => false]);
        $this->getJson(self::PREFIX.'/info')->assertServiceUnavailable();
    }

    public function test_web_requires_email_when_rollout_enabled_and_rejects_legacy_methods(): void
    {
        $user = $this->member(810006);
        $this->actingAs($user);
        $this->get(route('wallet.index'))->assertOk();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $preview = $this->postJson(route('wallet.preview'), ['amount_vnd' => 60000])->assertOk()->assertJsonPath('methods', ['email'])->json();
        $payload = ['confirmation' => $preview['token']];
        $this->postJson(route('wallet.withdraw.otp'), [...$payload, 'method' => 'telegram'])->assertUnprocessable();
        $this->postJson(route('wallet.withdraw'), [...$payload, 'method' => 'google'])->assertUnprocessable();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(route('wallet.withdraw.otp'), [...$payload, 'method' => 'email'])->assertOk();
        $this->postJson(route('wallet.withdraw'), [...$payload, 'method' => 'email', 'otp' => $this->codes['rút tiền']])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(40000, $user->fresh()->available_balance);
    }

    public function test_otp_consumption_rolls_back_if_ledger_write_fails(): void
    {
        $user = $this->member(810007);
        $this->withToken($this->launch($user));
        $preview = $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $payload = ['confirmation' => $preview['confirmation']];
        $this->postJson(self::PREFIX.'/otp', $payload)->assertOk();
        WalletTransaction::creating(function (): never {
            throw new \RuntimeException('Fixture write failure');
        });
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $this->codes['rút tiền']])->assertServiceUnavailable();
        $this->assertNull(WithdrawalOtpChallenge::firstOrFail()->consumed_at);
        $this->assertSame(100000, $user->fresh()->available_balance);
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_expiry_and_changed_balance_or_fee_block_confirmation(): void
    {
        $user = $this->member(810008);
        $this->withToken($this->launch($user));
        $preview = $this->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $payload = ['confirmation' => $preview['confirmation']];
        $this->postJson(self::PREFIX.'/otp', $payload)->assertOk();
        $code = $this->codes['rút tiền'];
        AppSetting::current()->update(['withdrawal_fee_vnd' => 1200]);
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertConflict();
        AppSetting::current()->update(['withdrawal_fee_vnd' => 1000]);
        $user->forceFill(['available_balance' => 99999])->save();
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertConflict();
        $user->forceFill(['available_balance' => 100000])->save();
        $this->travel(6)->minutes();
        $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $code])->assertConflict();
        $this->assertNull(WithdrawalOtpChallenge::firstOrFail()->consumed_at);
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertSame(100000, $user->fresh()->available_balance);
    }

    public function test_web_only_account_can_verify_email_without_telegram(): void
    {
        $user = User::factory()->acceptedTerms()->create(['email_verified_at' => null, 'telegram_id' => null, 'available_balance' => 100000]);
        $this->actingAs($user)->get(route('profile.email.form'))->assertOk()->assertSee('Xác minh email');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $challenge = $this->postJson(route('profile.email.send'), ['email' => $user->email])->assertOk()->json('challenge');
        $this->postJson(route('profile.email.confirm'), ['email' => $user->email, 'challenge' => $challenge, 'otp' => $this->codes['xác minh email']])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull($user->fresh()->telegram_id);
    }

    public function test_bank_removal_requires_bound_email_code(): void
    {
        $user = $this->member(810009);
        $this->withToken($this->launch($user));
        $data = ['remove' => true, 'confirmed' => true];
        $challenge = $this->postJson(self::PREFIX.'/bank/send', $data)->assertOk()->json('challenge');
        $this->postJson(self::PREFIX.'/bank/save', [...$data, 'challenge' => $challenge, 'otp' => $this->codes['thay đổi ngân hàng']])->assertOk()->assertJsonPath('bank', null);
        $this->assertNull($user->fresh()->bank_account_number);
        $this->assertDatabaseCount('withdrawals', 0);
    }

    public function test_real_mailer_uses_array_transport_in_testing(): void
    {
        config(['mail.default' => 'array']);
        (new SecurityEmailDelivery)->send('fixture@example.test', 'xác minh email', '123456');
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_real_mailer_refuses_log_transport(): void
    {
        config(['mail.default' => 'log']);
        try {
            (new SecurityEmailDelivery)->send('fixture@example.test', 'xác minh email', '123456');
            $this->fail('Log transport was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('otp', $e->errors());
        }
    }

    public function test_http_payout_otp_flows_end_to_end_through_security_email_delivery_and_gmail_smtp(): void
    {
        // Restore the real SecurityEmailDelivery service (bypassing setUp mock) to verify full wiring.
        $this->app->instance(SecurityEmailDelivery::class, new SecurityEmailDelivery);

        $appPassword = 'e2egmailpass1234';
        DB::table('gmail_smtp_settings')->insert([
            'id' => 1,
            'email' => 'noreply@example.test',
            'encrypted_password' => Crypt::encryptString($appPassword),
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config(['mail.default' => 'log']);

        $capturedBody = null;
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $callback) use (&$capturedBody) {
            $capturedBody = $body;

            return Mockery::mock(SentMessage::class);
        });
        Mail::shouldReceive('build')->once()->with(Mockery::on(static fn (array $config): bool => ($config['transport'] ?? null) === 'smtp'
            && ($config['scheme'] ?? null) === 'smtps'
            && ($config['host'] ?? null) === 'smtp.gmail.com'
            && ($config['port'] ?? null) === 465
            && ($config['timeout'] ?? null) === 15
            && ($config['username'] ?? null) === 'noreply@example.test'
            && ($config['password'] ?? null) === $appPassword))->andReturn($mailer);

        $user = $this->member(810010, ['email' => 'real-flow@example.test']);
        $token = $this->launch($user);
        $preview = $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $payload = ['confirmation' => $preview['confirmation']];

        $this->postJson(self::PREFIX.'/otp', $payload)->assertOk()->assertJsonPath('channel', 'email');
        $this->assertNotNull($capturedBody);
        $this->assertSame(1, preg_match('/\b(\d{6})\b/', (string) $capturedBody, $matches));
        $otp = $matches[1];

        $receipt = $this->postJson(self::PREFIX.'/confirm', [...$payload, 'otp' => $otp])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->json();

        $this->assertMatchesRegularExpression('/^RT[0-9]{10}$/D', $receipt['code']);
        $this->assertSame(40000, $user->fresh()->available_balance);
        $this->assertNotNull(WithdrawalOtpChallenge::firstOrFail()->delivered_at);
        $this->assertNotNull(WithdrawalOtpChallenge::firstOrFail()->consumed_at);
        $this->assertDatabaseCount('withdrawals', 1);
    }

    public function test_bank_cooldown_exact_boundary_blocks_one_second_before_and_allows_after(): void
    {
        $this->freezeTime();
        AppSetting::current(true)->update(['bank_cooldown_hours' => 24, 'first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000]);
        $user = $this->member(810011, ['bank_changed_at' => now()]);

        // Exactly 1 second before 24h expiry -> still blocked (fresh session at T-1s).
        $this->travel(86399)->seconds();
        $token = $this->launch($user);
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 50000])->assertConflict();

        // 1 second past 24h expiry (still inside the same 30-min Mini App session) -> allowed.
        $this->travel(2)->seconds();
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 50000])->assertOk();
    }

    public function test_subsequent_withdrawal_minimum_and_negative_clawback_balance_enforcement(): void
    {
        AppSetting::current(true)->update([
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 1000,
            'bank_cooldown_hours' => 0,
        ]);

        $user = $this->member(810012, ['available_balance' => 45000]);
        $token = $this->launch($user);

        // First withdrawal requires 50,000 -> 45,000 rejected.
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 45000])->assertConflict();

        // After one paid withdrawal, subsequent minimum drops to 10,000.
        Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 1000,
            'net_amount_vnd' => 49000,
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'RT8100120001',
            'status' => Withdrawal::STATUS_PAID,
        ]);
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 9999])->assertConflict();
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 10000])->assertOk()->assertJsonPath('net', 9000);

        // Clawback driving available_balance negative must block all withdrawals.
        app(WalletService::class)->deductClawback($user, 60000, note: 'Clawback exceeds balance');
        $this->assertSame(-15000, $user->fresh()->available_balance);
        $this->withToken($token)->postJson(self::PREFIX.'/preview', ['amount_vnd' => 10000])->assertConflict();

        try {
            app(WalletService::class)->createWithdrawal($user->fresh(), 10000);
            $this->fail('Negative available balance was allowed to withdraw.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('không đủ', $e->getMessage());
        }
        $this->assertSame(1, Withdrawal::query()->where('user_id', $user->id)->count());
    }

    private function member(int $id, array $overrides = []): User
    {
        return User::factory()->acceptedTerms()->create(array_replace(['telegram_id' => $id, 'available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'NGUYEN VAN AN'], $overrides));
    }

    private function launch(User $user): string
    {
        $fields = ['auth_date' => (string) now()->timestamp, 'query_id' => (string) Str::uuid(), 'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'Minh'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:payout-fixture', 'WebAppData', true));

        return $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
    }

    private function wrong(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }
}

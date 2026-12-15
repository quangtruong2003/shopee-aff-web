<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\MemberRiskEvent;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WalletOpeningReconciliation;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AccountMergeService;
use App\Services\LedgerIntegrity;
use App\Services\MemberRiskEngine;
use App\Services\MiniAppSecurityCode;
use App\Services\OtpCodeGenerator;
use App\Services\SecurityEmailDelivery;
use App\Services\TelegramRuntime;
use App\Services\WalletService;
use App\Services\WithdrawalOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use LogicException;
use Tests\TestCase;

class Track1FinanceRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const MINI_PREFIX = '/api/telegram/mini-app';

    /** @var array<string, array{email: string, otp: string}> */
    private array $sentEmails = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.bot_token' => '123456:track1-fixture',
            'services.telegram.mini_app_enabled' => true,
            'services.telegram.withdrawals_enabled' => true,
            'services.telegram.financial_writes_enabled' => true,
            'services.telegram.account_merge_enabled' => true,
            'app.url' => 'https://fixture.example.test',
            'mail.default' => 'array',
        ]);
        AppSetting::clearCache();
        AppSetting::current()->update([
            'first_withdrawal_min_vnd' => 50000,
            'withdrawal_fee_vnd' => 1000,
            'bank_cooldown_hours' => 0,
            'profile_reauth_required' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    private function captureSecurityEmails(): void
    {
        $this->sentEmails = [];
        $this->mock(SecurityEmailDelivery::class, function ($mock): void {
            $mock->shouldReceive('send')->andReturnUsing(function (string $email, string $purpose, string $otp): void {
                $this->sentEmails[$purpose] = ['email' => $email, 'otp' => $otp];
            });
        });
    }

    public function test_a01_dark_launch_keeps_web_withdrawals_and_email_verify_working_while_mini_app_payout_stays_dark(): void
    {
        $this->captureSecurityEmails();
        config([
            'services.telegram.financial_writes_enabled' => false,
            'services.telegram.withdrawals_enabled' => true,
            'mail.default' => 'smtp',
        ]);

        $webUser = User::factory()->acceptedTerms()->create([
            'telegram_id' => 701001,
            'email' => 'darklaunch@example.test',
            'email_verified_at' => null,
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        app(WalletService::class)->recordLedgerEntry($webUser, 'admin_adjust', 'available', 100000);
        $miniToken = $this->launchMiniApp($webUser);

        app()->instance('env', 'production');
        try {
            $this->assertTrue(TelegramRuntime::emailRequired());
            $this->assertTrue(TelegramRuntime::withdrawalAvailable());
            $this->assertFalse(TelegramRuntime::miniAppPayoutAvailable());

            // Mini App payout stays dark-launched (503).
            $this->withToken($miniToken)->getJson(self::MINI_PREFIX.'/payout/info')->assertStatus(503);

            // Web /profile/verify-email works even while financial_writes_enabled=false.
            $this->actingAs($webUser)->get(route('profile.email.form'))->assertOk();
            $csrf = session()->token();
            $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
            $challenge = $this->withHeader('X-CSRF-TOKEN', $csrf)
                ->postJson(route('profile.email.send'), ['email' => 'darklaunch@example.test'])
                ->assertOk()
                ->json('challenge');
            $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('profile.email.confirm'), [
                'email' => 'darklaunch@example.test',
                'challenge' => $challenge,
                'otp' => $this->sentEmails['xác minh email']['otp'],
            ])->assertOk();
            $this->assertNotNull($webUser->fresh()->email_verified_at);

            // Web withdrawal succeeds via fail-closed Email OTP (no legacy fallback).
            $preview = $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('wallet.preview'), ['amount_vnd' => 60000])
                ->assertOk()
                ->assertJsonPath('methods', ['email'])
                ->json();
            $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('wallet.withdraw.otp'), ['confirmation' => $preview['token'], 'method' => 'telegram'])
                ->assertUnprocessable();
            $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('wallet.withdraw.otp'), ['confirmation' => $preview['token'], 'method' => 'email'])
                ->assertOk();
            $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('wallet.withdraw'), [
                'confirmation' => $preview['token'],
                'method' => 'email',
                'otp' => $this->sentEmails['rút tiền']['otp'],
            ])->assertOk()->assertJsonPath('status', 'pending');

            // Admin pause on withdrawals_enabled blocks Web withdrawals.
            $admin = User::factory()->create(['is_admin' => true]);
            TelegramRuntime::pause($admin, 'withdrawals_enabled', true, 'Tam dung rut tien de bao tri he thong.');
            $this->assertFalse(TelegramRuntime::withdrawalAvailable());
            $this->withHeader('X-CSRF-TOKEN', $csrf)->postJson(route('wallet.preview'), ['amount_vnd' => 50000])->assertStatus(503);

            // Resume flag but switch to log mailer -> fail-closed.
            TelegramRuntime::pause($admin, 'withdrawals_enabled', false, 'Mo lai rut tien sau bao tri he thong.');
            config(['mail.default' => 'log']);
            $this->assertFalse(TelegramRuntime::withdrawalAvailable());
        } finally {
            app()->instance('env', 'testing');
        }
    }

    public function test_a02_unverified_email_typo_can_be_corrected_safely_while_verified_email_stays_locked(): void
    {
        $this->captureSecurityEmails();

        // 1. Passwordless user with unverified typo email can fix directly.
        $telegramOnly = User::factory()->acceptedTerms()->create([
            'telegram_id' => 702001,
            'email' => 'typo@gmial.test',
            'email_verified_at' => null,
            'password' => null,
        ]);
        $token = $this->launchMiniApp($telegramOnly);
        $challenge = $this->withToken($token)
            ->postJson(self::MINI_PREFIX.'/payout/email/send', ['email' => 'fixed@gmail.test'])
            ->assertOk()
            ->json('challenge');
        $this->postJson(self::MINI_PREFIX.'/payout/email/verify', [
            'email' => 'fixed@gmail.test',
            'challenge' => $challenge,
            'otp' => $this->sentEmails['xác minh email']['otp'],
        ])->assertOk();
        $this->assertSame('fixed@gmail.test', $telegramOnly->fresh()->email);
        $this->assertNotNull($telegramOnly->fresh()->email_verified_at);

        // Verified email stays immutable.
        $this->postJson(self::MINI_PREFIX.'/payout/email/send', ['email' => 'another@gmail.test'])->assertUnprocessable();

        // 2. Password user changing unverified typo email MUST provide current_password.
        $webMember = User::factory()->acceptedTerms()->create([
            'email' => 'mistyped@gmial.test',
            'email_verified_at' => null,
            'password' => 'MySecurePass-42',
            'telegram_id' => null,
        ]);
        $this->actingAs($webMember)->get(route('profile.email.form'))->assertOk()->assertSee('current_password', false);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        $this->postJson(route('profile.email.send'), ['email' => 'correct@gmail.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        $this->postJson(route('profile.email.send'), ['email' => 'correct@gmail.test', 'current_password' => 'wrong-pass'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $webChallenge = $this->postJson(route('profile.email.send'), [
            'email' => 'correct@gmail.test',
            'current_password' => 'MySecurePass-42',
        ])->assertOk()->json('challenge');
        $this->postJson(route('profile.email.confirm'), [
            'email' => 'correct@gmail.test',
            'challenge' => $webChallenge,
            'otp' => $this->sentEmails['xác minh email']['otp'],
        ])->assertOk();
        $this->assertSame('correct@gmail.test', $webMember->fresh()->email);
        $this->assertNotNull($webMember->fresh()->email_verified_at);
    }

    public function test_a03_web_only_verified_email_member_can_reauth_bank_via_email_otp(): void
    {
        $this->captureSecurityEmails();
        $user = User::factory()->acceptedTerms()->create([
            'email' => 'webonly@example.test',
            'email_verified_at' => now(),
            'telegram_id' => null,
            'google_id' => null,
        ]);

        $this->actingAs($user)
            ->get(route('profile.edit', ['section' => 'bank']))
            ->assertOk()
            ->assertSee('Gửi mã qua Email');

        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->getJson(route('profile.bank'))->assertUnprocessable();

        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'email'])->assertOk();
        $code = $this->sentEmails['xác minh tài khoản nhận tiền']['otp'] ?? null;
        $this->assertNotNull($code);

        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertOk();
        $this->get(route('profile.bank'))->assertOk();
        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '1122334455',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertOk();
        $this->assertSame('1122334455', $user->fresh()->bank_account_number);

        // Replay must fail.
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertUnprocessable();
    }

    public function test_a05_runtime_pause_on_account_merge_falls_back_to_legacy_telegram_link_instead_of_503(): void
    {
        AppSetting::current()->update(['telegram_bot_username' => 'FixtureBot']);
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => null, 'password' => 'ValidPass-123']);

        TelegramRuntime::pause($admin, 'account_merge_enabled', true, 'Tam dung hop nhat tai khoan de kiem tra.');

        $this->actingAs($member);
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'ValidPass-123'])->assertOk();
        $response = $this->postJson(route('profile.telegram.link'))->assertOk();
        $this->assertStringStartsWith('https://t.me/FixtureBot?start=link_', (string) $response->json('telegram_url'));
    }

    public function test_a06_lost_telegram_verified_email_recovery_anti_enumeration_admin_rejection_and_session_revocation(): void
    {
        $this->captureSecurityEmails();
        config(['session.driver' => 'database']);

        $member = User::factory()->acceptedTerms()->create([
            'email' => 'losttg@example.test',
            'email_verified_at' => now(),
            'telegram_id' => 706001,
            'telegram_username' => 'old_tg',
            'password' => null,
            'remember_token' => 'old-remember-token',
        ]);
        $unverified = User::factory()->acceptedTerms()->create(['email' => 'unverified@example.test', 'email_verified_at' => null]);
        $admin = User::factory()->acceptedTerms()->create(['email' => 'admin-rec@example.test', 'email_verified_at' => now(), 'is_admin' => true]);
        $canonical = User::factory()->acceptedTerms()->create();
        $merged = User::factory()->acceptedTerms()->create(['email' => 'merged-rec@example.test', 'email_verified_at' => now()]);
        $merged->forceFill(['merged_into_user_id' => $canonical->id])->save();

        // Seed active Mini App session, Web DB session, link token, and bot conversation for $member.
        $miniToken = $this->launchMiniApp($member);
        DB::table('sessions')->insert([
            'id' => 'old-web-session-id-1',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Fixture Browser',
            'payload' => 'serialized',
            'last_activity' => now()->timestamp,
        ]);
        DB::table('telegram_conversations')->insert([
            'telegram_id' => $member->telegram_id,
            'user_id' => $member->id,
            'screen' => 'home',
            'version' => 'v1',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Anti-enumeration: non-existent, unverified, admin, merged all get indistinguishable 200 and ZERO emails sent.
        $this->get(route('password.request'))->assertOk()->assertSee('Google hoặc Telegram');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $expectedMsg = null;
        foreach (['nobody@example.test', $unverified->email, $admin->email, $merged->email] as $probe) {
            $res = $this->postJson(route('account.recovery.send'), ['email' => $probe])->assertOk();
            $this->assertTrue($res->json('sent'));
            $this->assertTrue(Str::isUuid((string) $res->json('challenge')));
            $expectedMsg ??= $res->json('message');
            $this->assertSame($expectedMsg, $res->json('message'));
        }
        $this->assertEmpty($this->sentEmails);

        // Eligible verified member gets the exact same response shape AND receives OTP.
        $res = $this->postJson(route('account.recovery.send'), ['email' => 'LOSTTG@example.test'])->assertOk();
        $this->assertSame($expectedMsg, $res->json('message'));
        $challenge = (string) $res->json('challenge');
        $otp = $this->sentEmails['khôi phục tài khoản']['otp'] ?? null;
        $this->assertNotNull($otp);

        // Admin cannot be recovered even with fake challenge.
        $this->postJson(route('account.recovery.verify'), [
            'email' => $admin->email,
            'challenge' => (string) Str::uuid(),
            'otp' => '123456',
            'password' => 'FreshPassword-2026',
            'password_confirmation' => 'FreshPassword-2026',
        ])->assertUnprocessable();

        // Happy path recovery with unlink_telegram=true.
        $this->postJson(route('account.recovery.verify'), [
            'email' => $member->email,
            'challenge' => $challenge,
            'otp' => $otp,
            'password' => 'RecoveredSecret-99',
            'password_confirmation' => 'RecoveredSecret-99',
            'unlink_telegram' => true,
        ])->assertOk()->assertJsonPath('recovered', true)->assertJsonPath('unlinked_telegram', true);

        $fresh = $member->fresh();
        $this->assertTrue(Hash::check('RecoveredSecret-99', (string) $fresh->password));
        $this->assertNull($fresh->telegram_id);
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-web-session-id-1']);
        $this->assertDatabaseCount('telegram_conversations', 0);
        $this->withToken($miniToken)->getJson(self::MINI_PREFIX.'/account')->assertUnauthorized();

        // User can now log in via password!
        $this->post(route('login.store'), ['email' => $member->email, 'password' => 'RecoveredSecret-99'])
            ->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($fresh);
    }

    public function test_sec03_cross_channel_session_revocation_and_mini_app_web_sessions_and_unlink(): void
    {
        $this->captureSecurityEmails();
        config(['session.driver' => 'database']);

        $user = User::factory()->acceptedTerms()->create([
            'telegram_id' => 703001,
            'email' => 'sessions@example.test',
            'email_verified_at' => now(),
            'password' => 'CurrentPass-123',
            'remember_token' => 'init-remember',
        ]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 703002]);

        // 1. Web password update revokes active Mini App sessions.
        $miniToken1 = $this->launchMiniApp($user);
        $this->actingAs($user);
        $this->postJson(route('profile.reauth'), ['scope' => 'password', 'current_password' => 'CurrentPass-123'])->assertOk();
        $this->patchJson(route('profile.password.update'), [
            'password' => 'TestPass1111',
            'password_confirmation' => 'TestPass1111',
        ])->assertOk();
        $this->withToken($miniToken1)->getJson(self::MINI_PREFIX.'/account')->assertUnauthorized();

        // 2. Mini App lists ISO-8601 Mini App sessions + hashed web_sessions (no raw session ID!).
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $miniToken2 = $this->launchMiniApp($user);
        DB::table('sessions')->insert([
            ['id' => 'raw-secret-web-sid-a', 'user_id' => $user->id, 'ip_address' => '203.0.113.45', 'user_agent' => 'Chrome Test', 'payload' => 'p', 'last_activity' => now()->timestamp],
            ['id' => 'raw-secret-web-sid-b', 'user_id' => $user->id, 'ip_address' => '203.0.113.46', 'user_agent' => 'Safari Test', 'payload' => 'p', 'last_activity' => now()->timestamp],
            ['id' => 'other-user-web-sid', 'user_id' => $other->id, 'ip_address' => '198.51.100.9', 'user_agent' => 'Other UA', 'payload' => 'p', 'last_activity' => now()->timestamp],
        ]);

        $list = $this->withToken($miniToken2)->getJson(self::MINI_PREFIX.'/sessions')
            ->assertOk()
            ->assertDontSee('raw-secret-web-sid-a')
            ->assertDontSee('raw-secret-web-sid-b')
            ->assertJsonPath('can_unlink_telegram', true)
            ->assertJsonPath('can_unlink_google', false)
            ->json();

        $this->assertCount(2, $list['web_sessions']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $list['web_sessions'][0]['hash']);
        $this->assertSame('203.0.113.x', $list['web_sessions'][0]['ip_masked']);
        $this->assertStringContainsString('T', $list['sessions'][0]['created_at']);
        $this->assertStringContainsString('T', $list['web_sessions'][0]['last_active_at']);

        // Revoke individual web session by opaque hash.
        $this->withToken($miniToken2)->deleteJson(self::MINI_PREFIX.'/sessions/web/'.$list['web_sessions'][0]['hash'])->assertOk();
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('sessions', ['id' => 'other-user-web-sid']);

        // Mini App unlink telegram requires bound Email OTP and revokes all sessions.
        $otpRes = $this->withToken($miniToken2)->postJson(self::MINI_PREFIX.'/connections/telegram/otp')->assertOk()->json();
        $unlinkCode = $this->sentEmails['hủy liên kết tài khoản']['otp'];
        $this->withToken($miniToken2)->deleteJson(self::MINI_PREFIX.'/connections/telegram', [
            'confirmed' => true,
            'challenge' => $otpRes['challenge'],
            'otp' => $unlinkCode,
        ])->assertOk()->assertJsonPath('unlinked', true);

        $this->assertNull($user->fresh()->telegram_id);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->withToken($miniToken2)->getJson(self::MINI_PREFIX.'/account')->assertUnauthorized();
    }

    public function test_sec06_app_never_honors_fixed_otp_env_variable(): void
    {
        $previous = getenv('WITHDRAWAL_OTP_FIXED_CODE');
        putenv('WITHDRAWAL_OTP_FIXED_CODE=123456');
        $_ENV['WITHDRAWAL_OTP_FIXED_CODE'] = '123456';
        try {
            $codes = [];
            for ($i = 0; $i < 6; $i++) {
                $code = SecurityEmailDelivery::code();
                $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
                $codes[] = $code;
            }
            $this->assertGreaterThan(1, count(array_unique($codes)));
            $this->assertInstanceOf(OtpCodeGenerator::class, app(OtpCodeGenerator::class));
        } finally {
            if ($previous === false) {
                putenv('WITHDRAWAL_OTP_FIXED_CODE');
                unset($_ENV['WITHDRAWAL_OTP_FIXED_CODE']);
            } else {
                putenv('WITHDRAWAL_OTP_FIXED_CODE='.$previous);
                $_ENV['WITHDRAWAL_OTP_FIXED_CODE'] = $previous;
            }
        }
    }

    public function test_sec08_merged_user_is_blocked_from_password_login_google_login_and_email_verify(): void
    {
        $canonical = User::factory()->acceptedTerms()->create();
        $merged = User::factory()->acceptedTerms()->create([
            'email' => 'archived@example.test',
            'password' => 'ArchivedPass-123',
            'google_id' => 'archived-google-id',
            'remember_token' => 'non-null-remember-token',
        ]);
        $merged->forceFill(['merged_into_user_id' => $canonical->id])->save();

        // Password login rejected.
        $this->post(route('login.store'), ['email' => 'archived@example.test', 'password' => 'ArchivedPass-123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // Google OAuth login rejected.
        config(['services.google.client_id' => 'g-client', 'services.google.client_secret' => 'g-secret']);
        $social = \Mockery::mock(\Laravel\Socialite\Two\User::class);
        $social->shouldReceive('getId')->andReturn('archived-google-id');
        $social->shouldReceive('getEmail')->andReturn('archived@example.test');
        $social->shouldReceive('getName')->andReturn('Archived');
        $social->shouldReceive('getRaw')->andReturn(['email_verified' => true]);
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andReturn($social);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Direct web email-verify rejected with 401.
        $this->actingAs($merged)->get(route('profile.email.form'))->assertUnauthorized();
    }

    public function test_sec10_email_send_enforces_per_user_rate_limit_before_email_existence_check(): void
    {
        $this->captureSecurityEmails();
        $taken = User::factory()->acceptedTerms()->create(['email' => 'taken@example.test']);
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 710001, 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $token = $this->launchMiniApp($member);

        for ($i = 0; $i < 5; $i++) {
            $this->withToken($token)
                ->postJson(self::MINI_PREFIX.'/payout/email/send', ['email' => $taken->email])
                ->assertUnprocessable();
        }
        // 6th probe is rate-limited (429) BEFORE assertEmailAvailable runs.
        $this->withToken($token)
            ->postJson(self::MINI_PREFIX.'/payout/email/send', ['email' => 'brand-new-unused@example.test'])
            ->assertStatus(429);
    }

    public function test_sec14_withdrawal_otp_sends_and_masks_locked_db_email_not_stale_model_email(): void
    {
        $this->captureSecurityEmails();
        $user = User::factory()->acceptedTerms()->create([
            'telegram_id' => 714001,
            'email' => 'current-locked@example.test',
            'email_verified_at' => now(),
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        app(WalletService::class)->recordLedgerEntry($user, 'admin_adjust', 'available', 100000);

        $staleUser = $user->fresh();
        $staleUser->email = 'stale-in-memory@example.test'; // Simulate stale pre-lock model attribute

        $request = Request::create('/wallet/withdraw/otp', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(static fn () => $staleUser);

        $locked = $user->fresh();
        $confirmation = [
            'user' => $locked->id,
            'key' => (string) Str::uuid(),
            'expires' => now()->addMinutes(5)->timestamp,
            'amount' => 60000,
            'fee' => 1000,
            'minimum' => 50000,
            'balance' => 100000,
            'bank' => 'VCB',
            'number' => '1234567890',
            'name' => 'NGUYEN VAN AN',
            'email_identity' => app(MiniAppSecurityCode::class)->identity($locked),
            'email_session' => app(WithdrawalOtpService::class)->emailSessionHash($request),
        ];

        $result = app(WithdrawalOtpService::class)->issue($request, $staleUser, $confirmation, 'email');

        $this->assertSame('current-locked@example.test', $this->sentEmails['rút tiền']['email']);
        $this->assertSame(SecurityEmailDelivery::mask('current-locked@example.test'), $result['masked_destination']);
    }

    public function test_phase3_opening_reconciliation_dry_run_option_a_option_b_idempotency_and_mid_chain_detection(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        // Reproduce exact Production User #6 anomaly: available_balance=100,000, 4 tx starting at balance_before=100,000, net 0.
        $userA = User::factory()->acceptedTerms()->create(['available_balance' => 100000, 'pending_balance' => 0]);
        $firstTxA = $this->seedPreLedgerOpeningAnomaly($userA, 100000);

        $integrity = app(LedgerIntegrity::class);
        $this->assertFalse($integrity->matches($userA->fresh()));
        $this->assertSame(1, $integrity->mismatchedCount());

        $opA = (string) Str::uuid();
        // 1. Dry-run makes zero DB writes.
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $userA->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opA,
            '--approved-by' => (string) $admin->id,
            '--actor' => 'owner-approved:admin#1',
            '--reason' => 'Owner confirmed 100k VND synthetic E2E test balance.',
        ])->expectsOutputToContain('"status": "dry_run"')->assertExitCode(0);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 0);
        $this->assertSame(100000, $userA->fresh()->available_balance);

        // 2. Option A (--mode=reverse-test-balance --apply).
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $userA->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opA,
            '--approved-by' => (string) $admin->id,
            '--actor' => 'owner-approved:admin#1',
            '--reason' => 'Owner confirmed 100k VND synthetic E2E test balance.',
            '--apply' => true,
        ])->expectsOutputToContain('"status": "reconciled"')->assertExitCode(0);

        $this->assertSame(0, $userA->fresh()->available_balance);
        $this->assertTrue($integrity->matches($userA->fresh()));
        $this->assertSame(0, $integrity->mismatchedCount());
        $this->assertDatabaseHas('wallet_opening_reconciliations', [
            'user_id' => $userA->id,
            'balance_bucket' => 'available',
            'anchor_transaction_id' => $firstTxA,
            'disposition' => WalletOpeningReconciliation::DISPOSITION_REVERSED,
            'operation_id' => $opA,
        ]);
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $admin->id,
            'action' => 'wallet_opening_reconciled',
            'subject' => "user:{$userA->id}:available",
        ]);

        // Idempotent replay returns already_reconciled with zero duplicate rows.
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $userA->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opA,
            '--approved-by' => (string) $admin->id,
            '--actor' => 'owner-approved:admin#1',
            '--reason' => 'Owner confirmed 100k VND synthetic E2E test balance.',
            '--apply' => true,
        ])->expectsOutputToContain('"status": "already_reconciled"')->assertExitCode(0);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 1);
        $this->assertSame(5, WalletTransaction::query()->where('user_id', $userA->id)->count());

        // Immutability check on WalletOpeningReconciliation model.
        $anchorModel = WalletOpeningReconciliation::firstOrFail();
        $this->expectExceptionIfThrown(LogicException::class, static fn () => $anchorModel->update(['reason' => 'tamper']));
        $this->expectExceptionIfThrown(LogicException::class, static fn () => $anchorModel->delete());

        // 3. Option B (--mode=retain-liability --apply) on a second anomalous user + AccountMergeService compatibility.
        $userB = User::factory()->acceptedTerms()->create(['telegram_id' => 715002, 'email' => null, 'email_verified_at' => null, 'password' => null, 'available_balance' => 100000, 'pending_balance' => 0]);
        $this->seedPreLedgerOpeningAnomaly($userB, 100000);
        $opB = (string) Str::uuid();
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $userB->id,
            '--bucket' => 'available',
            '--mode' => 'retain-liability',
            '--expected-opening' => '100000',
            '--operation-id' => $opB,
            '--approved-by' => (string) $admin->id,
            '--actor' => 'owner-approved:admin#1',
            '--reason' => 'Owner confirmed valid pre-ledger member liability.',
            '--apply' => true,
        ])->expectsOutputToContain('"status": "reconciled"')->assertExitCode(0);

        $this->assertSame(100000, $userB->fresh()->available_balance);
        $this->assertSame(4, WalletTransaction::query()->where('user_id', $userB->id)->count());
        $this->assertTrue($integrity->matches($userB->fresh()));
        $this->assertSame(0, $integrity->mismatchedCount());

        // AccountMergeService::preview() accepts reconciled Option B user without ledger_mismatch.
        $target = User::factory()->acceptedTerms()->create(['telegram_id' => null, 'password' => 'TargetPass-999']);
        $mergeSvc = app(AccountMergeService::class);
        $started = $mergeSvc->start($target, hash('sha256', 'web-merge-session'));
        $miniTokenB = $this->launchMiniApp($userB);
        $sessionIdB = (int) DB::table('telegram_mini_app_sessions')->where('token_hash', hash('sha256', $miniTokenB))->value('id');
        $claimed = $mergeSvc->claim($userB, $started['code'], hash('sha256', 'mini-merge-session'), $sessionIdB);
        $this->assertSame([], $claimed['preview']['reasons']);
        $this->assertSame(100000, $claimed['preview']['total']['available']);

        // 4. Broken mid-chain detection: SUM(amount_vnd) === available_balance (0), yet tx#2 breaks continuity!
        $broken = User::factory()->acceptedTerms()->create(['available_balance' => 0, 'pending_balance' => 0]);
        DB::table('wallet_transactions')->insert([
            [
                'user_id' => $broken->id,
                'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
                'balance_bucket' => 'available',
                'amount_vnd' => 50000,
                'balance_before' => 0,
                'balance_after' => 50000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => $broken->id,
                'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
                'balance_bucket' => 'available',
                'amount_vnd' => -50000,
                'balance_before' => 99999,
                'balance_after' => 49999,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->assertFalse($integrity->matches($broken->fresh()));
        $this->assertSame(1, $integrity->mismatchedCount());
    }

    public function test_fo05_reconcile_apply_requires_approved_by_and_matches_bucket_independently(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->acceptedTerms()->create(['available_balance' => 100000, 'pending_balance' => 50000]);
        $firstTx = $this->seedPreLedgerOpeningAnomaly($user, 100000);
        // Also seed an un-reconciled pending anomaly so full matches() stays false until pending is reconciled too.
        DB::table('wallet_transactions')->insert([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_PENDING_ADJUST,
            'balance_bucket' => 'pending',
            'amount_vnd' => 0,
            'balance_before' => 50000,
            'balance_after' => 50000,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $opId = (string) Str::uuid();
        // Dry-run without --approved-by is allowed.
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--actor' => 'owner-dry-run',
            '--reason' => 'Dry run check without approver ID.',
        ])->expectsOutputToContain('"status": "dry_run"')->assertExitCode(0);

        // --apply WITHOUT --approved-by MUST fail and perform zero DB mutations.
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--actor' => 'owner-missing-approver',
            '--reason' => 'Attempt apply without approved-by admin ID.',
            '--apply' => true,
        ])->assertExitCode(1);
        $this->assertDatabaseCount('wallet_opening_reconciliations', 0);

        // --apply WITH --approved-by succeeds for available bucket even while pending bucket is still mismatched.
        $this->artisan('wallet:reconcile-opening', [
            '--user' => (string) $user->id,
            '--bucket' => 'available',
            '--mode' => 'reverse-test-balance',
            '--expected-opening' => '100000',
            '--operation-id' => $opId,
            '--approved-by' => (string) $admin->id,
            '--actor' => 'owner-approved:admin#1',
            '--reason' => 'Apply available reconciliation with valid admin approver.',
            '--apply' => true,
        ])->expectsOutputToContain('"bucket_ledger_matches": true')->assertExitCode(0);

        $integrity = app(LedgerIntegrity::class);
        $this->assertTrue($integrity->matchesBucket($user->fresh(), 'available'));
        $this->assertFalse($integrity->matchesBucket($user->fresh(), 'pending'));
        $this->assertFalse($integrity->matches($user->fresh()));
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $admin->id,
            'action' => 'wallet_opening_reconciled',
            'subject' => "user:{$user->id}:available",
        ]);

        // Reversing transaction must be after anchor_transaction_id and TYPE_ADMIN_ADJUST.
        $reversingId = (int) DB::table('wallet_opening_reconciliations')->where('operation_id', $opId)->value('reversing_transaction_id');
        $this->assertGreaterThan($firstTx, $reversingId);
        DB::table('wallet_transactions')->where('id', $reversingId)->update(['type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD]);
        $this->assertFalse($integrity->matchesBucket($user->fresh(), 'available'));
    }

    public function test_sec_w2_04_verify_email_checks_otp_before_email_availability(): void
    {
        $this->captureSecurityEmails();
        $victim = User::factory()->acceptedTerms()->create(['email' => 'registered-victim@example.test', 'email_verified_at' => now()]);
        $probeUser = User::factory()->acceptedTerms()->create(['telegram_id' => 724001, 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $token = $this->launchMiniApp($probeUser);

        $takenResp = $this->withToken($token)->postJson(self::MINI_PREFIX.'/payout/email/verify', [
            'email' => $victim->email,
            'challenge' => (string) Str::uuid(),
            'otp' => '000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp')->assertJsonMissingValidationErrors('email');

        $unusedResp = $this->withToken($token)->postJson(self::MINI_PREFIX.'/payout/email/verify', [
            'email' => 'completely-unused@example.test',
            'challenge' => (string) Str::uuid(),
            'otp' => '000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp')->assertJsonMissingValidationErrors('email');

        $this->assertSame($takenResp->json('errors'), $unusedResp->json('errors'));
    }

    public function test_sec_w2_08_revoke_all_invalidates_link_tokens_security_codes_otps_and_conversations(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 728001, 'email' => 'revall@example.test', 'email_verified_at' => now()]);
        $token = $this->launchMiniApp($user);

        $linkToken = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_MAGIC_LOGIN, 10);
        DB::table('mini_app_security_codes')->insert([
            'user_id' => $user->id,
            'purpose' => 'bank',
            'challenge' => (string) Str::uuid(),
            'session_hash' => hash('sha256', 's'),
            'binding_hash' => hash('sha256', 'b'),
            'otp_hash' => hash('sha256', 'o'),
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('withdrawal_otp_challenges')->insert([
            'user_id' => $user->id,
            'channel' => 'email',
            'session_hash' => hash('sha256', 's'),
            'identity_fingerprint' => hash('sha256', 'f'),
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'payout_hash' => hash('sha256', 'p'),
            'email_hash' => hash('sha256', 'e'),
            'email_verified_at' => now(),
            'otp_hash' => hash('sha256', 'o'),
            'attempts' => 0,
            'consumed_at' => null,
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('telegram_conversations')->insert([
            'telegram_id' => $user->telegram_id,
            'user_id' => $user->id,
            'screen' => 'home',
            'version' => 'v1',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($token)->deleteJson(self::MINI_PREFIX.'/sessions')->assertOk();

        $this->assertNotNull($linkToken->fresh()->used_at);
        $this->assertDatabaseCount('mini_app_security_codes', 0);
        $this->assertSame(0, DB::table('withdrawal_otp_challenges')->where('user_id', $user->id)->whereNull('consumed_at')->count());
        $this->assertDatabaseCount('telegram_conversations', 0);
    }

    public function test_sec_w2_10_telegram_magic_login_get_rejects_merged_user_before_confirm_view(): void
    {
        $canonical = User::factory()->acceptedTerms()->create();
        $merged = User::factory()->acceptedTerms()->create(['name' => 'Archived Magic Member']);
        $linkToken = TelegramLinkToken::issue($merged, TelegramLinkToken::PURPOSE_MAGIC_LOGIN, 10);
        $merged->forceFill(['merged_into_user_id' => $canonical->id])->save();

        $this->get(route('auth.telegram.magic', ['token' => $linkToken->plainToken]))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_fo02_advisory_risk_hooks_fire_on_clawback_withdrawal_merge_review_and_otp_failures(): void
    {
        $this->captureSecurityEmails();
        $wallet = app(WalletService::class);
        $admin = User::factory()->create(['is_admin' => true]);

        // 1. Negative-balance clawback triggers SIGNAL_NEGATIVE_BALANCE.
        $clawbackUser = User::factory()->acceptedTerms()->create();
        $wallet->deductClawback($clawbackUser, 20000, null, 'Clawback negative balance test', $admin);
        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $clawbackUser->id,
            'signal_code' => MemberRiskEngine::SIGNAL_NEGATIVE_BALANCE,
            'status' => MemberRiskEvent::STATUS_OPEN,
        ]);

        // 2. Rapid withdrawals (3 within 24h) trigger SIGNAL_RAPID_WITHDRAWAL_RETRIES.
        $withdrawUser = User::factory()->acceptedTerms()->create([
            'telegram_id' => 732001,
            'email' => 'rapidw@example.test',
            'email_verified_at' => now(),
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        $wallet->recordLedgerEntry($withdrawUser, WalletTransaction::TYPE_ADMIN_ADJUST, 'available', 300000);
        for ($i = 1; $i <= 2; $i++) {
            Withdrawal::create([
                'user_id' => $withdrawUser->id,
                'amount_vnd' => 50000,
                'fee_vnd' => 0,
                'net_amount_vnd' => 50000,
                'bank_code' => 'VCB',
                'bank_account_number' => '1234567890',
                'bank_account_name' => 'NGUYEN VAN AN',
                'transfer_code' => 'RT000000732'.$i,
                'status' => Withdrawal::STATUS_REJECTED,
            ]);
        }
        $wallet->createWithdrawal($withdrawUser->fresh(), 50000);
        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $withdrawUser->id,
            'signal_code' => MemberRiskEngine::SIGNAL_RAPID_WITHDRAWAL_RETRIES,
        ]);

        // 3. Repeated security-code OTP failures (>= 5) trigger SIGNAL_REPEATED_OTP_FAILURES.
        $otpUser = User::factory()->acceptedTerms()->create([
            'telegram_id' => 732002,
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
        ]);
        $token = $this->launchMiniApp($otpUser);
        $challenge = $this->withToken($token)
            ->postJson(self::MINI_PREFIX.'/payout/email/send', ['email' => 'otpfail@example.test'])
            ->assertOk()
            ->json('challenge');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withToken($token)->postJson(self::MINI_PREFIX.'/payout/email/verify', [
                'email' => 'otpfail@example.test',
                'challenge' => $challenge,
                'otp' => '999999',
            ])->assertUnprocessable();
        }
        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $otpUser->id,
            'signal_code' => MemberRiskEngine::SIGNAL_REPEATED_OTP_FAILURES,
        ]);

        // 4. Merge conflict burst (>= 2 reviews in 24h) triggers SIGNAL_MERGE_CONFLICT_BURST.
        $source = User::factory()->acceptedTerms()->create([
            'telegram_id' => 732003,
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
            'bank_code' => 'VCB',
            'bank_account_number' => '999888777',
            'bank_account_name' => 'SOURCE USER',
        ]);
        $target = User::factory()->acceptedTerms()->create([
            'telegram_id' => null,
            'email' => 'mergetarget@example.test',
            'email_verified_at' => now(),
            'password' => 'MergeTarget-99',
        ]);
        $mergeSvc = app(AccountMergeService::class);
        $sourceToken = $this->launchMiniApp($source);
        $sessionId = (int) DB::table('telegram_mini_app_sessions')->where('token_hash', hash('sha256', $sourceToken))->value('id');
        $webSession = hash('sha256', 'web-merge-risk');
        $miniSession = hash('sha256', 'mini-merge-risk');
        for ($round = 0; $round < 2; $round++) {
            $started = $mergeSvc->start($target, $webSession);
            $claimed = $mergeSvc->claim($source, $started['code'], $miniSession, $sessionId);
            $mergeSvc->sourceConfirm($source, $claimed['id'], $miniSession, $sessionId);
            $result = $mergeSvc->confirm($target, $claimed['id'], $webSession);
            $this->assertSame('review', $result['status']);
        }
        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $target->id,
            'signal_code' => MemberRiskEngine::SIGNAL_MERGE_CONFLICT_BURST,
        ]);
        // 5. Repeated withdrawal OTP failures (>= 5) via WithdrawalOtpService trigger SIGNAL_REPEATED_OTP_FAILURES.
        $wOtpUser = User::factory()->acceptedTerms()->create([
            'telegram_id' => 732004,
            'email' => 'wotpfail@example.test',
            'email_verified_at' => now(),
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        $wallet->recordLedgerEntry($wOtpUser, WalletTransaction::TYPE_ADMIN_ADJUST, 'available', 100000);
        $wToken = $this->launchMiniApp($wOtpUser);
        $preview = $this->withToken($wToken)
            ->postJson(self::MINI_PREFIX.'/payout/preview', ['amount_vnd' => 50000])
            ->assertOk()
            ->json();
        $this->withToken($wToken)
            ->postJson(self::MINI_PREFIX.'/payout/otp', ['confirmation' => $preview['confirmation']])
            ->assertOk();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withToken($wToken)->postJson(self::MINI_PREFIX.'/payout/confirm', [
                'confirmation' => $preview['confirmation'],
                'otp' => '000000',
            ])->assertStatus(409);
        }
        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $wOtpUser->id,
            'signal_code' => MemberRiskEngine::SIGNAL_REPEATED_OTP_FAILURES,
        ]);
    }

    public function test_fo04_unlock_order_retries_cleanly_when_reparented_by_concurrent_merge(): void
    {
        $target = User::factory()->acceptedTerms()->create();
        $source = User::factory()->acceptedTerms()->create();
        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($target, WalletTransaction::TYPE_PENDING_ADD, 'pending', 25000);

        $order = CashbackOrder::create([
            'unique_item_key' => 'REPARENT-UNLOCK-1',
            'user_id' => $target->id,
            'order_id' => 'ORD-REPARENT-1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 250000,
            'net_commission_vnd' => 35000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 25000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ]);

        // Simulate stale model still pointing at source user_id (> target->id) after a merge reparented DB row to target.
        $staleOrder = clone $order;
        $staleOrder->user_id = $source->id;

        $this->assertTrue($wallet->unlockOrder($staleOrder, notifyTelegram: false));
        $this->assertSame(0, $target->fresh()->pending_balance);
        $this->assertSame(25000, $target->fresh()->available_balance);
        $this->assertSame(0, $source->fresh()->available_balance);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->fresh()->payout_status);
    }

    private function seedPreLedgerOpeningAnomaly(User $user, int $opening): int
    {
        $firstId = DB::table('wallet_transactions')->insertGetId([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'balance_bucket' => 'available',
            'amount_vnd' => -$opening,
            'balance_before' => $opening,
            'balance_after' => 0,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
        DB::table('wallet_transactions')->insert([
            [
                'user_id' => $user->id,
                'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
                'balance_bucket' => 'available',
                'amount_vnd' => $opening,
                'balance_before' => 0,
                'balance_after' => $opening,
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ],
            [
                'user_id' => $user->id,
                'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
                'balance_bucket' => 'available',
                'amount_vnd' => -$opening,
                'balance_before' => $opening,
                'balance_after' => 0,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
            [
                'user_id' => $user->id,
                'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
                'balance_bucket' => 'available',
                'amount_vnd' => $opening,
                'balance_before' => 0,
                'balance_after' => $opening,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        ]);

        return (int) $firstId;
    }

    private function launchMiniApp(User $user): string
    {
        $fields = [
            'auth_date' => (string) now()->timestamp,
            'query_id' => (string) Str::uuid(),
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'Track1'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:track1-fixture', 'WebAppData', true));

        return (string) $this->postJson(self::MINI_PREFIX.'/session', [
            'init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
        ])->assertCreated()->json('token');
    }

    /**
     * @param  class-string<\Throwable>  $expectedClass
     */
    private function expectExceptionIfThrown(string $expectedClass, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected {$expectedClass} was not thrown.");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expectedClass, $e);
        }
    }
}

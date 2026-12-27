<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminSessionSecurity;
use App\Jobs\SendPasswordResetEmailJob;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\GmailSmtp;
use App\Services\WalletService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AuthJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'A river beside the mountain 47';

    public function test_registration_validates_server_side_and_normalizes_email_before_unique_check(): void
    {
        $data = ['accept_terms' => true, 'document_id' => LegalDocument::current('terms')->id, 'name' => 'Test member', 'email' => 'member@example.test', 'password' => self::SECRET, 'password_confirmation' => self::SECRET];
        $this->postJson(route('register.store'), array_replace($data, ['email' => 'member@example']))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson(route('register.store'), array_replace($data, ['password' => 'short', 'password_confirmation' => 'short']))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->travel(61)->seconds();
        $eight = 'MyRive47';
        $this->post(route('register.store'), array_replace($data, ['email' => 'eight@example.test', 'password' => $eight, 'password_confirmation' => $eight]))->assertRedirect(route('converter.index'));
        $this->post(route('logout'));
        $this->travel(61)->seconds();
        $this->postJson(route('register.store'), array_replace($data, ['password' => str_repeat('a', 15), 'password_confirmation' => str_repeat('a', 15)]))->assertUnprocessable()->assertJsonValidationErrors('password');
        $longUnicode = str_repeat('🌿', 19);
        $this->postJson(route('register.store'), array_replace($data, ['password' => $longUnicode, 'password_confirmation' => $longUnicode]))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson(route('register.store'), array_replace($data, ['password_confirmation' => 'different']))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'member@example.test']);
        $this->travel(61)->seconds();
        $this->post(route('register.store'), array_replace($data, ['email' => ' MEMBER@EXAMPLE.TEST ']))->assertRedirect(route('converter.index'));
        $user = User::query()->where('email', 'member@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check(self::SECRET, $user->password));
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->remember_token);
        $this->post(route('logout'));
        $this->postJson(route('register.store'), array_replace($data, ['email' => 'MEMBER@example.test']))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(1, User::query()->where('email', 'member@example.test')->count());
    }

    public function test_login_preserves_legacy_passwords_but_rejects_unsafe_redirects_and_throttles_failures(): void
    {
        $user = User::factory()->create(['email' => 'legacy@example.test', 'password' => 'oldpass8']);
        $this->withSession(['url.intended' => 'https://example.org/wallet'])->post(route('login.store'), ['email' => $user->email, 'password' => 'oldpass8'])->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($user);
        $this->post(route('logout'));
        $this->get(route('wallet.index'))->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => ' LEGACY@EXAMPLE.TEST ', 'password' => 'oldpass8'])->assertRedirect(route('wallet.index'));
        $this->post(route('logout'));
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu không chính xác.']);
        }
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'oldpass8'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->travel(61)->seconds();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'oldpass8'])->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_customer_logout_clears_customer_data_and_keeps_the_admin_session(): void
    {
        $customer = User::factory()->acceptedTerms()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $customerGuard = Auth::guard('web');
        $adminGuard = Auth::guard('admin');
        $this->startSession();
        $customerGuard->login($customer);
        $adminGuard->login($admin);
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->withSession(['profile.reauth.bank' => ['expires' => now()->addMinute()->timestamp]]);

        $cookie = config('session.cookie');
        $oldSessionId = session()->getId();
        $csrf = session()->token();

        $this->withCookie($cookie, $oldSessionId)->post(route('logout'))
            ->assertRedirect(route('converter.index'))
            ->assertSessionMissing($customerGuard->getName())
            ->assertSessionMissing('profile.reauth')
            ->assertSessionHas($adminGuard->getName(), $admin->id)
            ->assertSessionHas('admin.authentication.id', $admin->id)
            ->assertSessionHas('_token', $csrf);
        $this->assertNotSame($oldSessionId, session()->getId());
        $this->assertGuest('web');

        Auth::forgetGuards();
        $this->withCookie($cookie, session()->getId())->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_old_email_verification_routes_are_retired(): void
    {
        $this->assertNull(config('services.resend'));
        $this->assertNull(config('mail.mailers.resend'));
        $this->get(route('password.request'))->assertOk()->assertSee('Google hoặc Telegram');
        $this->actingAs(User::factory()->create());
        $this->post('/email/verification-notification')->assertNotFound();
        $this->post('/profile/email/request')->assertNotFound();
    }

    public function test_forgot_password_requires_configured_gmail_smtp_and_shows_spam_notice_when_sent(): void
    {
        config(['app.url' => 'https://hoantienshopee.online']);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Dịch vụ gửi email chưa khả dụng')
            ->assertDontSee('id="forgot_email"', false);

        $this->post(route('password.email'), ['email' => 'member@example.test'])
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->seedGmailSmtp('hoantienshopee.online@gmail.com');

        $this->get(route('password.request'))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('id="forgot_email"', false)
            ->assertSee('Thư rác (Spam)');

        $user = User::factory()->unverified()->create([
            'name' => 'Minh Anh',
            'email' => 'member@example.test',
            'password' => self::SECRET,
        ]);

        $sentTemplate = null;
        $smtp = Mockery::mock(GmailSmtp::class)->makePartial();
        $smtp->shouldReceive('sendTemplate')
            ->once()
            ->with(
                'member@example.test',
                'Yêu cầu đặt lại mật khẩu tài khoản',
                Mockery::capture($sentTemplate),
            );
        $this->app->instance(GmailSmtp::class, $smtp);

        $this->withServerVariables(['HTTP_HOST' => 'evil.example.test'])
            ->from(route('password.request'))
            ->post(route('password.email'), ['email' => ' MEMBER@EXAMPLE.TEST '])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('success')
            ->assertSessionHas('reset_sent', true);

        $this->assertIsArray($sentTemplate);
        $this->assertStringStartsWith('https://hoantienshopee.online/reset-password/', (string) ($sentTemplate['actionUrl'] ?? ''));
        $this->assertStringNotContainsString('evil.example.test', (string) ($sentTemplate['actionUrl'] ?? ''));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $this->withSession([
            'success' => 'Nếu email này đã đăng ký mật khẩu trên hệ thống, liên kết đặt lại mật khẩu đã được gửi đi.',
            'reset_sent' => true,
        ])
            ->get(route('password.request'))
            ->assertOk()
            ->assertSee('Kiểm tra cả Hộp thư đến và mục Thư rác (Spam)')
            ->assertSee('Không phải thư rác')
            ->assertSee('hoantienshopee.online@gmail.com');
    }

    public function test_forgot_password_hides_account_status_blocks_admins_and_cleans_up_failed_sends(): void
    {
        $this->seedGmailSmtp('hoantienshopee.online@gmail.com');

        $admin = User::factory()->create([
            'email' => 'admin@example.test',
            'is_admin' => true,
            'password' => self::SECRET,
        ]);
        $socialOnly = User::factory()->create([
            'email' => 'social@example.test',
            'password' => null,
            'google_id' => 'google-123',
        ]);
        $member = User::factory()->create([
            'email' => 'member@example.test',
            'password' => self::SECRET,
        ]);

        $smtp = Mockery::mock(GmailSmtp::class)->makePartial();
        $smtp->shouldReceive('sendTemplate')
            ->once()
            ->with($member->email, Mockery::any(), Mockery::any())
            ->andThrow(new RuntimeException('SMTP connection refused'));
        $this->app->instance(GmailSmtp::class, $smtp);

        foreach (['missing@example.test', $admin->email, $socialOnly->email, $member->email] as $email) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('success')
                ->assertSessionHas('reset_sent', true);
        }

        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_forgot_password_enforces_hourly_per_email_cap_without_enumerating(): void
    {
        $this->seedGmailSmtp('hoantienshopee.online@gmail.com');
        $member = User::factory()->create([
            'email' => 'capped@example.test',
            'password' => self::SECRET,
        ]);
        RateLimiter::clear('password-reset:email:'.hash('sha256', $member->email.'|127.0.0.1'));
        RateLimiter::clear('password-reset:email-global:'.hash('sha256', $member->email));

        $smtp = Mockery::mock(GmailSmtp::class)->makePartial();
        $smtp->shouldReceive('sendTemplate')->times(3);
        $this->app->instance(GmailSmtp::class, $smtp);

        for ($i = 0; $i < 4; $i++) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $member->email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('reset_sent', true);
            $this->travel(65)->seconds();
        }
    }

    public function test_forgot_password_queues_an_encrypted_email_job(): void
    {
        $this->seedGmailSmtp('hoantienshopee.online@gmail.com');
        $member = User::factory()->create([
            'email' => 'queued-reset@example.test',
            'password' => self::SECRET,
        ]);
        Queue::fake();

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $member->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('reset_sent', true);

        Queue::assertPushed(SendPasswordResetEmailJob::class, function (SendPasswordResetEmailJob $job) use ($member): bool {
            $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
            $this->assertSame($member->email, $job->recipient);
            $this->assertStringContainsString('/reset-password/', (string) ($job->template['actionUrl'] ?? ''));

            return true;
        });
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $member->email]);
    }

    public function test_forgot_password_cap_does_not_destroy_existing_reset_token(): void
    {
        $this->seedGmailSmtp('hoantienshopee.online@gmail.com');
        $member = User::factory()->create([
            'email' => 'keep-token@example.test',
            'password' => self::SECRET,
        ]);
        $token = Password::createToken($member);
        $pairKey = 'password-reset:email:'.hash('sha256', $member->email.'|127.0.0.1');
        for ($i = 0; $i < 3; $i++) {
            RateLimiter::hit($pairKey, 3600);
        }
        Queue::fake();

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $member->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('reset_sent', true);

        Queue::assertNothingPushed();
        $this->assertTrue(Password::tokenExists($member, $token));
    }

    public function test_failed_reset_job_cleans_matching_token_and_releases_quota(): void
    {
        $member = User::factory()->create([
            'email' => 'failed-job@example.test',
            'password' => self::SECRET,
        ]);
        $token = Password::createToken($member);
        $rateKey = 'password-reset:email:'.hash('sha256', $member->email.'|127.0.0.1');
        $globalRateKey = 'password-reset:email-global:'.hash('sha256', $member->email);
        RateLimiter::hit($rateKey, 3600);
        RateLimiter::hit($globalRateKey, 3600);

        $job = new SendPasswordResetEmailJob($member->email, $token, 'subject', [], $rateKey, $globalRateKey);
        $job->failed(new RuntimeException('SMTP failed'));

        $this->assertFalse(Password::tokenExists($member, $token));
        $this->assertSame(0, RateLimiter::attempts($rateKey));
        $this->assertSame(0, RateLimiter::attempts($globalRateKey));

        $newToken = Password::createToken($member);
        $job = new SendPasswordResetEmailJob($member->email, $token, 'subject', [], $rateKey, $globalRateKey);
        $job->failed(new RuntimeException('SMTP failed'));

        $this->assertTrue(Password::tokenExists($member, $newToken));
    }

    public function test_authenticated_customer_can_use_emailed_reset_link(): void
    {
        $member = User::factory()->create([
            'email' => 'logged-in-reset@example.test',
            'password' => self::SECRET,
        ]);
        $token = Password::createToken($member);

        $this->actingAs($member)
            ->get(route('password.reset', ['token' => $token, 'email' => $member->email]))
            ->assertOk()
            ->assertSee('id="reset_password"', false);

        $this->actingAs($member)
            ->post(route('password.update'), [
                'email' => $member->email,
                'token' => $token,
                'password' => 'Fresh mountain breeze 94',
                'password_confirmation' => 'Fresh mountain breeze 94',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('Fresh mountain breeze 94', (string) $member->fresh()->password));
    }

    public function test_customer_can_reset_password_once_and_existing_sessions_are_revoked(): void
    {
        $member = User::factory()->unverified()->create([
            'email' => 'reset@example.test',
            'password' => self::SECRET,
            'remember_token' => 'old-remember-token',
        ]);
        $admin = User::factory()->create([
            'email' => 'admin-reset@example.test',
            'is_admin' => true,
            'password' => self::SECRET,
        ]);

        $token = Password::createToken($member);
        $adminToken = Password::createToken($admin);

        $this->get(route('password.reset', ['token' => 'invalid-token', 'email' => $member->email]))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn')
            ->assertDontSee('id="reset_password"', false);

        $this->get(route('password.reset', ['token' => $adminToken, 'email' => $admin->email]))
            ->assertOk()
            ->assertSee('Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn')
            ->assertDontSee('id="reset_password"', false);

        $this->get(route('password.reset', ['token' => $token, 'email' => $member->email]))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('id="reset_password"', false);

        $this->post(route('password.update'), [
            'email' => $member->email,
            'token' => $token,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('password');

        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'active-member-session',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->timestamp,
        ]);

        $newPassword = 'Fresh mountain breeze 94';
        $this->post(route('password.update'), [
            'email' => ' RESET@EXAMPLE.TEST ',
            'token' => $token,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $member->refresh();
        $this->assertTrue(Hash::check($newPassword, $member->password));
        $this->assertNotSame('old-remember-token', $member->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'active-member-session']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);

        // Replaying the consumed token fails.
        $this->post(route('password.update'), [
            'email' => $member->email,
            'token' => $token,
            'password' => 'Another strong pass 82',
            'password_confirmation' => 'Another strong pass 82',
        ])->assertSessionHasErrors('email');

        // Admin reset attempt via customer endpoint fails even with a token.
        $this->post(route('password.update'), [
            'email' => $admin->email,
            'token' => $adminToken,
            'password' => 'Another strong pass 82',
            'password_confirmation' => 'Another strong pass 82',
        ])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::SECRET, $admin->fresh()->password));
    }

    private function seedGmailSmtp(string $email): void
    {
        DB::table('gmail_smtp_settings')->upsert([[
            'id' => 1,
            'email' => $email,
            'encrypted_password' => Crypt::encryptString(str_repeat('x', 16)),
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['id'], ['email', 'encrypted_password', 'accepted_at', 'updated_at']);
    }

    public function test_existing_password_account_can_link_telegram_when_account_verification_is_required(): void
    {
        config(['auth.require_verified_account' => true]);
        AppSetting::current()->update(['telegram_bot_username' => 'ExampleBot']);
        $user = User::factory()->create(['available_balance' => 100000]);
        $this->actingAs($user)->get(route('wallet.index'))->assertOk()->assertSee('liên kết Google hoặc Telegram');
        $this->assertFalse(app(WalletService::class)->getWithdrawalEligibility($user)['can_withdraw']);
        $this->postJson(route('profile.telegram.link'))->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->postJson(route('profile.telegram.link'))->assertOk();
    }
}

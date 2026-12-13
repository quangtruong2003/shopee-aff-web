<?php

namespace Tests\Feature;

use App\Models\LegalDocument;
use App\Models\User;
use App\Services\EmailSendLimits;
use App\Services\WalletService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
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

    public function test_email_registration_opens_code_entry_and_resend_replaces_expired_code(): void
    {
        config(['mail.default' => 'smtp', 'auth.require_verified_email' => true]);
        $codes = [];
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function (string $text) use (&$codes): void {
            preg_match('/\b[0-9]{6}\b/', $text, $match);
            $codes[] = $match[0] ?? null;
        });
        $this->freezeTime();
        $this->post(route('register.store'), [
            'accept_terms' => true,
            'document_id' => LegalDocument::current('terms')->id,
            'name' => 'Test member',
            'email' => 'new-otp-member@example.test',
            'password' => self::SECRET,
            'password_confirmation' => self::SECRET,
        ])->assertRedirectToRoute('verification.notice');
        $this->get(route('verification.notice'))->assertOk()->assertSee('Mã xác minh');
        $member = User::where('email', 'new-otp-member@example.test')->sole();
        $this->assertNull($member->email_verified_at);
        $this->assertNotNull($codes[0]);

        $this->travel(5)->minutes();
        $this->postJson(route('verification.code'), ['otp' => $codes[0]])->assertUnprocessable();
        $this->post(route('verification.send'))->assertSessionHas('success');
        $this->post(route('verification.code'), ['otp' => $codes[1]])->assertRedirectToRoute('converter.index');
        $this->assertNotNull($member->fresh()->email_verified_at);
        $this->postJson(route('verification.code'), ['otp' => $codes[1]])->assertUnprocessable();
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

    public function test_reset_request_is_generic_and_only_sends_to_verified_password_accounts(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.test']);
        $unverified = User::factory()->unverified()->create();
        config(['mail.default' => 'log']);
        $this->get(route('password.request'))->assertOk()->assertSee('Dịch vụ gửi email chưa khả dụng');
        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('warning');
        $this->travel(16)->minutes();
        config(['mail.default' => 'smtp']);
        $links = [];
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($body) use (&$links): void {
            preg_match('/https?:[^\\s]+/', $body, $matches);
            $links[] = $matches[0] ?? '';
        });
        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('success');
        $message = session('success');
        $this->post(route('password.email'), ['email' => $unverified->email])->assertSessionHas('success', $message);
        $this->post(route('password.email'), ['email' => 'missing@example.test'])->assertSessionHas('success', $message);
        $this->assertCount(1, $links);
        $this->get($links[0])->assertOk()->assertSee('Đặt lại mật khẩu')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_recovery_link_uses_configured_origin_and_verification_uses_a_code(): void
    {
        config(['app.url' => 'https://hoantienshopee.online', 'mail.default' => 'smtp']);
        $user = User::factory()->create(['email' => 'verified@example.test']);
        $messages = [];
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function (string $body) use (&$messages): void {
            $messages[] = $body;
        });
        $this->post('https://untrusted.example/forgot-password', ['email' => $user->email])->assertSessionHas('success');
        $this->assertMatchesRegularExpression('~https://hoantienshopee.online/reset-password/~', $messages[0]);
        $member = User::factory()->unverified()->create();
        $this->actingAs($member)->post('https://untrusted.example/email/verification-notification')->assertSessionHas('success');
        $this->assertStringNotContainsString('untrusted.example', $messages[1]);
        $this->assertSame(1, preg_match('/\b[0-9]{6}\b/', $messages[1], $match));
        $this->post(route('verification.code'), ['otp' => $match[0]])->assertRedirectToRoute('converter.index');
        $this->postJson(route('verification.code'), ['otp' => $match[0]])->assertUnprocessable();
        $this->assertNotNull($member->fresh()->email_verified_at);
    }

    public function test_reset_token_is_single_use_and_revokes_database_sessions(): void
    {
        $user = User::factory()->create(['remember_token' => 'previous-token']);
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'other-test-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $token = Password::createToken($user);
        $url = route('password.reset', ['token' => $token, 'email' => $user->email]);
        $this->get($url)->assertOk()->assertSee('Đặt lại mật khẩu')->assertHeader('Cache-Control', 'no-store, no-transform, private');
        $this->assertTrue(Password::tokenExists($user, $token));
        $this->post(route('password.update'), ['email' => $user->email, 'token' => $token, 'password' => self::SECRET, 'password_confirmation' => self::SECRET])->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::SECRET, $user->fresh()->password));
        $this->assertNotSame('previous-token', $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-test-session']);
        $this->assertFalse(Password::tokenExists($user, $token));
        $this->assertGuest();
        $this->get($url)->assertOk()->assertSee('Liên kết không hợp lệ hoặc đã hết hạn');
        $this->postJson(route('password.update'), ['email' => $user->email, 'token' => $token, 'password' => 'Another long passphrase 123', 'password_confirmation' => 'Another long passphrase 123'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::SECRET, $user->fresh()->password));
    }

    public function test_verification_email_cooldown_and_hourly_limit_apply_per_account(): void
    {
        $this->freezeTime();
        config(['mail.default' => 'smtp']);
        Mail::shouldReceive('raw')->times(4);
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'))->assertSessionHas('success');
        $this->post(route('verification.send'))->assertTooManyRequests();
        for ($i = 0; $i < 2; $i++) {
            $this->travel(61)->seconds();
            $this->post(route('verification.send'))->assertSessionHas('success');
        }
        $this->travel(61)->seconds();
        $this->post(route('verification.send'))
            ->assertSessionHas('warning', 'Bạn đã gửi quá nhiều yêu cầu trong một giờ. Vui lòng thử lại sau.');

        $this->actingAs($other)->post(route('verification.send'))->assertSessionHas('success');
    }

    public function test_security_email_budget_counts_verification_and_resets_at_utc_midnight(): void
    {
        // Withdrawal OTP no longer burns the email daily budget (telegram path has no email); verification still does.
        $this->travelTo(now('UTC')->setTime(23, 59, 58));
        config(['mail.default' => 'smtp', 'mail.security_daily_limit' => 2]);
        Mail::shouldReceive('raw')->times(2);
        $member = User::factory()->unverified()->create();

        app(EmailSendLimits::class)->reserveVerification(User::factory()->create()->id, 'budget-probe@example.test');
        $this->actingAs($member)->post(route('verification.send'))->assertSessionHas('success');

        $other = User::factory()->unverified()->create();
        $this->actingAs($other)->post(route('verification.send'))
            ->assertSessionHas('warning', 'Hệ thống đã đạt giới hạn gửi email hôm nay. Vui lòng thử lại sau.');
        $this->travel(61)->seconds();
        $this->post(route('verification.send'))->assertSessionHas('success');
    }

    public function test_expired_reset_and_verification_links_cannot_modify_account(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);
        $this->travel(31)->minutes();
        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertOk()->assertSee('Liên kết không hợp lệ hoặc đã hết hạn');
        $unverified = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinute(), ['id' => $unverified->id, 'hash' => hash('sha256', $unverified->email)]);
        $this->travel(2)->minutes();
        $this->actingAs($unverified)->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();
        $this->assertNull($unverified->fresh()->email_verified_at);
    }

    public function test_verification_get_is_read_only_post_checks_owner_and_unlocks_sensitive_actions(): void
    {
        config(['auth.require_verified_email' => true]);
        $user = User::factory()->unverified()->create(['available_balance' => 100000]);
        $other = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => hash('sha256', $user->email)]);
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();
        $this->actingAs($user)->get(route('wallet.index'))->assertOk()->assertSee('xác minh email');
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'current_password' => 'password'])->assertUnprocessable();
        $this->assertFalse(app(WalletService::class)->getWithdrawalEligibility($user)['can_withdraw']);
        try {
            app(WalletService::class)->createWithdrawal($user, 50000, 'VCB', '1234567890', 'NGUYEN VAN AN');
            $this->fail('Unverified account created a withdrawal');
        } catch (DomainException $e) {
            $this->assertStringContainsString('xác minh email', $e->getMessage());
        }
        $this->get($url)->assertOk()->assertSee('Xác nhận email');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->post($url)->assertRedirect(route('profile.edit', ['section' => 'personal']));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertTrue(app(WalletService::class)->getWithdrawalEligibility($user->fresh())['can_withdraw']);
        $telegram = User::factory()->create(['email' => null, 'password' => null, 'email_verified_at' => null, 'telegram_id' => 123456789, 'available_balance' => 100000]);
        $this->assertTrue(app(WalletService::class)->getWithdrawalEligibility($telegram)['can_withdraw']);
        config(['auth.require_verified_email' => false]);
        $other->forceFill(['available_balance' => 100000])->save();
        $this->assertTrue(app(WalletService::class)->getWithdrawalEligibility($other)['can_withdraw']);
    }
}

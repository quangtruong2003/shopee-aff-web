<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\ProfileSecurity;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function reauth(string $scope): void
    {
        $this->postJson(route('profile.reauth'), ['scope' => $scope, 'current_password' => 'password'])->assertOk();
    }

    public function test_linked_telegram_never_renders_a_stale_bot_link(): void
    {
        AppSetting::current()->update(['telegram_bot_username' => 'ExampleBot']);
        $user = User::factory()->create(['telegram_id' => 1122334455, 'telegram_username' => 'fixture_user']);
        $this->actingAs($user);

        $this->withSession(['telegram_link_url' => 'https://t.me/ExampleBot?start=link_stale'])
            ->get(route('profile.edit', ['section' => 'connections']))
            ->assertOk()
            ->assertSee('@fixture_user')
            ->assertSee('Đã liên kết')
            ->assertDontSee('data-profile-telegram-link', false)
            ->assertDontSee('link_stale');
    }

    public function test_bank_data_is_not_rendered_until_scoped_reauth_and_existing_withdrawal_stays_unchanged(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true]);
        $user = User::factory()->create(['bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'NGUYEN VAN AN', 'available_balance' => 100000]);
        $withdrawal = app(WalletService::class)->createWithdrawal($user, 50000);
        $this->actingAs($user);
        $this->get(route('profile.edit', ['section' => 'bank']))->assertOk()->assertHeader('Cache-Control', 'no-store, no-transform, private')
            ->assertDontSee('1234567890')->assertSee('•••• 7890');
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $this->reauth('email');
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $this->freezeTime();
        $code = null;
        Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $body) use (&$code): void {
            preg_match('/\b[0-9]{6}\b/', $body, $matches);
            $code = $matches[0] ?? null;
        });
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'email'])->assertOk();
        $this->assertNotNull($code);
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertOk();
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertUnprocessable();
        $this->get(route('profile.bank'))->assertOk()->assertSee('1234567890');
        $this->putJson(route('profile.bank.update'), ['bank_code' => 'MB', 'bank_account_number' => '9988776655', 'bank_account_name' => 'Nguyễn Văn An'])->assertUnprocessable();
        $this->putJson(route('profile.bank.update'), ['bank_code' => 'MB', 'bank_account_number' => '9988776655', 'bank_account_name' => 'Nguyễn Văn An', 'confirmed' => true])->assertOk();
        $this->assertSame('9988776655', $user->fresh()->bank_account_number);
        $this->assertSame('1234567890', $withdrawal->fresh()->bank_account_number);
        $this->travel(299)->seconds();
        $this->get(route('profile.bank'))->assertOk();
        $this->deleteJson(route('profile.bank.delete'), ['confirmed' => true])->assertOk();
        $this->travel(1)->seconds();
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $this->assertNull($user->fresh()->bank_account_number);
        $this->assertSame('1234567890', $withdrawal->fresh()->bank_account_number);
    }

    public function test_verified_email_receives_a_bank_change_alert_without_account_details(): void
    {
        config(['mail.default' => 'smtp']);
        $user = User::factory()->create(['email' => 'member@example.test']);
        $this->actingAs($user)->get(route('profile.edit', ['section' => 'bank']))->assertOk();
        app(ProfileSecurity::class)->grant(request(), 'bank');
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body, callable $address): bool {
            $message = new Message(new Email);
            $address($message);

            return $message->getSymfonyMessage()->getTo()[0]->getAddress() === 'member@example.test'
                && str_contains($body, 'Thông tin tài khoản nhận tiền đã thay đổi')
                && ! str_contains($body, '0001234567')
                && ! str_contains($body, 'SYNTHETIC MEMBER');
        });

        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '0001234567',
            'bank_account_name' => 'SYNTHETIC MEMBER',
            'confirmed' => true,
        ])->assertOk();
        $this->assertFalse($user->fresh()->bankInCooldown(), 'Default cooldown 0h: new bank usable immediately.');
        AppSetting::current()->update(['bank_cooldown_hours' => 24]);
        $this->assertTrue($user->fresh()->bankInCooldown());
    }

    public function test_password_and_sensitive_grants_expire_and_legacy_route_cannot_change_credentials(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true]);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->putJson(route('profile.account.update'), ['name' => 'New name', 'password' => 'Changed123-Longer', 'password_confirmation' => 'Changed123-Longer'])->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'password', 'current_password' => 'wrong'])->assertUnprocessable();
        $this->reauth('password');
        $this->travel(6)->minutes();
        $this->patchJson(route('profile.password.update'), ['password' => 'Changed123-Longer', 'password_confirmation' => 'Changed123-Longer'])->assertUnprocessable();
        $this->reauth('password');
        $this->patchJson(route('profile.password.update'), ['password' => 'Changed123-Longer', 'password_confirmation' => 'Mismatch123-Longer'])->assertUnprocessable()->assertJsonPath('errors.password.0', 'Mật khẩu xác nhận không khớp.');
        $this->patchJson(route('profile.password.update'), ['password' => 'Changed123-Longer', 'password_confirmation' => 'Changed123-Longer'])->assertOk();
        $this->assertTrue(Hash::check('Changed123-Longer', $user->fresh()->getAuthPassword()));
        $this->patchJson(route('profile.password.update'), ['password' => 'ChangedAgain123-Longer', 'password_confirmation' => 'ChangedAgain123-Longer'])->assertUnprocessable();
    }

    public function test_email_change_is_verified_by_post_and_new_request_invalidates_old_token(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $other = User::factory()->create();
        $this->actingAs($user);
        config(['mail.default' => 'log']);
        $this->reauth('email');
        $this->postJson(route('profile.email.request'), ['email' => 'new@example.test'])->assertUnprocessable();
        config(['mail.default' => 'smtp']);
        $tokens = [];
        Mail::shouldReceive('raw')->times(3)->andReturnUsing(function ($body) use (&$tokens) {
            if (preg_match('/token=([A-Za-z0-9]{64})/', $body, $match)) {
                $tokens[] = $match[1];
            }
        });
        $this->postJson(route('profile.email.request'), ['email' => 'first@example.test'])->assertOk();
        $this->travel(61)->seconds();
        $this->reauth('email');
        $this->postJson(route('profile.email.request'), ['email' => 'new@example.test'])->assertOk();
        $this->assertCount(2, $tokens);
        $this->assertDatabaseHas('profile_email_changes', ['user_id' => $user->id, 'token_hash' => hash('sha256', $tokens[1])]);
        $this->get(route('profile.email.verify', ['token' => $tokens[0]]))->assertNotFound();
        $this->get(route('profile.email.verify', ['token' => $tokens[1]]))->assertOk();
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->actingAs($other)->postJson(route('profile.email.confirm'), ['token' => $tokens[1]])->assertUnprocessable();
        $this->actingAs($user)->postJson(route('profile.email.confirm'), ['token' => $tokens[1]])->assertOk();
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('profile_email_changes', ['user_id' => $user->id]);
        $this->postJson(route('profile.email.confirm'), ['token' => $tokens[1]])->assertUnprocessable();
    }

    public function test_telegram_bank_reauth_uses_a_single_use_code_and_connections_still_require_magic_link(): void
    {
        AppSetting::current()->update(['telegram_bot_username' => 'ExampleBot', 'telegram_bot_token' => 'test-token', 'profile_reauth_required' => true, 'telegram_step_up_enabled' => true]);
        $user = User::factory()->create(['email' => null, 'email_verified_at' => null, 'password' => null, 'telegram_id' => 1122334455]);
        $other = User::factory()->create(['telegram_id' => 2233445566]);
        Queue::fake([SendTelegramMessageJob::class]);
        $this->actingAs($user)->get(route('profile.edit', ['section' => 'bank']))->assertOk();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'telegram'])->assertOk();
        $wrong = TelegramLinkToken::issue($other, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $this->get(route('auth.telegram.magic', $wrong->plainToken))->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $code = null;
        Queue::assertPushed(SendTelegramMessageJob::class, function (SendTelegramMessageJob $job) use (&$code): bool {
            preg_match('/\b[0-9]{6}\b/', $job->htmlMessage, $matches);
            $code = $matches[0] ?? null;

            return $code !== null && $job->chatId === 1122334455;
        });
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertOk();
        $this->get(route('profile.bank'))->assertOk();
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'otp' => $code])->assertUnprocessable();
        $this->deleteJson(route('profile.unlink', 'telegram'), ['confirmed' => true])->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'provider' => 'telegram'])->assertOk();
        $next = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $this->get(route('auth.telegram.magic', $next->plainToken))->assertOk();
        $this->post(route('auth.telegram.magic.confirm', $next->plainToken))->assertRedirect();
        $this->deleteJson(route('profile.unlink', 'telegram'), ['confirmed' => true])->assertUnprocessable();
        $this->assertSame(1122334455, $user->fresh()->telegram_id);
    }

    public function test_expired_withdrawal_review_cannot_debit_the_wallet(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true]);
        $user = User::factory()->create(['available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'NGUYEN VAN AN']);
        $payload = ['amount_vnd' => 50000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'NGUYEN VAN AN', 'save_bank_info' => false];
        $preview = $this->actingAs($user)->postJson(route('wallet.preview'), $payload)->assertOk()->json();
        $this->travel(5)->minutes();
        $this->postJson(route('wallet.withdraw'), ['confirmation' => $preview['token'], 'method' => 'email', 'otp' => '123456'])->assertConflict();
        $this->assertSame('1234567890', $user->fresh()->bank_account_number);
        $this->assertSame(0, $user->withdrawals()->count());
    }

    public function test_google_callback_requires_intent_and_never_merges_by_email(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $social = \Mockery::mock(\Laravel\Socialite\Two\User::class);
        $social->shouldReceive('getId')->andReturn('external-identity');
        $social->shouldReceive('getEmail')->andReturn('owner@example.test');
        $social->shouldReceive('getName')->andReturn('External identity');
        $social->shouldReceive('getRaw')->andReturn(['email_verified' => true, 'picture' => 'https://lh3.googleusercontent.com/a/linked-avatar']);
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->times(3)->andReturn($social);
        Socialite::shouldReceive('driver')->with('google')->times(3)->andReturn($provider);
        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull($owner->fresh()->google_id);
        $this->actingAs($owner)->get(route('auth.google.callback'))->assertRedirect(route('profile.edit', ['section' => 'connections']));
        $this->assertNull($owner->fresh()->google_id);
        $this->reauth('connections');
        $this->withSession(['profile.google_flow' => ['user' => $owner->id, 'mode' => 'link', 'expires' => now()->addMinutes(5)->timestamp]])->get(route('auth.google.callback'))->assertRedirect(route('profile.edit', ['section' => 'connections']));
        $this->assertSame('external-identity', $owner->fresh()->google_id);
        $this->assertSame('https://lh3.googleusercontent.com/a/linked-avatar', $owner->fresh()->google_avatar_url);
        $this->reauth('connections');
        $this->deleteJson(route('profile.unlink', 'google'), ['confirmed' => true])->assertOk();
        $this->assertNull($owner->fresh()->google_id);
        $this->assertNull($owner->fresh()->google_avatar_url);
    }

    public function test_google_reauthentication_requires_matching_provider_identity(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true, 'google_step_up_enabled' => true]);
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $user = User::factory()->create(['password' => null, 'google_id' => 'owner-identity']);
        $social = \Mockery::mock(\Laravel\Socialite\Two\User::class);
        $social->shouldReceive('getId')->andReturn('wrong-identity', 'owner-identity');
        $social->shouldReceive('getEmail')->andReturn($user->email);
        $social->shouldReceive('getName')->andReturn('Google owner');
        $social->shouldReceive('getRaw')->andReturn(['email_verified' => true]);
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->twice()->andReturn($social);
        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);
        $this->actingAs($user);
        $this->freezeTime();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'provider' => 'google'])->assertOk();
            $this->withSession(['profile.google_flow' => ['user' => $user->id, 'mode' => 'reauth', 'expires' => now()->addMinutes(5)->timestamp, 'challenge' => session('profile.challenge')]])->get(route('auth.google.callback'))->assertRedirect();
            if ($i === 0) {
                $this->getJson(route('profile.bank'))->assertUnprocessable();
            }
        }
        $this->get(route('profile.bank'))->assertOk();
        $this->travel(299)->seconds();
        $this->putJson(route('profile.bank.update'), ['bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN', 'confirmed' => true])->assertOk();
        $this->get(route('profile.bank'))->assertOk();
        $this->travel(1)->seconds();
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $this->assertSame('owner-identity', $user->fresh()->google_id);
        $this->deleteJson(route('profile.unlink', 'google'), ['confirmed' => true])->assertUnprocessable();
    }
}

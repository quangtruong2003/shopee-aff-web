<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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
        $this->post('/forgot-password', ['email' => 'member@example.test'])->assertMethodNotAllowed();
        $this->post('/reset-password')->assertNotFound();
        $this->actingAs(User::factory()->create());
        $this->post('/email/verification-notification')->assertNotFound();
        $this->post('/profile/email/request')->assertNotFound();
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

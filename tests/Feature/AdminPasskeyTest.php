<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\TestCase;

class AdminPasskeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_login_options_require_user_verification_and_customer_login_cannot_manage_keys(): void
    {
        $this->postJson(route('filament.admin.passkeys.login-options'))
            ->assertUnprocessable();

        $admin = User::factory()->create(['is_admin' => true]);
        $admin->passkeys()->create(['name' => 'Key', 'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-key-one'), 'credential' => []]);
        $this->withSession(['admin.passkey_account' => ['id' => $admin->id, 'version' => 0, 'expires' => now()->addMinute()->timestamp]])
            ->postJson(route('filament.admin.passkeys.login-options'))
            ->assertOk()->assertJsonPath('options.userVerification', 'required')
            ->assertJsonCount(1, 'options.allowCredentials');
        $this->assertGuest('admin');

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web')
            ->postJson(route('filament.admin.passkeys.registration-options'), ['confirmation_password' => 'password'])
            ->assertUnauthorized();
        $this->get('/user/passkeys/options')->assertNotFound();
    }

    public function test_password_session_can_access_dashboard_and_manage_only_own_credentials(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $own = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-key-one'), 'credential' => []]);
        $foreign = $other->passkeys()->create(['name' => 'Private key label', 'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-key-two'), 'credential' => []]);
        $this->actingAsVerifiedAdmin($admin);

        $this->get('/admin')->assertOk();
        $this->get(route('filament.admin.pages.passkeys'))->assertOk()->assertDontSee($foreign->name);

        $this->postJson(route('filament.admin.passkeys.registration-options'), ['confirmation_password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation_password');
        $this->postJson(route('filament.admin.passkeys.registration-options'), ['confirmation_password' => 'password'])
            ->assertOk()->assertJsonPath('options.authenticatorSelection.userVerification', 'required');

        $confirm = ['confirmation_password' => 'password'];
        $this->patchJson(route('filament.admin.passkeys.rename', $foreign->id), $confirm + ['name' => 'Unknown'])
            ->assertNotFound();
        $this->patchJson(route('filament.admin.passkeys.rename', $own->id), $confirm + ['name' => 'Laptop'])
            ->assertOk();
        $this->assertSame('Laptop', $own->fresh()->name);
        $this->deleteJson(route('filament.admin.passkeys.revoke', $own->id), $confirm)->assertUnprocessable();
        $this->assertModelExists($own);
    }

    public function test_passkey_policy_cannot_be_disabled_by_password_recovery_and_invalidates_passkey_sessions(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $key = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-active', 'credential' => []]);
        $this->actingAsVerifiedAdmin($admin);
        $payload = ['confirmation_password' => 'password', 'enabled' => false];
        $this->patchJson(route('filament.admin.passkeys.status'), $payload)->assertUnprocessable();
        $this->assertTrue($admin->fresh()->adminPasskeysEnabled());

        $this->withSession(['admin.authentication.passkey' => $key->id]);
        $this->patchJson(route('filament.admin.passkeys.status'), $payload)->assertOk();
        $this->assertFalse($admin->fresh()->adminPasskeysEnabled());
        $this->assertModelExists($key);
        $this->get('/admin')->assertRedirect('/admin/login');

        $this->actingAsVerifiedAdmin($admin)
            ->deleteJson(route('filament.admin.passkeys.revoke', $key->id), ['confirmation_password' => 'password'])
            ->assertOk();
        $this->assertModelMissing($key);
        $this->patchJson(route('filament.admin.passkeys.status'), ['enabled' => true, 'confirmation_password' => 'password'])
            ->assertUnprocessable();
    }

    public function test_cloudflare_access_changes_require_owner_and_recent_passkey_and_verify_remote_policy(): void
    {
        $this->freezeTime();
        $admin = User::factory()->create(['is_admin' => true]);
        $key = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-cloudflare', 'credential' => []]);
        $file = tempnam(sys_get_temp_dir(), 'access-test-');
        $account = str_repeat('1', 32);
        $app = '11111111-1111-1111-1111-111111111111';
        $policy = '22222222-2222-2222-2222-222222222222';
        file_put_contents($file, json_encode(['account_id' => $account, 'app_id' => $app, 'owner_email' => $admin->email, 'token' => str_repeat('x', 32)], JSON_THROW_ON_ERROR));
        config(['services.cloudflare_admin_access.credentials_file' => $file]);
        $url = 'https://api.cloudflare.com/client/v4/accounts/'.$account.'/access/apps/'.$app;
        $allow = ['name' => 'Owner allow', 'decision' => 'allow', 'precedence' => 1];
        $bypass = ['id' => $policy, 'name' => 'Shopee Cashback - temporary admin Access bypass', 'decision' => 'bypass', 'precedence' => 2, 'include' => [['everyone' => []]], 'exclude' => [], 'require' => []];
        $policies = [$allow];
        Http::preventStrayRequests();
        Http::fake([
            $url => Http::response(['success' => true, 'result' => ['type' => 'self_hosted', 'domain' => parse_url(config('app.url'), PHP_URL_HOST).'/admin']]),
            $url.'/policies*' => function ($request) use (&$policies, $allow, $bypass, $policy) {
                if ($request->method() === 'POST') {
                    $this->assertSame('bypass', $request['decision']);
                    $policies = [$allow, $bypass];
                } elseif ($request->method() === 'DELETE') {
                    $this->assertStringEndsWith('/'.$policy, $request->url());
                    $policies = [$allow];
                }

                return Http::response(['success' => true, 'result' => $policies]);
            },
        ]);

        try {
            $route = route('filament.admin.passkeys.cloudflare-access');
            $other = User::factory()->create(['is_admin' => true]);
            $this->actingAsVerifiedAdmin($other)->patchJson($route, ['enabled' => false, 'confirmation_password' => 'password'])->assertForbidden();
            $this->actingAsVerifiedAdmin($admin)->patchJson($route, ['enabled' => false, 'confirmation_password' => 'password'])->assertUnprocessable();
            Http::assertNothingSent();

            $this->withSession(['admin.authentication.passkey' => $key->id]);
            $this->patchJson($route, ['enabled' => false, 'confirmation_password' => 'password'])->assertOk();
            $this->assertSame([$allow, $bypass], $policies);
            $this->patchJson($route, ['enabled' => true, 'confirmation_password' => 'password'])->assertOk();
            $this->assertSame([$allow], $policies);
        } finally {
            unlink($file);
        }
    }

    public function test_revocation_ends_an_existing_session_bound_to_the_removed_passkey(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $current = $admin->passkeys()->create(['name' => 'Current', 'credential_id' => 'fixture-active', 'credential' => []]);
        $admin->passkeys()->create(['name' => 'Backup', 'credential_id' => 'fixture-spare', 'credential' => []]);
        $this->actingAsVerifiedAdmin($admin)->withSession(['admin.authentication.passkey' => $current->id]);

        $this->get('/admin')->assertOk();
        $this->deleteJson(route('filament.admin.passkeys.revoke', $current->id), ['confirmation_password' => 'password'])->assertOk();
        $this->assertModelMissing($current);

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
    }

    public function test_long_admin_session_does_not_extend_recent_passkey_verification(): void
    {
        AppSetting::current()->update(['session_lifetime_minutes' => 43200]);
        $admin = User::factory()->create(['is_admin' => true]);
        $key = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-long-session', 'credential' => []]);
        $this->actingAsVerifiedAdmin($admin)->withSession(['admin.authentication.passkey' => $key->id]);

        $this->assertTrue(AdminSessionSecurity::hasRecentPasskey(session()->driver()));
        $this->travel(6)->minutes();
        $this->get('/admin')->assertOk();
        $this->assertFalse(AdminSessionSecurity::hasRecentPasskey(session()->driver()));
        $this->travel(1)->days();
        $this->get('/admin')->assertOk();
        $this->travel(31)->days();
        $this->get('/admin')->assertRedirect('/admin/login');
    }
}

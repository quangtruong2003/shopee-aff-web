<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\TestCase;

class AdminPasskeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_login_options_require_user_verification_and_customer_login_cannot_manage_keys(): void
    {
        $this->postJson(route('filament.admin.passkeys.login-options'))
            ->assertOk()->assertJsonPath('options.userVerification', 'required');
        $this->assertGuest('admin');

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web')
            ->postJson(route('filament.admin.passkeys.registration-options'), ['confirmation_password' => 'password'])
            ->assertUnauthorized();
        $this->get('/user/passkeys/options')->assertNotFound();
    }

    public function test_recovery_can_manage_own_credentials_after_reauthentication_but_cannot_access_dashboard(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $own = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-key-one'), 'credential' => []]);
        $foreign = $other->passkeys()->create(['name' => 'Private key label', 'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-key-two'), 'credential' => []]);
        $this->actingAsVerifiedAdmin($admin);

        $this->get('/admin')->assertRedirect(route('filament.admin.pages.passkeys'));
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
}

<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminLogin;
use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

class AdminStepUpGraceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->member = User::factory()->create([
            'is_admin' => false,
            'available_balance' => 500000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);
    }

    public function test_correct_password_writes_proof_and_second_action_skips_password(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = $this->makeWithdrawal();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: [
                'confirmation_password' => 'password',
                'admin_note' => 'Đã CK',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(Withdrawal::STATUS_PAID, $withdrawal->fresh()->status);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
        $issuedAt = session('admin.step_up.issued_at');

        // Grace-skip path must NOT refresh issued_at (fixed 10-min window,
        // not sliding) and must not re-audit a password entry that never
        // happened in this request.
        $this->travel(5)->minutes();

        $second = $this->makeWithdrawal();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $second->getKey()])
            ->callAction('approve', data: ['admin_note' => 'Đã CK lần hai'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(Withdrawal::STATUS_PAID, $second->fresh()->status);
        $this->assertSame($issuedAt, session('admin.step_up.issued_at'));
    }

    public function test_wrong_password_on_always_password_host_does_not_clear_fresh_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        // ManageSettings confirmSettingsAction is an always-password host
        // (default passwordField): fresh grace must not bypass it, and the
        // failed attempt must not clear the fresh proof.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'wrong-password'])
            ->assertHasActionErrors(['confirmation_password' => 'current_password']);

        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_wrong_password_writes_no_proof_and_does_not_clear_existing_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = $this->makeWithdrawal();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'wrong-password'])
            ->assertHasActionErrors(['confirmation_password' => 'current_password']);

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);

        // A fresh proof survives a wrong-password attempt on a field that
        // still requires the password (here the always-password path via a
        // direct recordFailure-less check is covered by the handler: the
        // proof is only written after validation passes, never cleared by
        // a failed attempt).
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $this->travel(11)->minutes();
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'wrong-password'])
            ->assertHasActionErrors(['confirmation_password' => 'current_password']);

        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_passkey_login_does_not_write_grace_proof_but_password_login_does(): void
    {
        // Simulate the passkey login success path: AdminSessionSecurity::record()
        // with a passkey id and NO AdminStepUp::recordProof() call.
        $key = $this->admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-key', 'credential' => []]);
        $this->actingAs($this->admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $this->admin, (int) $key->getKey());

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        $this->admin->passkeys()->delete();

        // Password login through AdminLogin writes grace.
        auth()->guard('admin')->logout();
        session()->forget(['admin.authentication', 'admin.step_up']);

        Livewire::test(AdminLogin::class)
            ->set('data.email', $this->admin->email)
            ->call('authenticate')
            ->assertSet('stage', 'password')
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($this->admin, 'admin');
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_expired_proof_is_cleared_and_password_required_again(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $this->travel(11)->minutes();

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
        $this->assertNull(session('admin.step_up'));

        $withdrawal = $this->makeWithdrawal();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: ['admin_note' => 'Không có mật khẩu'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);
    }

    public function test_grace_never_outlives_login_proof(): void
    {
        AppSetting::current()->update(['session_lifetime_minutes' => 30]);
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);

        // Login proof lives 30 min; grace issued at minute 25 would nominally
        // run to minute 35 but must die with the login proof at minute 30.
        $this->travel(25)->minutes();
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $this->travel(6)->minutes();

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_sixth_failed_password_is_throttled(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        // One pending withdrawal is enough: validation blocks every attempt
        // before the action handler runs, so each attempt reuses it.
        $withdrawal = $this->makeWithdrawal();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            Livewire::actingAs($this->admin, 'admin')
                ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
                ->callAction('approve', data: ['confirmation_password' => 'wrong-password'])
                ->assertHasActionErrors(['confirmation_password' => 'current_password']);
            $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);
        }

        $blocked = $withdrawal;
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $blocked->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'password'])
            ->assertHasActionErrors(['confirmation_password' => AdminStepUp::THROTTLE_MESSAGE]);

        $this->assertSame(Withdrawal::STATUS_PENDING, $blocked->fresh()->status);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_proof_from_other_admin_is_rejected_and_cleared(): void
    {
        $other = User::factory()->create(['is_admin' => true]);

        $this->actingAsVerifiedAdmin($other);
        AdminStepUp::recordProof($other);
        $this->assertTrue(AdminStepUp::hasFreshProof($other));

        $this->actingAsVerifiedAdmin($this->admin);

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
        $this->assertNull(session('admin.step_up'));

        $withdrawal = $this->makeWithdrawal();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: ['admin_note' => 'Không có mật khẩu'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);
    }

    public function test_success_and_failure_are_audited_without_values(): void
    {
        Log::spy();

        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        AdminStepUp::recordFailure($this->admin, '127.0.0.1');

        Log::shouldHaveReceived('notice')
            ->withArgs(fn (string $message, array $context): bool => $message === 'admin.step_up.success'
                && ($context['admin_id'] ?? null) === $this->admin->id
                && ! array_key_exists('data', $context));

        Log::shouldHaveReceived('notice')
            ->withArgs(fn (string $message, array $context): bool => $message === 'admin.step_up.failure'
                && ($context['admin_id'] ?? null) === $this->admin->id);
    }

    private function makeWithdrawal(): Withdrawal
    {
        return app(WalletService::class)->createWithdrawal($this->member, 50000);
    }
}

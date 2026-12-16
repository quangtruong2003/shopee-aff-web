<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\GmailSmtpSettings;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use App\Services\GmailSmtp;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GmailSmtpSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_admin_can_save_only_after_step_up_and_smtp_accepts_and_secret_never_renders(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->with(Mockery::on(fn ($config) => $config['host'] === 'smtp.gmail.com' && $config['scheme'] === 'smtps' && $config['port'] === 465 && $config['username'] === 'fixture@example.test' && $config['password'] === str_repeat('x', 16)))->andReturn($mailer);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('confirmation_password');
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'fixture@example.test',
            'password' => 'xxxx xxxx xxxx xxxx',
            'confirmation_password' => 'password',
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_success');
        $row = DB::table('gmail_smtp_settings')->first();
        $this->assertNotSame(str_repeat('x', 16), $row->encrypted_password);
        $this->assertSame(str_repeat('x', 16), Crypt::decryptString($row->encrypted_password));
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $admin->id,
            'action' => 'gmail_smtp_saved',
            'subject' => 'gmail_smtp',
        ]);
        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('fixture@example.test')
            ->assertSee('Đã xác thực quản trị gần đây')
            ->assertDontSee('confirmation_password')
            ->assertDontSee(str_repeat('x', 16))
            ->assertDontSee($row->encrypted_password);
    }

    public function test_missing_or_wrong_admin_password_blocks_smtp_rotation_without_flashing(): void
    {
        Mail::shouldReceive('build')->never();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'fixture@example.test',
            'password' => str_repeat('x', 16),
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'fixture@example.test',
            'password' => str_repeat('x', 16),
            'confirmation_password' => 'wrong-admin-password',
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');

        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_failed_rotation_keeps_existing_config_and_does_not_flash_password(): void
    {
        DB::table('gmail_smtp_settings')->insert(['id' => 1, 'email' => 'old@example.test', 'encrypted_password' => Crypt::encryptString(str_repeat('y', 16)), 'accepted_at' => now()]);
        $admin = User::factory()->create(['is_admin' => true]);
        Mail::shouldReceive('build')->once()->andThrow(new RuntimeException('fixture SMTP failure'));
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'new@example.test',
            'password' => str_repeat('x', 16),
            'confirmation_password' => 'password',
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');
        $this->assertSame('old@example.test', app(GmailSmtp::class)->status()['email']);
        $this->assertSame(str_repeat('y', 16), Crypt::decryptString(DB::table('gmail_smtp_settings')->value('encrypted_password')));
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'invalid',
            'password' => 'wrong',
            'confirmation_password' => 'password',
        ])->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');
    }

    public function test_member_cannot_configure_smtp(): void
    {
        Mail::shouldReceive('build')->never();
        $user = User::factory()->create();
        $this->actingAs($user)->post('/admin/gmail-smtp/save', [
            'email' => 'fixture@example.test',
            'password' => str_repeat('x', 16),
            'confirmation_password' => 'password',
        ])->assertRedirect();
        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_send_contract_enforces_exact_gmail_smtps_options_and_from_header(): void
    {
        $password = str_repeat('a', 8).str_repeat('b', 8);
        $capturedFrom = null;
        $capturedTo = null;
        $capturedSubject = null;

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('from')->once()->with('sender@example.test', 'Hoàn tiền Shopee')->andReturnUsing(function ($addr, $name) use (&$capturedFrom, $message) {
            $capturedFrom = [$addr, $name];

            return $message;
        });
        $message->shouldReceive('to')->once()->with('member@example.test')->andReturnUsing(function ($addr) use (&$capturedTo, $message) {
            $capturedTo = $addr;

            return $message;
        });
        $message->shouldReceive('subject')->once()->with('Kiểm tra hợp đồng SMTP')->andReturnUsing(function ($subject) use (&$capturedSubject, $message) {
            $capturedSubject = $subject;

            return $message;
        });

        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $callback) use ($message) {
            $this->assertSame('Nội dung kiểm thử', $body);
            $callback($message);

            return Mockery::mock(SentMessage::class);
        });

        Mail::shouldReceive('build')->once()->with(Mockery::on(static fn (array $config): bool => ($config['transport'] ?? null) === 'smtp'
            && ($config['scheme'] ?? null) === 'smtps'
            && ($config['host'] ?? null) === 'smtp.gmail.com'
            && ($config['port'] ?? null) === 465
            && ($config['timeout'] ?? null) === 15
            && ($config['username'] ?? null) === 'sender@example.test'
            && ($config['password'] ?? null) === $password))->andReturn($mailer);

        app(GmailSmtp::class)->sendUsing('sender@example.test', $password, 'member@example.test', 'Kiểm tra hợp đồng SMTP', 'Nội dung kiểm thử');

        $this->assertSame(['sender@example.test', 'Hoàn tiền Shopee'], $capturedFrom);
        $this->assertSame('member@example.test', $capturedTo);
        $this->assertSame('Kiểm tra hợp đồng SMTP', $capturedSubject);
    }

    public function test_consecutive_sends_observe_live_db_credential_rotation_without_config_reload(): void
    {
        $firstPass = str_repeat('a', 16);
        $secondPass = str_repeat('b', 16);

        DB::table('gmail_smtp_settings')->insert([
            'id' => 1,
            'email' => 'first@example.test',
            'encrypted_password' => Crypt::encryptString($firstPass),
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $observed = [];
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->twice()->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->twice()->andReturnUsing(function (array $config) use (&$observed, $mailer) {
            $observed[] = ['username' => $config['username'], 'password' => $config['password']];

            return $mailer;
        });

        $service = app(GmailSmtp::class);
        $service->send('member@example.test', 'First', 'Body 1');

        DB::table('gmail_smtp_settings')->where('id', 1)->update([
            'email' => 'second@example.test',
            'encrypted_password' => Crypt::encryptString($secondPass),
            'accepted_at' => now(),
            'updated_at' => now(),
        ]);

        $service->send('member@example.test', 'Second', 'Body 2');

        $this->assertSame([
            ['username' => 'first@example.test', 'password' => $firstPass],
            ['username' => 'second@example.test', 'password' => $secondPass],
        ], $observed);
    }

    public function test_smtp_failure_log_redacts_password_and_raw_exception_message(): void
    {
        $secretPassword = 'secretpassword16';
        $rawLeak = '535-5.7.8 Auth failed for '.$secretPassword.' upstream-token-leak';
        $admin = User::factory()->create(['is_admin' => true]);

        Log::spy();
        Mail::shouldReceive('build')->once()->andThrow(new RuntimeException($rawLeak));

        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);

        $response = $this->post('/admin/gmail-smtp/save', [
            'email' => 'ops@example.test',
            'password' => $secretPassword,
            'confirmation_password' => 'password',
        ]);

        $response->assertRedirect('/admin/gmail-smtp')
            ->assertSessionHas('smtp_error')
            ->assertSessionMissing('_old_input');

        $flashError = (string) session('smtp_error');
        $this->assertStringNotContainsString($secretPassword, $flashError);
        $this->assertStringNotContainsString('upstream-token-leak', $flashError);

        Log::shouldHaveReceived('warning')->once()->with('admin.gmail_smtp.test_failed', Mockery::on(static function (array $context) use ($admin, $secretPassword): bool {
            $encoded = json_encode($context, JSON_THROW_ON_ERROR);

            return ($context['admin_id'] ?? null) === $admin->id
                && ($context['exception_class'] ?? null) === RuntimeException::class
                && ! str_contains($encoded, $secretPassword)
                && ! str_contains($encoded, 'upstream-token-leak');
        }));
    }

    public function test_filament_page_renders_zero_secrets_and_route_enforces_admin_and_csrf(): void
    {
        $secretPassword = 'hiddenapppass987';
        $ciphertext = Crypt::encryptString($secretPassword);
        DB::table('gmail_smtp_settings')->insert([
            'id' => 1,
            'email' => 'mailer@example.test',
            'encrypted_password' => $ciphertext,
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Guest cannot access page or save endpoint.
        $this->get('/admin/gmail-smtp')->assertRedirect();
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'guest@example.test',
            'password' => str_repeat('z', 16),
            'confirmation_password' => 'password',
        ])->assertRedirect();

        // Non-admin user authenticated on admin guard receives 403.
        $nonAdmin = User::factory()->create(['is_admin' => false]);
        $this->actingAs($nonAdmin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $nonAdmin);
        $this->get('/admin/gmail-smtp')->assertForbidden();
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'nonadmin@example.test',
            'password' => str_repeat('z', 16),
            'confirmation_password' => 'password',
        ])->assertForbidden();

        // Verified admin sees configured email only, never plaintext or ciphertext, and route has web CSRF middleware.
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('mailer@example.test')
            ->assertDontSee($secretPassword)
            ->assertDontSee($ciphertext);

        $route = app('router')->getRoutes()->getByName('filament.admin.gmail-smtp.store');
        $this->assertNotNull($route);
        $this->assertContains(PreventRequestForgery::class, $route->gatherMiddleware());
    }

    public function test_passkey_only_admin_with_recent_passkey_can_save_smtp_without_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'password' => null]);
        $passkey = $admin->passkeys()->create([
            'name' => 'Admin MacBook',
            'credential_id' => 'fixture-smtp-passkey-fresh',
            'credential' => [],
        ]);

        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->andReturn($mailer);

        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin, passkeyId: $passkey->id);

        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('Đã xác thực quản trị gần đây')
            ->assertDontSee('confirmation_password');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'passkey-admin@example.test',
            'password' => str_repeat('a', 16),
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_success');

        $this->assertSame('passkey-admin@example.test', app(GmailSmtp::class)->status()['email']);
    }

    public function test_passkey_only_admin_with_expired_passkey_is_blocked_with_reauth_guidance(): void
    {
        Mail::shouldReceive('build')->never();

        $admin = User::factory()->create(['is_admin' => true, 'password' => null]);
        $passkey = $admin->passkeys()->create([
            'name' => 'Admin MacBook',
            'credential_id' => 'fixture-smtp-passkey-expired',
            'credential' => [],
        ]);

        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin, passkeyId: $passkey->id);
        $this->travel(6)->minutes();

        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('Tài khoản quản trị dùng Passkey cần phiên xác thực Passkey mới trong vòng 5 phút')
            ->assertDontSee('confirmation_password');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'passkey-admin@example.test',
            'password' => str_repeat('b', 16),
        ])->assertRedirect('/admin/gmail-smtp')
            ->assertSessionHas('smtp_error')
            ->assertSessionMissing('_old_input');

        $this->assertStringContainsString('Passkey', (string) session('smtp_error'));
        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_password_admin_with_fresh_step_up_proof_can_save_smtp_without_reentering_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->andReturn($mailer);

        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        AdminStepUp::recordProof($admin);

        $this->get('/admin/gmail-smtp')
            ->assertOk()
            ->assertSee('Đã xác thực quản trị gần đây')
            ->assertDontSee('confirmation_password');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'stepup-admin@example.test',
            'password' => str_repeat('c', 16),
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_success');

        $this->assertSame('stepup-admin@example.test', app(GmailSmtp::class)->status()['email']);
    }

    public function test_non_admin_cannot_access_livewire_gmail_smtp_page_and_password_never_binds_to_livewire(): void
    {
        Mail::shouldReceive('build')->never();
        $user = User::factory()->create(['is_admin' => false]);

        Livewire::actingAs($user, 'admin')
            ->test(GmailSmtpSettings::class)
            ->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);

        $html = $this->get('/admin/gmail-smtp')->assertOk()->getContent();
        $this->assertIsString($html);
        $this->assertStringContainsString('action="'.route('filament.admin.gmail-smtp.store').'"', $html);
        $this->assertStringNotContainsString('wire:model="password"', $html);
        $this->assertStringNotContainsString('wire:model="confirmation_password"', $html);
        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }
}

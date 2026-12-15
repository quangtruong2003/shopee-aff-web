<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use App\Services\GmailSmtp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GmailSmtpSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_only_after_smtp_accepts_and_secret_never_renders(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->with(Mockery::on(fn ($config) => $config['host'] === 'smtp.gmail.com' && $config['scheme'] === 'smtps' && $config['port'] === 465 && $config['username'] === 'fixture@example.test' && $config['password'] === str_repeat('x', 16)))->andReturn($mailer);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->post('/admin/gmail-smtp/save', ['email' => 'fixture@example.test', 'password' => 'xxxx xxxx xxxx xxxx'])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_success');
        $row = DB::table('gmail_smtp_settings')->first();
        $this->assertNotSame(str_repeat('x', 16), $row->encrypted_password);
        $this->assertSame(str_repeat('x', 16), Crypt::decryptString($row->encrypted_password));
        $this->get('/admin/gmail-smtp')->assertOk()->assertSee('fixture@example.test')->assertDontSee(str_repeat('x', 16))->assertDontSee($row->encrypted_password);
    }

    public function test_failed_rotation_keeps_existing_config_and_does_not_flash_password(): void
    {
        DB::table('gmail_smtp_settings')->insert(['id' => 1, 'email' => 'old@example.test', 'encrypted_password' => Crypt::encryptString(str_repeat('y', 16)), 'accepted_at' => now()]);
        $admin = User::factory()->create(['is_admin' => true]);
        Mail::shouldReceive('build')->once()->andThrow(new RuntimeException('fixture SMTP failure'));
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->post('/admin/gmail-smtp/save', ['email' => 'new@example.test', 'password' => str_repeat('x', 16)])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');
        $this->assertSame('old@example.test', app(GmailSmtp::class)->status()['email']);
        $this->assertSame(str_repeat('y', 16), Crypt::decryptString(DB::table('gmail_smtp_settings')->value('encrypted_password')));
        $this->post('/admin/gmail-smtp/save', ['email' => 'invalid', 'password' => 'wrong'])->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');
    }

    public function test_member_cannot_configure_smtp(): void
    {
        Mail::shouldReceive('build')->never();
        $user = User::factory()->create();
        $this->actingAs($user)->post('/admin/gmail-smtp/save', ['email' => 'fixture@example.test', 'password' => str_repeat('x', 16)])->assertRedirect();
        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }
}

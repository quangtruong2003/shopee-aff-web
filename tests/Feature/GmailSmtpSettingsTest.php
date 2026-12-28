<?php

namespace Tests\Feature;

use App\Filament\Pages\GmailSmtpSettings;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\GmailSmtp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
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
        $mailer->shouldReceive('send')
            ->once()
            ->with(
                ['html' => 'emails.transactional', 'text' => 'emails.transactional-text'],
                Mockery::on(static fn (array $data): bool => $data['heading'] === 'Kết nối gửi email đã sẵn sàng'
                    && ! str_contains(implode(' ', $data['lines']), 'OTP')),
                Mockery::type('callable'),
            )
            ->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->with(Mockery::on(fn ($config) => $config['host'] === 'smtp.gmail.com' && $config['scheme'] === 'smtps' && $config['port'] === 465 && $config['username'] === 'fixture@example.test' && $config['password'] === str_repeat('x', 16)))->andReturn($mailer);
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->post('/admin/gmail-smtp/save', [
            'email' => 'fixture@example.test',
            'password' => 'xxxx xxxx xxxx xxxx',
            'confirmation_password' => 'password',
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_success');
        $row = DB::table('gmail_smtp_settings')->first();
        $this->assertNotSame(str_repeat('x', 16), $row->encrypted_password);
        $this->assertSame(str_repeat('x', 16), Crypt::decryptString($row->encrypted_password));
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'settings.updated',
            'admin_id' => $admin->id,
        ]);
        $audit = AdminAuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame('fixture@example.test', $audit->new_values_json['email'] ?? null);
        $this->assertStringNotContainsString(str_repeat('x', 16), json_encode($audit->new_values_json, JSON_THROW_ON_ERROR));
        $this->get('/admin/gmail-smtp')->assertOk()->assertSee('fixture@example.test')->assertDontSee(str_repeat('x', 16))->assertDontSee($row->encrypted_password);
    }

    public function test_failed_rotation_keeps_existing_config_and_does_not_flash_password(): void
    {
        DB::table('gmail_smtp_settings')->insert(['id' => 1, 'email' => 'old@example.test', 'encrypted_password' => Crypt::encryptString(str_repeat('y', 16)), 'accepted_at' => now()]);
        $admin = User::factory()->create(['is_admin' => true]);
        Mail::shouldReceive('build')->once()->andThrow(new RuntimeException('fixture SMTP failure'));
        $this->actingAs($admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $admin);
        $this->post('/admin/gmail-smtp/save', ['email' => 'new@example.test', 'password' => str_repeat('x', 16), 'confirmation_password' => 'password'])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error')->assertSessionMissing('_old_input');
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

    public function test_admin_can_save_via_livewire_async_action_and_password_is_cleared(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        RateLimiter::clear('admin-gmail-smtp:'.$admin->id);

        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('send')
            ->once()
            ->with(
                ['html' => 'emails.transactional', 'text' => 'emails.transactional-text'],
                Mockery::type('array'),
                Mockery::type('callable'),
            )
            ->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')
            ->once()
            ->with(Mockery::on(fn (array $config): bool => $config['host'] === 'smtp.gmail.com'
                && $config['scheme'] === 'smtps'
                && $config['port'] === 465
                && $config['username'] === 'livewire@example.test'
                && $config['password'] === str_repeat('z', 16)))
            ->andReturn($mailer);

        $component = Livewire::actingAs($admin, 'admin')
            ->test(GmailSmtpSettings::class)
            ->set('email', '  Livewire@Example.test  ')
            ->set('password', 'zzzz zzzz zzzz zzzz')
            ->set('confirmation_password', 'password')
            ->call('save')
            ->assertSet('email', 'livewire@example.test')
            ->assertSet('password', '')
            ->assertSet('statusError', null)
            ->assertNotified('Đã lưu cấu hình Gmail SMTP')
            ->assertSee('livewire@example.test')
            ->assertSee('Đã cấu hình')
            ->assertDontSee(str_repeat('z', 16));

        $row = DB::table('gmail_smtp_settings')->first();
        $this->assertNotNull($row);
        $this->assertSame('livewire@example.test', $row->email);
        $this->assertSame(str_repeat('z', 16), Crypt::decryptString($row->encrypted_password));
        $component->assertDontSee($row->encrypted_password);
    }

    public function test_livewire_validation_and_smtp_failure_keep_existing_config_and_clear_password(): void
    {
        DB::table('gmail_smtp_settings')->insert([
            'id' => 1,
            'email' => 'old@example.test',
            'encrypted_password' => Crypt::encryptString(str_repeat('y', 16)),
            'accepted_at' => now(),
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        RateLimiter::clear('admin-gmail-smtp:'.$admin->id);

        Mail::shouldReceive('build')->once()->andThrow(new RuntimeException('fixture SMTP failure'));

        Livewire::actingAs($admin, 'admin')
            ->test(GmailSmtpSettings::class)
            ->assertSet('email', 'old@example.test')
            ->assertSet('password', '')
            ->set('email', 'invalid-email')
            ->set('password', 'short')
            ->call('save')
            ->assertSet('password', '')
            ->assertSet('statusSuccess', null)
            ->assertSet('statusError', 'Kiểm tra địa chỉ Gmail và App Password gồm 16 ký tự.')
            ->assertNotified('Thông tin Gmail SMTP chưa hợp lệ')
            ->set('email', 'new@example.test')
            ->set('password', 'xxxx xxxx xxxx xxxx')
            ->set('confirmation_password', 'password')
            ->call('save')
            ->assertSet('password', '')
            ->assertSet('statusSuccess', null)
            ->assertNotified('Không thể xác nhận gửi SMTP')
            ->assertDontSee(str_repeat('x', 16));

        $this->assertSame('old@example.test', app(GmailSmtp::class)->status()['email']);
        $this->assertSame(str_repeat('y', 16), Crypt::decryptString(DB::table('gmail_smtp_settings')->value('encrypted_password')));
    }

    public function test_livewire_save_enforces_rate_limit_and_clears_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $rateLimitKey = 'admin-gmail-smtp:'.$admin->id;
        RateLimiter::clear($rateLimitKey);
        Mail::shouldReceive('build')->never();

        for ($i = 0; $i < 3; $i++) {
            RateLimiter::hit($rateLimitKey, 60);
        }

        Livewire::actingAs($admin, 'admin')
            ->test(GmailSmtpSettings::class)
            ->set('email', 'throttled@example.test')
            ->set('password', 'xxxx xxxx xxxx xxxx')
            ->call('save')
            ->assertSet('password', '')
            ->assertSet('statusSuccess', null)
            ->assertNotified('Thao tác quá nhanh')
            ->assertSee('Bạn thao tác quá nhanh')
            ->assertDontSee(str_repeat('x', 16));

        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_non_admin_cannot_access_livewire_gmail_smtp_page(): void
    {
        Mail::shouldReceive('build')->never();
        $user = User::factory()->create(['is_admin' => false]);

        Livewire::actingAs($user, 'admin')
            ->test(GmailSmtpSettings::class)
            ->assertForbidden();

        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_gmail_smtp_renders_branded_multipart_html_and_text_with_reply_to(): void
    {
        config(['app.url' => 'https://hoantienshopee.online']);
        AppSetting::current()->update([
            'brand_name' => 'Shopee Cashback',
            'brand_slogan' => 'Hoàn tiền mua sắm minh bạch — rút tiền nhanh về ngân hàng',
        ]);

        $arrayMailer = Mail::mailer('array');
        $arrayMailer->getSymfonyTransport()->flush();

        Mail::shouldReceive('build')
            ->once()
            ->with(Mockery::on(static fn (array $config): bool => $config['host'] === 'smtp.gmail.com'
                && $config['scheme'] === 'smtps'
                && $config['port'] === 465
                && $config['local_domain'] === 'hoantienshopee.online'
                && $config['username'] === 'hoantienshopee.online@gmail.com'
                && $config['password'] === str_repeat('a', 16)))
            ->andReturn($arrayMailer);

        app(GmailSmtp::class)->sendTemplateUsing(
            'hoantienshopee.online@gmail.com',
            str_repeat('a', 16),
            'member@example.test',
            'Yêu cầu đặt lại mật khẩu tài khoản',
            [
                'heading' => 'Đặt lại mật khẩu',
                'greeting' => "Xin chào O'Brien & Co,",
                'lines' => ['Nhấn vào nút bên dưới để tạo mật khẩu mới.'],
                'actionLabel' => 'Đặt lại mật khẩu',
                'actionUrl' => 'https://hoantienshopee.online/reset-password/sample-token?email=member%40example.test&ref=test',
                'outro' => 'Nếu bạn không gửi yêu cầu này, hãy bỏ qua email.',
            ],
        );

        $messages = $arrayMailer->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();
        $this->assertSame('Shopee Cashback', $email->getFrom()[0]->getName());
        $this->assertSame('hoantienshopee.online@gmail.com', $email->getFrom()[0]->getAddress());
        $this->assertSame('Shopee Cashback', $email->getReplyTo()[0]->getName());
        $this->assertSame('hoantienshopee.online@gmail.com', $email->getReplyTo()[0]->getAddress());
        $this->assertSame('Yêu cầu đặt lại mật khẩu tài khoản', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('Shopee Cashback', $html);
        $this->assertStringContainsString('#e85a1c', $html);
        $this->assertStringContainsString('https://hoantienshopee.online/brand/favicon-192.png', $html);
        $this->assertStringContainsString('O&#039;Brien &amp; Co', $html);
        $this->assertStringContainsString('href="https://hoantienshopee.online/reset-password/sample-token?email=member%40example.test&amp;ref=test"', $html);
        $this->assertStringNotContainsString('Sao chép và dán đường dẫn', $html);
        $this->assertStringContainsString("Xin chào O'Brien & Co,", (string) $email->getTextBody());
        $this->assertStringContainsString('Đặt lại mật khẩu: https://hoantienshopee.online/reset-password/sample-token?email=member%40example.test&ref=test', (string) $email->getTextBody());
        $this->assertStringContainsString('Email được gửi tự động từ Shopee Cashback.', (string) $email->getTextBody());
    }
}

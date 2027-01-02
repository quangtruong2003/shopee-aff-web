<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\GmailSmtp;
use App\Services\InternalAnalyticsService;
use App\Support\AdminPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class HostHeaderInjectionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'A river beside the mountain 47';

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true);
    }

    public function test_x_forwarded_host_is_ignored_for_auth_redirects_and_login_forms(): void
    {
        $unauthenticated = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://shopee-aff-web.test/wallet');

        $unauthenticated->assertRedirect('https://shopee-aff-web.test/login');
        $this->assertStringNotContainsString('evil.example', (string) $unauthenticated->headers->get('Location'));

        $loginPage = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://shopee-aff-web.test/login')
            ->assertOk();

        $loginPage->assertDontSee('evil.example', false)
            ->assertSee('action="https://shopee-aff-web.test/login"', false);

        $user = User::factory()->create([
            'email' => 'member@example.test',
            'password' => self::SECRET,
        ]);

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->post('https://shopee-aff-web.test/login', [
                'email' => $user->email,
                'password' => self::SECRET,
            ])
            ->assertRedirect('https://shopee-aff-web.test/wallet');
    }

    public function test_x_forwarded_host_cannot_bypass_intended_redirect_validation(): void
    {
        $user = User::factory()->create([
            'email' => 'intended@example.test',
            'password' => self::SECRET,
        ]);

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->withSession(['url.intended' => 'https://evil.example/wallet'])
            ->post('https://shopee-aff-web.test/login', [
                'email' => $user->email,
                'password' => self::SECRET,
            ])
            ->assertRedirect('https://shopee-aff-web.test');
    }

    public function test_x_forwarded_host_cannot_poison_admin_login_redirects_or_intended_urls(): void
    {
        $adminResponse = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://shopee-aff-web.test/admin');

        $adminResponse->assertRedirect('https://shopee-aff-web.test/admin/login');
        $this->assertStringNotContainsString('evil.example', (string) $adminResponse->headers->get('Location'));

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://shopee-aff-web.test/login')
            ->assertOk();

        $request = request();
        $this->assertSame(
            'https://shopee-aff-web.test/admin/withdrawals?tab=pending',
            AdminPreferences::safeIntendedAdminUrl('/admin/withdrawals?tab=pending', $request),
        );
        $this->assertNull(AdminPreferences::safeIntendedAdminUrl('https://evil.example/admin/withdrawals', $request));
    }

    public function test_x_forwarded_host_cannot_poison_password_reset_or_telegram_magic_login_links(): void
    {
        config(['app.url' => 'https://hoantienshopee.online']);
        DB::table('gmail_smtp_settings')->upsert([[
            'id' => 1,
            'email' => 'hoantienshopee.online@gmail.com',
            'encrypted_password' => Crypt::encryptString(str_repeat('x', 16)),
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['id'], ['email', 'encrypted_password', 'accepted_at', 'updated_at']);

        $sentTemplate = null;
        $smtp = Mockery::mock(GmailSmtp::class)->makePartial();
        $smtp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $recipient, string $subject, array $template) use (&$sentTemplate): bool {
                $sentTemplate = $template;

                return true;
            });
        $this->app->instance(GmailSmtp::class, $smtp);

        $user = User::factory()->create([
            'email' => 'reset@example.test',
            'password' => self::SECRET,
        ]);

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->from('https://hoantienshopee.online/forgot-password')
            ->post('https://hoantienshopee.online/forgot-password', ['email' => $user->email])
            ->assertRedirect('https://hoantienshopee.online/forgot-password');

        $this->assertIsArray($sentTemplate);
        $this->assertStringStartsWith('https://hoantienshopee.online/reset-password/', (string) ($sentTemplate['actionUrl'] ?? ''));
        $this->assertStringNotContainsString('evil.example', (string) ($sentTemplate['actionUrl'] ?? ''));

        $forgotPage = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://hoantienshopee.online/forgot-password')
            ->assertOk()
            ->assertDontSee('evil.example', false);

        $forgotPage->assertSee('action="https://hoantienshopee.online/forgot-password"', false)
            ->assertSee('href="https://hoantienshopee.online/lien-he"', false);

        $token = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $magicUrl = 'https://hoantienshopee.online/auth/telegram/magic/'.$token->plainToken;

        $magicPage = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get($magicUrl)
            ->assertOk()
            ->assertDontSee('evil.example', false);

        $magicPage->assertSee('action="'.$magicUrl.'"', false);
    }

    public function test_x_forwarded_host_cannot_spoof_production_host_for_hsts_or_seo_endpoints(): void
    {
        $this->app->instance('env', 'production');
        AppSetting::current(fresh: true);

        $home = $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://hoantienshopee.online/')
            ->assertOk();
        $home->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->get('https://hoantienshopee.online/sitemap.xml')
            ->assertOk();

        $preview = $this->withHeader('X-Forwarded-Host', 'hoantienshopee.online')
            ->get('https://preview.example.com/')
            ->assertOk();
        $preview->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_loopback_proxies_ignore_host_prefix_and_forwarded_headers_while_keeping_proto_and_client_ip(): void
    {
        foreach (['127.0.0.1', '::1'] as $remoteAddress) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => $remoteAddress])
                ->withHeaders([
                    'X-Forwarded-Host' => 'evil.example',
                    'Forwarded' => 'host=evil.example;proto=https',
                    'X-Forwarded-Prefix' => '/evil',
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Port' => '443',
                    'X-Forwarded-For' => '203.0.113.9',
                ])
                ->get('http://shopee-aff-web.test/login')
                ->assertOk()
                ->assertDontSee('evil.example', false)
                ->assertDontSee('/evil', false);

            $response->assertSee('action="https://shopee-aff-web.test/login"', false);
            $this->assertSame('ip:203.0.113.9', app(InternalAnalyticsService::class)->requestBinding(request()));
        }
    }
}

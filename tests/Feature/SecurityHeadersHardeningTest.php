<?php

namespace Tests\Feature;

use App\Http\Middleware\ApplySeoHeaders;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\HtmlSecuritySanitizer;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class SecurityHeadersHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_dotfiles_and_vite_manifest_are_blocked_without_leaking_content(): void
    {
        foreach (['/.htaccess', '/.env', '/.git/config', '/%2eenv', '/build/manifest.json', '/build/fonts-manifest.json', '/build/hot'] as $path) {
            $response = $this->get($path);

            $response->assertNotFound()
                ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
                ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
                ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->assertSame('Not Found', $response->getContent());
        }

        $middleware = app(ApplySeoHeaders::class);
        foreach (['/.well-known/security.txt', '/.well-known/acme-challenge/fixture-token'] as $path) {
            $response = $middleware->handle(Request::create($path, 'GET'), fn () => response('well-known-ok', 200));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('well-known-ok', $response->getContent());
        }
    }

    public function test_health_endpoint_returns_plain_ok_without_html_or_external_assets(): void
    {
        $response = $this->get('/up');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private');
        $body = (string) $response->getContent();
        $this->assertSame('ok', $body);
        $this->assertStringNotContainsString('<html', strtolower($body));
        $this->assertStringNotContainsString('Shopee Cashback', $body);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $body);
        $this->assertStringNotContainsString('fonts.bunny.net', $body);
    }

    public function test_robots_txt_does_not_disclose_private_routes(): void
    {
        $this->production();
        $response = $this->get('https://hoantienshopee.online/robots.txt');

        $response->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $robots = (string) $response->getContent();
        $this->assertStringContainsString("User-agent: *\nAllow: /", $robots);
        $this->assertStringContainsString('Sitemap: https://hoantienshopee.online/sitemap.xml', $robots);
        $this->assertStringNotContainsString('Disallow:', $robots);
        foreach (['/admin', '/wallet', '/api/', '/auth/', '/orders', '/profile'] as $sensitivePath) {
            $this->assertStringNotContainsString($sensitivePath, $robots);
        }
    }

    public function test_production_public_pages_send_hardened_headers_and_strict_front_csp(): void
    {
        $this->production();
        $response = $this->get('https://hoantienshopee.online/');

        $response->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $directives = $this->parseCsp($csp);
        $this->assertSame("'self'", $directives['default-src']);
        $this->assertSame("'self' https://www.googletagmanager.com https://telegram.org https://oauth.telegram.org", $directives['script-src']);
        $this->assertMatchesRegularExpression("/^'self' 'nonce-([A-Za-z0-9+\\/=]+)'$/", $directives['style-src']);
        $this->assertStringNotContainsString("'unsafe-inline'", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertSame("'self' https://www.google-analytics.com https://region1.google-analytics.com https://oauth.telegram.org", $directives['connect-src']);
        $this->assertSame('https://oauth.telegram.org', $directives['frame-src']);
        $this->assertSame("'none'", $directives['object-src']);
        $this->assertSame("'self'", $directives['base-uri']);
        $this->assertSame("'self'", $directives['frame-ancestors']);

        $imgSources = preg_split('/\s+/', trim($directives['img-src']));
        $this->assertNotContains('https:', $imgSources);
        $this->assertContains("'self'", $imgSources);
        $this->assertContains('data:', $imgSources);
        $this->assertContains('blob:', $imgSources);
        $this->assertContains('https://*.shopee.vn', $imgSources);
        $this->assertContains('https://*.susercontent.com', $imgSources);
        $this->assertContains('https://content.accesstrade.vn', $imgSources);
        $this->assertContains('https://www.google-analytics.com', $imgSources);
        $this->assertContains('https://cdn.vietqr.io', $imgSources);
        $this->assertContains('https://t.me', $imgSources);

        $html = (string) $response->getContent();
        $this->assertDoesNotMatchRegularExpression('/\bstyle\s*=\s*["\']/i', $html);

        AppSetting::current(fresh: true)->applySectionPayload('general', ['brand_primary_color' => '#12ab34']);
        AppSetting::clearCache();
        $custom = $this->get('https://hoantienshopee.online/')->assertOk();
        $customCsp = (string) $custom->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/style-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'/", $customCsp, $nonceMatch));
        $this->assertMatchesRegularExpression(
            '/<style\b[^>]*\bnonce="'.preg_quote($nonceMatch[1], '/').'"[^>]*>:root'.preg_quote('{--primary:#12ab34;--brand:#12ab34;}', '/').'<\/style>/',
            (string) $custom->getContent(),
        );
    }

    public function test_public_and_member_pages_avoid_inline_styles_under_strict_style_csp(): void
    {
        $this->production();
        $paths = ['/', '/login', '/register', '/ma-giam-gia', '/san-deal', '/check-gia', '/check-hoan-tien', '/huong-dan', '/lien-he', '/chinh-sach-bao-mat', '/chinh-sach-hoan-tien'];
        foreach ($paths as $path) {
            $response = $this->get('https://hoantienshopee.online'.$path)->assertOk();
            $csp = (string) $response->headers->get('Content-Security-Policy');
            $this->assertMatchesRegularExpression("/style-src 'self' 'nonce-[A-Za-z0-9+\\/=]+'/", $csp, $path);
            $this->assertStringNotContainsString("style-src 'self' 'unsafe-inline'", $csp, $path);
            $this->assertDoesNotMatchRegularExpression('/\bstyle\s*=\s*["\']/i', (string) $response->getContent(), $path);
        }

        $member = User::factory()->create();
        foreach (['/profile', '/wallet', '/orders'] as $path) {
            $response = $this->actingAs($member)->get('https://hoantienshopee.online'.$path)->assertOk();
            $csp = (string) $response->headers->get('Content-Security-Policy');
            $this->assertMatchesRegularExpression("/style-src 'self' 'nonce-[A-Za-z0-9+\\/=]+'/", $csp, $path);
            $this->assertStringNotContainsString("style-src 'self' 'unsafe-inline'", $csp, $path);
            $this->assertDoesNotMatchRegularExpression('/\bstyle\s*=\s*["\']/i', (string) $response->getContent(), $path);
        }
    }

    public function test_telegram_widget_login_allows_popup_opener_while_other_pages_remain_same_origin(): void
    {
        $this->get('/login')->assertOk()->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $this->get('/register')->assertOk()->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');

        AppSetting::current(fresh: true)->update([
            'telegram_bot_username' => 'ExampleBot',
            'telegram_bot_token' => '123456:fixture-token',
        ]);
        AppSetting::clearCache();

        foreach (['/login', '/register'] as $path) {
            $this->get($path)->assertOk()
                ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups')
                ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        }
        $this->get('/')->assertOk()->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $this->get('/admin/login')->assertOk()->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_admin_login_has_full_csp_nonces_and_hides_asset_versions(): void
    {
        $this->production();
        $response = $this->get('https://hoantienshopee.online/admin/login')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $directives = $this->parseCsp($csp);

        $this->assertSame("'self'", $directives['default-src']);
        $this->assertMatchesRegularExpression("/^'self' 'nonce-([A-Za-z0-9+\\/=]+)' 'unsafe-eval'$/", $directives['script-src']);
        $this->assertStringNotContainsString("'unsafe-inline'", $directives['script-src']);
        $this->assertSame("'self' 'unsafe-inline'", $directives['style-src']);
        $this->assertSame("'self'", $directives['connect-src']);
        $this->assertSame("'self'", $directives['frame-src']);
        $this->assertSame("'none'", $directives['object-src']);
        $this->assertSame("'self'", $directives['base-uri']);
        $this->assertSame("'self'", $directives['frame-ancestors']);
        $this->assertStringContainsString("img-src 'self' data: blob: https://*.shopee.vn", $csp);
        $this->assertStringNotContainsString('img-src https:', $csp);
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');

        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $directives['script-src'], $nonceMatch));
        $nonce = $nonceMatch[1];
        $this->assertSame($nonce, Vite::cspNonce());

        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('5.12.5', $html);
        $this->assertDoesNotMatchRegularExpression('/\?id=[a-f0-9]{6,}/i', $html);
        $expectedVersion = HtmlSecuritySanitizer::assetVersionToken();
        $this->assertMatchesRegularExpression('/\?v='.preg_quote($expectedVersion, '/').'\b/', $html);
        preg_match_all('~/(?:js|css|fonts)/filament/[^"\']+\?v=([A-Za-z0-9._-]+)~', $html, $filamentVersions);
        $this->assertNotEmpty($filamentVersions[1]);
        $this->assertSame([$expectedVersion], array_values(array_unique($filamentVersions[1])));
        $this->assertMatchesRegularExpression(
            '~/livewire-[a-f0-9]{8}/livewire(?:\.min)?\.js\?v='.preg_quote($expectedVersion, '/').'~',
            $html,
        );
        $this->assertSame(1, preg_match('~/livewire-[a-f0-9]{8}/livewire(?:\.min)?\.js~', $html, $livewireScriptMatch));
        $this->get('https://hoantienshopee.online'.$livewireScriptMatch[0])->assertOk();
        $dynamicComponent = FilamentAsset::getAlpineComponentSrc('text-input/password-reveal', 'filament/forms');
        $this->assertStringEndsWith('?v='.$expectedVersion, $dynamicComponent);
        $this->assertStringNotContainsString('5.12.5', $dynamicComponent);
        $this->assertAllScriptsHaveNonce($html, $nonce);
    }

    public function test_authenticated_admin_page_keeps_full_nonce_csp_and_neutral_asset_urls(): void
    {
        $this->production();
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAsVerifiedAdmin($admin)
            ->get('https://hoantienshopee.online/admin')
            ->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $directives = $this->parseCsp($csp);
        $this->assertSame("'self'", $directives['default-src']);
        $this->assertMatchesRegularExpression("/^'self' 'nonce-([A-Za-z0-9+\\/=]+)' 'unsafe-eval'$/", $directives['script-src']);
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $directives['script-src'], $nonceMatch));

        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('5.12.5', $html);
        $this->assertDoesNotMatchRegularExpression('/\?id=[a-f0-9]{6,}/i', $html);
        $this->assertAllScriptsHaveNonce($html, $nonceMatch[1]);
    }

    public function test_shopee_worker_console_gets_nonced_style_and_hardened_csp(): void
    {
        $this->production();
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAsVerifiedAdmin($admin)
            ->withSession(['shopee_console_until' => now()->addMinutes(15)->timestamp])
            ->get('https://hoantienshopee.online/admin/shopee-worker-console')
            ->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $directives = $this->parseCsp($csp);
        $this->assertSame("'self'", $directives['default-src']);
        $this->assertMatchesRegularExpression("/^'self' 'nonce-([A-Za-z0-9+\\/=]+)'$/", $directives['script-src']);
        $this->assertMatchesRegularExpression("/^'self' 'nonce-([A-Za-z0-9+\\/=]+)'$/", $directives['style-src']);
        $this->assertSame("'none'", $directives['object-src']);
        $this->assertSame("'none'", $directives['base-uri']);
        $this->assertSame("'none'", $directives['frame-ancestors']);
        $this->assertSame("'self' wss://hoantienshopee.online", $directives['connect-src']);
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $directives['style-src'], $nonceMatch));
        $nonce = $nonceMatch[1];

        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertMatchesRegularExpression(
            '/<style\b[^>]*\bnonce="'.preg_quote($nonce, '/').'"[^>]*>/',
            (string) $response->getContent(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function parseCsp(string $csp): array
    {
        $directives = [];
        foreach (explode(';', $csp) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode(' ', $part, 2), 2, '');
            $directives[$name] = $value;
        }

        return $directives;
    }

    private function assertAllScriptsHaveNonce(string $html, string $nonce): void
    {
        preg_match_all('/<script\b[^>]*>/i', $html, $scripts);
        $this->assertNotEmpty($scripts[0]);
        foreach ($scripts[0] as $tag) {
            $this->assertMatchesRegularExpression(
                '/\bnonce="'.preg_quote($nonce, '/').'"/',
                $tag,
                'Missing or mismatched CSP nonce on script tag: '.$tag,
            );
            $this->assertMatchesRegularExpression(
                '/\bdata-csp-nonce\b/',
                $tag,
                'Missing SPA snapshot nonce-restore marker on script tag: '.$tag,
            );
        }
    }

    private function production(): void
    {
        $this->app->instance('env', 'production');
    }
}

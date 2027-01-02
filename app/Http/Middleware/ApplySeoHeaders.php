<?php

namespace App\Http\Middleware;

use App\Models\AppSetting;
use App\Services\SeoManager;
use App\Support\HtmlSecuritySanitizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ApplySeoHeaders
{
    private const FRONT_IMAGE_SOURCES = [
        "'self'",
        'data:',
        'blob:',
        'https://*.shopee.vn',
        'https://*.shopee.sg',
        'https://*.shopee.co.th',
        'https://*.shopee.com.my',
        'https://*.shopee.ph',
        'https://*.shopee.tw',
        'https://*.shopee.co.id',
        'https://*.shopee.com.br',
        'https://*.susercontent.com',
        'https://cdn.vietqr.io',
        'https://content.accesstrade.vn',
        'https://static.accesstrade.vn',
        'https://www.google-analytics.com',
        'https://region1.google-analytics.com',
        'https://googleusercontent.com',
        'https://*.googleusercontent.com',
        'https://t.me',
    ];

    public function __construct(private SeoManager $seo) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isBlockedPublicPath($request)) {
            return response('Not Found', 404, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
                'Cross-Origin-Opener-Policy' => 'same-origin',
                'Cross-Origin-Resource-Policy' => 'same-origin',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
        }

        $nonce = base64_encode(random_bytes(16));
        Vite::useCspNonce($nonce);
        $request->attributes->set('csp_nonce', $nonce);

        $response = $next($request);

        $isHtml = str_contains((string) $response->headers->get('Content-Type'), 'text/html');
        $isAdminPanel = $request->routeIs('filament.*') || $request->is('admin*');
        $isPublicSitemap = $this->seo->isProductionHost($request) && $response->isSuccessful() && $request->routeIs('seo.sitemap', 'seo.sitemap.group');
        $isPublicFeed = $isPublicSitemap || ($this->seo->isProductionHost($request) && $response->isSuccessful() && $request->routeIs('seo.rss'));
        if (! $isPublicSitemap && (! $this->seo->isIndexable($request) || ! $response->isSuccessful()
            || ! $isHtml)) {
            if (! $response->headers->has('X-Robots-Tag')) {
                $response->headers->set('X-Robots-Tag', 'noindex, follow');
            }
        }

        if ($request->user() || $isHtml || $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'orders.*', 'wallet.*', 'profile.*', 'converter.recent', 'converter.convert', 'shortlink.*', 'filament.*', 'referrals.index', 'referrals.bind', 'growth.*', 'promos.*', 'vip.quote', 'vip.purchase-wallet', 'vip.create-vietqr')) {
            $response->headers->set('Cache-Control', $isHtml ? 'private, no-store, no-transform' : 'private, no-store');
        } elseif ($isPublicFeed) {
            $response->headers->set('Cache-Control', 'public, max-age=300');
        }

        $sensitive = $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'profile.*', 'wallet.*', 'orders.*', 'converter.recent', 'shortlink.*', 'privacy.*', 'seo.privacy-center', 'referrals.index', 'referrals.bind', 'growth.*', 'promos.*', 'vip.quote', 'vip.purchase-wallet', 'vip.create-vietqr');
        if (! $response->headers->has('Referrer-Policy') || $sensitive) {
            $response->headers->set('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        }
        $response->headers->remove('X-Powered-By');
        if (function_exists('header_remove') && ! headers_sent()) {
            @header_remove('X-Powered-By');
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Cross-Origin-Opener-Policy', $this->crossOriginOpenerPolicy($request));
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($isHtml && ! $response->headers->has('Content-Security-Policy')) {
            // Filament/Livewire rely on inline style attributes/tags; keep style-src 'unsafe-inline'
            // on admin while enforcing a nonce-based script-src via Livewire's CSP-safe build.
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($nonce, $isAdminPanel));
        }

        if ($this->seo->isProductionHost($request) && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        if ($isHtml && ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse) {
            $content = $response->getContent();
            if (is_string($content) && $content !== '') {
                $sanitized = HtmlSecuritySanitizer::sanitize($content, $nonce, $isAdminPanel);
                if ($sanitized !== $content) {
                    $response->setContent($sanitized);
                }
            }
        }

        if (
            ! $request->user()
            && $request->isMethod('GET')
            && ($isHtml || $isPublicFeed)
            && ! $isAdminPanel
            && $response->isSuccessful()
            && ! $response->headers->has('Content-Encoding')
            && ! $response instanceof StreamedResponse
            && ! $response instanceof BinaryFileResponse
            && str_contains(strtolower((string) $request->header('Accept-Encoding', '')), 'gzip')
            && function_exists('gzencode')
            && ! filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOL)
        ) {
            $content = $response->getContent();
            if (is_string($content) && strlen($content) >= 1024) {
                $encoded = gzencode($content, 6);
                if ($encoded !== false && strlen($encoded) < strlen($content)) {
                    $response->setContent($encoded);
                    $response->headers->set('Content-Encoding', 'gzip');
                    $response->headers->set('Content-Length', (string) strlen($encoded));
                    $response->setVary('Accept-Encoding', false);
                }
            }
        }

        return $response;
    }

    private function isBlockedPublicPath(Request $request): bool
    {
        $path = '/'.ltrim(rawurldecode($request->getPathInfo()), '/');

        if (preg_match('#^/build/(?:[^/]+\.json|hot)/?$#i', $path) === 1) {
            return true;
        }

        foreach (explode('/', trim($path, '/')) as $index => $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }

            if (str_starts_with($segment, '.')) {
                if ($index === 0 && $segment === '.well-known') {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    private function crossOriginOpenerPolicy(Request $request): string
    {
        if (! $request->routeIs('login', 'register')) {
            return 'same-origin';
        }

        try {
            $settings = AppSetting::current();
            if ($settings->isTelegramWidgetEnabled() && filled($settings->effectiveTelegramBotUsername())) {
                return 'same-origin-allow-popups';
            }
        } catch (Throwable) {
            // Fall back to the strictest policy when settings are unavailable.
        }

        return 'same-origin';
    }

    private function contentSecurityPolicy(string $nonce, bool $isAdminPanel): string
    {
        $imageSources = implode(' ', self::FRONT_IMAGE_SOURCES);

        if ($isAdminPanel) {
            return implode('; ', [
                "default-src 'self'",
                // Livewire/Alpine runtime compiles expressions with Function(); Filament also
                // uses x-html and bare globals (e.g. JSON), so CSP-safe Alpine is not compatible.
                "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
                "style-src 'self' 'unsafe-inline'",
                "img-src {$imageSources}",
                "font-src 'self' data:",
                "connect-src 'self'",
                "frame-src 'self'",
                "media-src 'self' blob:",
                "form-action 'self'",
                "object-src 'none'",
                "base-uri 'self'",
                "frame-ancestors 'self'",
            ]);
        }

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' https://www.googletagmanager.com https://telegram.org https://oauth.telegram.org",
            "style-src 'self' 'nonce-{$nonce}'",
            "img-src {$imageSources}",
            "font-src 'self' data:",
            "connect-src 'self' https://www.google-analytics.com https://region1.google-analytics.com https://oauth.telegram.org",
            'frame-src https://oauth.telegram.org',
            "form-action 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}

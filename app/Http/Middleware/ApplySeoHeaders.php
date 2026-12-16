<?php

namespace App\Http\Middleware;

use App\Services\SeoManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplySeoHeaders
{
    public function __construct(private SeoManager $seo) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $isHtml = str_contains((string) $response->headers->get('Content-Type'), 'text/html');
        $isPublicFeed = $this->seo->isProductionHost($request) && $response->isSuccessful() && $request->routeIs('seo.sitemap', 'seo.sitemap.group', 'seo.rss');
        if (! $isPublicFeed && (! $this->seo->isIndexable($request) || ! $response->isSuccessful()
            || ! $isHtml)) {
            if (! $response->headers->has('X-Robots-Tag')) {
                $response->headers->set('X-Robots-Tag', 'noindex, follow');
            }
        }

        if ($request->user() || $isHtml || $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'account.recovery.*', 'verification.*', 'orders.*', 'wallet.*', 'profile.*', 'converter.recent', 'converter.convert', 'filament.*')) {
            $response->headers->set('Cache-Control', $isHtml ? 'private, no-store, no-transform' : 'private, no-store');
        } elseif ($isPublicFeed) {
            $response->headers->set('Cache-Control', 'public, max-age=300');
        }

        $sensitive = $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'account.recovery.*', 'verification.*', 'profile.*', 'wallet.*', 'orders.*', 'shopping.*', 'converter.recent', 'privacy.*', 'seo.privacy-center')
            || $request->is('shopping', 'shopping/*');
        if (! $response->headers->has('Referrer-Policy') || $sensitive) {
            $response->headers->set('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->routeIs('telegram.mini-app', 'api.telegram.mini-app.*') || $request->is('api/telegram/mini-app/*', 'profile/activity/data/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($request->routeIs('telegram.mini-app') && $isHtml) {
            // Telegram Web embeds Mini Apps in a cross-origin iframe. Scope the
            // exception to this page; the normal web/admin UI remains protected.
            $response->headers->remove('X-Frame-Options');
            $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' https://telegram.org; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self' https://web.telegram.org https://webk.telegram.org https://webz.telegram.org");
        }
        $isAdminPanel = $request->routeIs('filament.*') || $request->is('admin*');
        if ($isHtml && ! $response->headers->has('Content-Security-Policy')) {
            // Filament/Livewire/Alpine rely on inline scripts; keep the minimal
            // enforcing policy there. Public/app pages get the full policy.
            $response->headers->set('Content-Security-Policy', $isAdminPanel
                ? "base-uri 'self'; object-src 'none'; frame-ancestors 'self'"
                : implode('; ', [
                    "default-src 'self'",
                    "script-src 'self' https://www.googletagmanager.com https://telegram.org https://oauth.telegram.org",
                    "style-src 'self' 'unsafe-inline'",
                    "img-src 'self' data: https:",
                    "font-src 'self' data:",
                    "connect-src 'self' https://www.google-analytics.com https://region1.google-analytics.com https://oauth.telegram.org",
                    'frame-src https://oauth.telegram.org',
                    "form-action 'self'",
                    "object-src 'none'",
                    "base-uri 'self'",
                    "frame-ancestors 'self'",
                ]));
        }
        if ($this->seo->isProductionHost($request) && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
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
}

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
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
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

<?php

namespace App\Http\Middleware;

use App\Services\SeoManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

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

        if ($request->user() || $isHtml || $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'orders.*', 'wallet.*', 'profile.*', 'converter.recent', 'converter.convert', 'filament.*')) {
            $response->headers->set('Cache-Control', $isHtml ? 'private, no-store, no-transform' : 'private, no-store');
        }

        $sensitive = $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'profile.*', 'wallet.*', 'orders.*', 'converter.recent', 'privacy.*', 'seo.privacy-center');
        if (! $response->headers->has('Referrer-Policy') || $sensitive) {
            $response->headers->set('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($isHtml && ! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "base-uri 'self'; object-src 'none'; frame-ancestors 'self'");
        }
        if ($this->seo->isProductionHost($request) && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');

            if ($isHtml) {
                $response->headers->set('Content-Security-Policy-Report-Only', implode('; ', [
                    "default-src 'self'",
                    "script-src 'self' https://www.googletagmanager.com https://telegram.org https://oauth.telegram.org",
                    "style-src 'self' 'unsafe-inline'",
                    "img-src 'self' data: https:",
                    "font-src 'self' data:",
                    "connect-src 'self' https://www.google-analytics.com https://region1.google-analytics.com",
                    'frame-src https://oauth.telegram.org',
                    "form-action 'self'",
                    "object-src 'none'",
                ]));
            }
        }

        return $response;
    }
}

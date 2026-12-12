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

        $isPublicFeed = $this->seo->isProductionHost($request) && $response->isSuccessful() && $request->routeIs('seo.sitemap', 'seo.sitemap.group', 'seo.rss');
        if (! $isPublicFeed && (! $this->seo->isIndexable($request) || ! $response->isSuccessful()
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html'))) {
            if (! $response->headers->has('X-Robots-Tag')) {
                $response->headers->set('X-Robots-Tag', 'noindex, follow');
            }
        }

        if ($request->user() || str_contains((string) $response->headers->get('Content-Type'), 'text/html') || $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'orders.*', 'wallet.*', 'profile.*', 'converter.recent', 'converter.convert', 'filament.*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        $sensitive = $request->routeIs('login*', 'register*', 'auth.*', 'password.*', 'verification.*', 'profile.*', 'wallet.*', 'orders.*', 'converter.recent', 'privacy.*', 'seo.privacy-center');
        if (! $response->headers->has('Referrer-Policy') || $sensitive) {
            $response->headers->set('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        if (str_contains((string) $response->headers->get('Content-Type'), 'text/html') && ! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "base-uri 'self'; object-src 'none'; frame-ancestors 'self'");
        }
        if ($this->seo->isProductionHost($request) && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}

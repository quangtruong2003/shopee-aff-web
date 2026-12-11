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

        if ($request->user() || str_contains((string) $response->headers->get('Content-Type'), 'text/html') || $request->routeIs('login*', 'register*', 'auth.*', 'orders.*', 'wallet.*', 'profile.*', 'converter.recent', 'filament.*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}

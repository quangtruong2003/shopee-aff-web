<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\SeoRedirect;
use App\Services\SeoManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use XMLWriter;

class SeoController extends Controller
{
    public function legacyDeals(Request $request): RedirectResponse
    {
        return redirect()->route('deals.index', $request->query(), 301);
    }

    public function legacyVouchers(Request $request): RedirectResponse
    {
        return redirect()->route('vouchers.index', $request->query(), 301);
    }

    public function redirectMissing(Request $request): ?RedirectResponse
    {
        if ($request->route() !== null || $request->expectsJson() || ! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return null;
        }
        $path = '/'.$request->path();
        if (! preg_match('~^/[a-z0-9-]+(?:/[a-z0-9-]+)*$~D', $path) || preg_match('~^/(?:admin|api|auth|wallet|profile|orders|livewire)(?:/|$)~', $path)) {
            return null;
        }
        $record = SeoRedirect::query()->where('source_path', $path)->first();
        $target = $record ? config('seo.pages')[$record->target_route] ?? null : null;
        if (! isset($target['title']) || $target['path'] === $path) {
            return null;
        }

        return redirect()->route($record->target_route, [], 301);
    }

    public function indexNowKey(Request $request, SeoManager $seo): Response
    {
        $key = $seo->indexNowKey();
        abort_unless($seo->isProductionHost($request) && $key, 404);

        return response($key, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function robots(SeoManager $seo): Response
    {
        $lines = [
            'User-agent: *',
            'Disallow: /admin',
            'Disallow: /api/',
            'Disallow: /auth/',
            'Disallow: /deals/go',
            'Disallow: /go/',
            'Disallow: /product-history/',
            'Disallow: /recent-links',
            'Disallow: /analytics/',
            'Disallow: /orders',
            'Disallow: /wallet',
            'Disallow: /profile',
            'Disallow: /quyen-rieng-tu/',
            'Disallow: /phap-ly/',
            'Disallow: /san-deal-shopee?*',
            'Disallow: /ma-giam-gia-shopee?*',
            'Disallow: /ma-giam-gia-shopee/*?*',
            '',
            'Sitemap: '.$seo->origin().'/sitemap.xml',
            '',
        ];

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function rss(Request $request, SeoManager $seo): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $settings = AppSetting::current();
        $articles = Article::query()->publiclyVisible()->with('category')->latest('published_at')->limit($settings->effectiveSeoRssLimit())->get();
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
        $xml->startElement('channel');
        $xml->writeElement('title', $settings->effectiveSeoRssTitle());
        $xml->writeElement('link', $seo->origin().'/huong-dan');
        $xml->writeElement('description', $settings->effectiveSeoRssDescription());
        $xml->writeElement('language', 'vi');
        $xml->startElement('atom:link');
        $xml->writeAttribute('href', $seo->origin().'/rss.xml');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('type', 'application/rss+xml');
        $xml->endElement();
        $latestTimestamp = $articles->max(fn (Article $article): int => max($article->updated_at->timestamp, $article->published_at->timestamp));
        if (is_int($latestTimestamp)) {
            $xml->writeElement('lastBuildDate', now()->setTimestamp($latestTimestamp)->toRssString());
        }
        foreach ($articles as $article) {
            $url = $seo->origin().'/huong-dan/'.rawurlencode($article->slug);
            $xml->startElement('item');
            $xml->writeElement('title', $article->title);
            $xml->writeElement('link', $url);
            $xml->writeElement('guid', $url);
            $xml->writeElement('description', $article->summary);
            if ($article->category) {
                $xml->writeElement('category', $article->category->name);
            }
            $xml->writeElement('pubDate', $article->published_at->toRssString());
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, [
            'Content-Type' => 'application/rss+xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function sitemap(Request $request, SeoManager $seo): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $xml = $this->xml('sitemapindex');
        foreach ($seo->sitemapGroups() as $group => $entries) {
            $xml->startElement('sitemap');
            $xml->writeElement('loc', $seo->origin().'/sitemap-'.$group.'.xml');
            $lastmod = $this->latestLastmod($entries);
            if ($lastmod !== null) {
                $xml->writeElement('lastmod', $lastmod);
            }
            $xml->endElement();
        }

        return $this->finishXml($xml);
    }

    public function sitemapGroup(Request $request, SeoManager $seo, string $group): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $entries = $seo->sitemapGroupEntries($group);
        abort_if($entries === [], 404);
        $xml = $this->xml('urlset');
        foreach ($entries as $entry) {
            $xml->startElement('url');
            $xml->writeElement('loc', $entry['url']);
            if ($entry['lastmod']) {
                $xml->writeElement('lastmod', $entry['lastmod']);
            }
            $xml->endElement();
        }

        return $this->finishXml($xml);
    }

    /**
     * @param  list<array{url:string,lastmod:?string}>  $entries
     */
    private function latestLastmod(array $entries): ?string
    {
        $timestamps = [];
        foreach ($entries as $entry) {
            if (! is_string($entry['lastmod'] ?? null) || $entry['lastmod'] === '') {
                continue;
            }
            $parsed = strtotime($entry['lastmod']);
            if ($parsed !== false) {
                $timestamps[$parsed] = $entry['lastmod'];
            }
        }
        if ($timestamps === []) {
            return null;
        }
        krsort($timestamps);

        return reset($timestamps);
    }

    private function xml(string $root): XMLWriter
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement($root);
        $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        return $xml;
    }

    private function finishXml(XMLWriter $xml): Response
    {
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}

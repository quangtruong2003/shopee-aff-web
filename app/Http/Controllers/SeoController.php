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

    public function rss(Request $request, SeoManager $seo): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $settings = AppSetting::current();
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->startElement('channel');
        $xml->writeElement('title', $settings->effectiveSeoRssTitle());
        $xml->writeElement('link', $seo->origin().'/huong-dan');
        $xml->writeElement('description', $settings->effectiveSeoRssDescription());
        $xml->writeElement('language', 'vi');
        foreach (Article::query()->publiclyVisible()->latest('published_at')->limit($settings->effectiveSeoRssLimit())->get() as $article) {
            $url = $seo->origin().'/huong-dan/'.rawurlencode($article->slug);
            $xml->startElement('item');
            $xml->writeElement('title', $article->title);
            $xml->writeElement('link', $url);
            $xml->writeElement('guid', $url);
            $xml->writeElement('description', $article->summary);
            $xml->writeElement('pubDate', $article->published_at->toRssString());
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    public function sitemap(Request $request, SeoManager $seo): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $xml = $this->xml('sitemapindex');
        foreach (array_keys($seo->sitemapGroups()) as $group) {
            $xml->startElement('sitemap');
            $xml->writeElement('loc', $seo->origin().'/sitemap-'.$group.'.xml');
            $xml->endElement();
        }

        return $this->finishXml($xml);
    }

    public function sitemapGroup(Request $request, SeoManager $seo, string $group): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $entries = $seo->sitemapGroups()[$group] ?? [];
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

        return response($xml->outputMemory(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}

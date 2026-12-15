<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class SeoHealthMonitor
{
    public const CACHE_KEY = 'seo.health.v1';

    public const CORE_PATHS = ['/', '/check-gia-shopee', '/check-hoan-tien-shopee', '/lich-su-gia-shopee', '/ma-giam-gia-shopee', '/san-deal-shopee', '/huong-dan'];

    public function __construct(private SeoManager $seo) {}

    public function report(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    public function audit(): array
    {
        $origin = $this->seo->origin();
        $groups = $this->seo->sitemapGroups();
        $expected = array_column($groups['pages'] ?? [], 'url');
        $checks = [];
        $robots = $this->fetch($origin.'/robots.txt');
        $checks[] = $this->check($origin.'/robots.txt', $robots, $robots['status'] === 200 && preg_match('~^Sitemap:\\s*'.preg_quote($origin.'/sitemap.xml', '~').'\\s*$~mi', $robots['body']) ? [] : ['robots_sitemap_missing']);
        $index = $this->fetch($origin.'/sitemap.xml');
        $locations = $this->xmlLocations($index['body'], 'sitemapindex');
        $expectedGroups = array_map(fn (string $group): string => $origin.'/sitemap-'.$group.'.xml', array_keys($groups));
        $issues = $locations === null ? ['invalid_sitemap_xml'] : [];
        if ($locations !== null && array_diff($expectedGroups, $locations)) {
            $issues[] = 'sitemap_group_missing';
        }
        if ($locations !== null && array_diff($locations, $expectedGroups)) {
            $issues[] = 'sitemap_group_unexpected';
        }
        $checks[] = $this->check($origin.'/sitemap.xml', $index, $issues);

        foreach ($groups as $group => $entries) {
            $url = $origin.'/sitemap-'.$group.'.xml';
            $response = $this->fetch($url);
            $actual = $this->xmlLocations($response['body'], 'urlset');
            $wanted = array_column($entries, 'url');
            $issues = $actual === null ? ['invalid_sitemap_xml'] : [];
            if ($actual !== null && (array_diff($wanted, $actual) || array_diff($actual, $wanted))) {
                $issues[] = 'sitemap_content_mismatch';
            }
            if ($actual !== null && count($actual) !== count(array_unique($actual))) {
                $issues[] = 'duplicate_sitemap_url';
            }
            $checks[] = $this->check($url, $response, $issues);
        }

        $targets = array_values(array_intersect(array_map(fn (string $path): string => $origin.$path, self::CORE_PATHS), $expected));
        $dynamic = array_merge(array_column($groups['products'] ?? [], 'url'), array_column($groups['articles'] ?? [], 'url'), array_column($groups['vouchers'] ?? [], 'url'), array_column($groups['categories'] ?? [], 'url'));
        if ($dynamic !== []) {
            $offset = (int) Cache::get('seo.health.offset', 0) % count($dynamic);
            $targets = array_merge($targets, array_slice(array_merge(array_slice($dynamic, $offset), array_slice($dynamic, 0, $offset)), 0, min(5, count($dynamic))));
            Cache::put('seo.health.offset', $offset + 5, now()->addDays(30));
        }

        $titles = [];
        foreach (array_unique($targets) as $url) {
            $response = $this->fetch($url);
            $issues = [];
            if ($response['status'] === 200) {
                $meta = $this->htmlMetadata($response['body']);
                if ($meta['canonical'] !== $url) {
                    $issues[] = 'canonical_mismatch';
                }
                if (preg_match('/\\bnoindex\\b|\\bnone\\b/i', $meta['robots'].' '.$response['robots'])) {
                    $issues[] = 'unexpected_noindex';
                }
                if ($meta['title'] === '' || $meta['description'] === '') {
                    $issues[] = 'missing_metadata';
                }
                if ($meta['h1'] !== 1) {
                    $issues[] = 'h1_count';
                }
                if ($meta['title'] !== '') {
                    $key = mb_strtolower($meta['title']);
                    if (isset($titles[$key])) {
                        $issues[] = 'duplicate_title_in_sample';
                    }
                    $titles[$key] = true;
                }
            }
            $checks[] = $this->check($url, $response, $issues);
        }

        $report = ['checked_at' => now()->toIso8601String(), 'checks' => $checks, 'issues' => count(array_filter($checks, fn (array $row): bool => $row['issues'] !== []))];
        Cache::put(self::CACHE_KEY, $report, now()->addDays(14));

        return $report;
    }

    private function fetch(string $url): array
    {
        $start = hrtime(true);
        $result = ['status' => null, 'body' => '', 'robots' => '', 'ms' => 0];
        // Audit only the configured HTTPS origin. Never follow a remote redirect or a user-supplied URL.
        if (! str_starts_with($url, $this->seo->origin().'/') || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return $result;
        }
        try {
            $response = Http::withUserAgent('HoanTienShopee-SEO-Audit/1.0')->withoutRedirecting()->connectTimeout(3)->timeout(6)->withOptions(['stream' => true, 'read_timeout' => 3])->get($url);
            $result['status'] = $response->status();
            $result['robots'] = $response->header('X-Robots-Tag') ?? '';
            $stream = $response->toPsrResponse()->getBody();
            try {
                while (! $stream->eof() && strlen($result['body']) <= 8 * 1024 * 1024 && (hrtime(true) - $start) < 6000000000) {
                    $chunk = $stream->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    $result['body'] .= $chunk;
                }
                // Do not parse a partial oversized response as a successful audit.
                if (strlen($result['body']) > 8 * 1024 * 1024 || ! $stream->eof()) {
                    $result['body'] = '';
                }
            } finally {
                $stream->close();
            }
        } catch (Throwable) {
            $result['status'] = null;
        }
        $result['ms'] = (int) round((hrtime(true) - $start) / 1000000);

        return $result;
    }

    private function check(string $url, array $response, array $issues): array
    {
        if ($response['status'] !== 200) {
            array_unshift($issues, $response['status'] === null ? 'connection_failed' : 'http_status');
        } elseif ($response['body'] === '') {
            $issues[] = 'empty_or_oversized_body';
        }

        return ['url' => $url, 'status' => $response['status'], 'ms' => $response['ms'], 'issues' => array_values(array_unique($issues))];
    }

    private function xmlLocations(string $body, string $root): ?array
    {
        if ($body === '' || stripos($body, '<!DOCTYPE') !== false) {
            return null;
        }
        $document = new DOMDocument;
        if (! @$document->loadXML($body, LIBXML_NONET) || $document->documentElement?->localName !== $root) {
            return null;
        }
        $xpath = new DOMXPath($document);
        $locations = [];
        foreach ($xpath->query('/*[local-name()="'.$root.'"]/*/*[local-name()="loc"]') as $node) {
            $locations[] = trim($node->textContent);
        }

        return $locations;
    }

    private function htmlMetadata(string $body): array
    {
        $document = new DOMDocument;
        if ($body !== '') {
            @$document->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        }
        $xpath = new DOMXPath($document);

        return [
            'canonical' => trim($xpath->evaluate('string(//head/link[@rel="canonical"]/@href)')),
            'robots' => trim($xpath->evaluate('string(//head/meta[@name="robots"]/@content)')).' '.trim($xpath->evaluate('string(//head/meta[@name="googlebot"]/@content)')),
            'title' => trim($xpath->evaluate('string(//head/title)')),
            'description' => trim($xpath->evaluate('string(//head/meta[@name="description"]/@content)')),
            'h1' => (int) $xpath->evaluate('count(//body//h1[not(ancestor::template)])'),
        ];
    }
}

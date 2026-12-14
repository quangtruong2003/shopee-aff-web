<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShopeeBrowserShortlinkClient
{
    public function enabled(): bool
    {
        return (bool) config('shopee.browser_shortlink.enabled');
    }

    public function create(string $productUrl, string $affiliateId, array $subIds): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $url = (string) config('shopee.browser_shortlink.url');
        $token = (string) config('shopee.browser_shortlink.token');
        $parts = parse_url($url);
        $local = is_array($parts) && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost'], true);
        if (! is_array($parts) || (! $local && ($parts['scheme'] ?? '') !== 'https')
            || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || strlen($token) < 32 || ! preg_match('~^https://shopee\.vn/product/[0-9]+/[0-9]+$~D', $productUrl)
            || ! preg_match('/^[0-9]{5,20}$/D', $affiliateId) || count($subIds) > 5) {
            return $this->failure('invalid_configuration_or_input');
        }

        $slots = array_pad(array_map(fn ($slot) => trim((string) $slot), array_values($subIds)), 5, '');
        foreach ($slots as $slot) {
            if (! preg_match('/^[A-Za-z0-9_]{0,50}$/D', $slot)) {
                return $this->failure('invalid_tracking_slot');
            }
        }

        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(2)->timeout(25)->post(rtrim($url, '/').'/v1/short-links', [
                    'product_url' => $productUrl,
                    'affiliate_id' => $affiliateId,
                    'sub_ids' => $slots,
                ]);

            if (! $response->successful()) {
                return $this->failure('worker_http_'.$response->status());
            }

            $data = $response->json();
            if (! is_array($data) || ($data['ok'] ?? false) !== true
                || ($data['affiliate_id'] ?? null) !== $affiliateId
                || ($data['product_url'] ?? null) !== $productUrl
                || ($data['sub_ids'] ?? null) !== $slots
                || ! is_string($data['short_link'] ?? null)
                || ! preg_match('~^https://(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)/[A-Za-z0-9]+$~D', $data['short_link'])) {
                return $this->failure('unverified_worker_response');
            }

            // Do not accept a link to a different product, even from the authenticated worker.
            $resolved = app(ShopeeAffiliateService::class)->resolveUrl($data['short_link']);
            if (($resolved['clean_landing_url'] ?? null) !== $productUrl) {
                return $this->failure('destination_mismatch');
            }

            return $data['short_link'];
        } catch (Throwable) {
            return $this->failure('worker_or_resolution_failed');
        }
    }

    private function failure(string $reason): ?string
    {
        // Never log bearer tokens, cookies, tracking codes or full URLs.
        Log::warning('Shopee browser short-link unavailable', ['reason' => $reason]);

        return null;
    }
}

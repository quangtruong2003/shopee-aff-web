<?php

namespace App\Services;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShopeeBrowserShortlinkClient
{
    public const ACTIVE_KEY = 'shopee.browser.worker.active_account';

    public const VERIFIED_KEY = 'shopee.browser.worker.verified_account';

    public function enabled(): bool
    {
        if (! $this->configured()) {
            return false;
        }
        if ($this->storedToken() === '' && ! config('shopee.browser_shortlink.activation_required')) {
            return true;
        }

        $account = AffiliateAccount::active();

        return $account !== null && Cache::get(self::ACTIVE_KEY) === (string) $account->affiliate_id;
    }

    public function health(): string
    {
        if (! $this->configured()) {
            return 'not_configured';
        }
        [$url, $token] = $this->connection();
        if ($url !== 'http://127.0.0.1:8766' || strlen($token) < 32) {
            return 'not_configured';
        }
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(2)->get($url.'/health');
            if ($response->successful() && $response->json('ok') === true && $response->json('busy') === false) {
                return 'ready';
            }

            return 'not_ready';
        } catch (Throwable) {
            return 'offline';
        }
    }

    public function create(string $productUrl, string $affiliateId, array $subIds, bool $diagnostic = false): ?string
    {
        if (! $this->enabled() && ! ($diagnostic && $this->configured())) {
            return null;
        }

        [$url, $token] = $this->connection();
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

    public function configured(): bool
    {
        return $this->storedToken() !== '' || (bool) config('shopee.browser_shortlink.enabled');
    }

    private function storedToken(): string
    {
        return AppSetting::current()->effectiveShopeeBrowserWorkerToken();
    }

    private function connection(): array
    {
        $token = $this->storedToken();
        if ($token !== '') {
            return ['http://127.0.0.1:8766', $token];
        }

        return [(string) config('shopee.browser_shortlink.url'), (string) config('shopee.browser_shortlink.token')];
    }

    private function failure(string $reason): ?string
    {
        // Never log bearer tokens, cookies, tracking codes or full URLs.
        Log::warning('Shopee browser short-link unavailable', ['reason' => $reason]);

        return null;
    }
}

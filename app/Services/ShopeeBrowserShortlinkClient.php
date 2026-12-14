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

    public const DIAGNOSTIC_KEY = 'shopee.browser.worker.connection_diagnostic';

    public function provider(): string
    {
        return AppSetting::current()->shopee_browser_worker_location === 'lg' ? 'lg' : 'windows';
    }

    public function lgAvailable(): bool
    {
        return $this->lgToken() !== '';
    }

    public function connectLg(string $affiliateId): bool
    {
        if (! $this->lgAvailable() || ! preg_match('/^[0-9]{5,20}$/D', $affiliateId)) {
            return false;
        }
        try {
            $response = Http::acceptJson()->withToken($this->lgToken())->withoutRedirecting()
                ->connectTimeout(1)->timeout(3)->post('http://127.0.0.1:8767/v1/connect', ['affiliate_id' => $affiliateId]);

            return $response->successful() && $response->json('ok') === true;
        } catch (Throwable) {
            return false;
        }
    }

    public function enabled(): bool
    {
        if (! $this->configured()) {
            return false;
        }
        if ($this->provider() === 'windows' && $this->storedToken() === '' && ! config('shopee.browser_shortlink.activation_required')) {
            return true;
        }

        $account = AffiliateAccount::active();

        return $account !== null && Cache::get(self::ACTIVE_KEY) === (string) $account->affiliate_id;
    }

    public function health(?string $provider = null): string
    {
        $provider ??= $this->provider();
        if (! $this->configured($provider)) {
            return 'not_configured';
        }
        [$url, $token] = $this->connection($provider);
        if ($url !== ($provider === 'lg' ? 'http://127.0.0.1:8767' : 'http://127.0.0.1:8766') || strlen($token) < 32) {
            return 'not_configured';
        }
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(2)->get($url.'/health');
            $status = $response->json('status');
            if (in_array($status, ['login_required', 'account_mismatch', 'unsupported_form', 'operator_required', 'connecting', 'busy', 'display_required', 'idle'], true)) {
                return $status;
            }
            if ($response->successful() && $response->json('ok') === true && $response->json('busy') === false) {
                $account = AffiliateAccount::active();

                return $account && $response->json('affiliate_id') === (string) $account->affiliate_id && ($provider !== 'lg' || $response->json('location') === 'lg') ? 'ready' : 'account_mismatch';
            }

            return 'not_ready';
        } catch (Throwable) {
            return 'offline';
        }
    }

    public function create(string $productUrl, string $affiliateId, array $subIds, bool $diagnostic = false, ?string $provider = null): ?string
    {
        $provider ??= $this->provider();
        if ((! $diagnostic && ($provider !== $this->provider() || ! $this->enabled())) || ($diagnostic && ! $this->configured($provider))) {
            return null;
        }

        [$url, $token] = $this->connection($provider);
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

            // Independently inspect the official desktop redirect. An echoed request is
            // not proof of affiliate ownership or exact positional tracking.
            if (! $this->verifyRedirect($data['short_link'], $productUrl, $affiliateId, $slots)) {
                return $this->failure('unverified_redirect');
            }

            return $data['short_link'];
        } catch (Throwable) {
            return $this->failure('worker_or_resolution_failed');
        }
    }

    private function verifyRedirect(string $short, string $product, string $affiliateId, array $slots): bool
    {
        $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(5)->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
        ])->get($short);
        $location = $response->header('Location');
        if ($response->status() < 300 || $response->status() >= 400 || ! is_string($location) || $location === '') {
            return false;
        }
        $parts = parse_url($location);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ! in_array($parts['host'] ?? '', ['shopee.vn', 'www.shopee.vn', 'm.shopee.vn'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $tracking = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            [$key, $val] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            if (in_array($key, ['utm_source', 'utm_content'], true)) {
                if (array_key_exists($key, $tracking)) {
                    return false;
                }
                $tracking[$key] = urldecode($val);
            }
        }
        $service = app(ShopeeAffiliateService::class);
        $expected = [implode('-', $slots), $service->formatSubId($slots)];
        if (($tracking['utm_source'] ?? null) !== 'an_'.$affiliateId
            || ! in_array($tracking['utm_content'] ?? null, $expected, true)) {
            return false;
        }

        return ($service->parseCleanProductUrl($location)['clean_landing_url'] ?? null) === $product;
    }

    public function configured(?string $provider = null): bool
    {
        if (($provider ?? $this->provider()) === 'lg') {
            return $this->lgAvailable();
        }

        return $this->storedToken() !== '' || (bool) config('shopee.browser_shortlink.enabled');
    }

    private function storedToken(): string
    {
        return AppSetting::current()->effectiveShopeeBrowserWorkerToken();
    }

    public function localLgConsoleToken(): string
    {
        return $this->lgToken();
    }

    private function lgToken(): string
    {
        $path = (string) config('shopee.browser_shortlink.lg_token_path', storage_path('app/private/lg-browser-worker/token'));
        if (! is_file($path) || ! is_readable($path)) {
            return '';
        }
        $token = trim((string) @file_get_contents($path, false, null, 0, 128));

        return preg_match('/^[0-9a-f]{64}$/D', $token) ? $token : '';
    }

    private function connection(string $provider): array
    {
        if ($provider === 'lg') {
            return ['http://127.0.0.1:8767', $this->lgToken()];
        }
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

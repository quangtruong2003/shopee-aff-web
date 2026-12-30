<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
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

    public const OFFICIAL_SHORT_LINK_PATTERN = '~^https://(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)/[A-Za-z0-9]+$~D';

    private const PRODUCT_URL_PATTERN = '~^https://shopee\.vn/product/[0-9]+/[0-9]+$~D';

    private const AFFILIATE_ID_PATTERN = '/^[0-9]{5,20}$/D';

    private const SUB_SLOT_PATTERN = '/^[A-Za-z0-9_]{0,50}$/D';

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
            || strlen($token) < 32 || ! preg_match(self::PRODUCT_URL_PATTERN, $productUrl)
            || ! preg_match(self::AFFILIATE_ID_PATTERN, $affiliateId) || count($subIds) > 5) {
            return $this->failure('invalid_configuration_or_input');
        }

        $slots = array_pad(array_map(fn ($slot) => trim((string) $slot), array_values($subIds)), 5, '');
        foreach ($slots as $slot) {
            if (! preg_match(self::SUB_SLOT_PATTERN, $slot)) {
                return $this->failure('invalid_tracking_slot');
            }
        }

        $retryBudgetMs = max(0, (int) config('shopee.browser_shortlink.busy_retry_ms', 24000));
        $retryIntervalMs = max(0, (int) config('shopee.browser_shortlink.busy_retry_interval_ms', 400));
        $connectionRetryMs = max(0, (int) config('shopee.browser_shortlink.connection_retry_ms', 5000));
        $deadline = microtime(true) + ($retryBudgetMs / 1000);
        $connectionDeadline = min($deadline, microtime(true) + ($connectionRetryMs / 1000));

        while (true) {
            $remaining = $deadline - microtime(true);
            $timeout = $retryBudgetMs > 0 ? (int) max(1, min(25, ceil($remaining))) : 25;

            try {
                $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                    ->connectTimeout(min(2, $timeout))->timeout($timeout)->post(rtrim($url, '/').'/v1/short-links', [
                        'product_url' => $productUrl,
                        'affiliate_id' => $affiliateId,
                        'sub_ids' => $slots,
                    ]);
            } catch (Throwable) {
                if (microtime(true) < $connectionDeadline) {
                    usleep($retryIntervalMs * 1000);

                    continue;
                }

                return $this->failure('worker_or_resolution_failed');
            }

            if (! $response->successful()) {
                $workerStatus = (string) ($response->json('status') ?? $response->json('error') ?? '');
                $retryable = $response->status() === 429
                    || in_array($workerStatus, ['busy', 'connecting', 'verifying'], true);
                if ($retryable && microtime(true) < $deadline) {
                    usleep($retryIntervalMs * 1000);

                    continue;
                }

                return $this->failure('worker_http_'.$response->status());
            }

            break;
        }

        try {
            $data = $response->json();
            if (! is_array($data) || ($data['ok'] ?? false) !== true
                || ($data['affiliate_id'] ?? null) !== $affiliateId
                || ($data['product_url'] ?? null) !== $productUrl
                || ($data['sub_ids'] ?? null) !== $slots
                || ! is_string($data['short_link'] ?? null)
                || ! preg_match(self::OFFICIAL_SHORT_LINK_PATTERN, $data['short_link'])) {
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

    /**
     * Independently verifies an official Shopee VN short link by inspecting its 3xx desktop redirect
     * for destination product URL, affiliate ownership (`utm_source=an_<affiliate_id>`),
     * and exact 5-slot positional tracking (`utm_content`).
     *
     * @param  array<int, string|null>  $subIds
     * @return array{ok: bool, reason: ?string, message: ?string}
     */
    public function verifyOfficialShortLink(string $shortUrl, string $productUrl, string $affiliateId, array $subIds): array
    {
        $short = trim($shortUrl);
        $product = trim($productUrl);
        $affiliate = trim($affiliateId);

        if ($short === '' || ! preg_match(self::OFFICIAL_SHORT_LINK_PATTERN, $short)) {
            return $this->verificationFailure(
                'invalid_short_link_format',
                'Link rút gọn không đúng định dạng chính thức của Shopee VN (chỉ chấp nhận https://s.shopee.vn/..., https://vn.shp.ee/... hoặc https://shope.ee/...).',
            );
        }

        if (! preg_match(self::PRODUCT_URL_PATTERN, $product)) {
            return $this->verificationFailure(
                'invalid_product_url',
                'Link sản phẩm mục tiêu không đúng định dạng chuẩn Shopee VN (https://shopee.vn/product/shop_id/item_id).',
            );
        }

        if (! preg_match(self::AFFILIATE_ID_PATTERN, $affiliate)) {
            return $this->verificationFailure(
                'invalid_affiliate_id',
                'Affiliate ID đối chiếu không hợp lệ (chỉ gồm 5 đến 20 chữ số).',
            );
        }

        if (count($subIds) > 5) {
            return $this->verificationFailure(
                'invalid_tracking_slot',
                'Sub ID đối chiếu chỉ hỗ trợ tối đa 5 vị trí (sub1 đến sub5).',
            );
        }

        $slots = array_pad(
            array_map(static fn (mixed $slot): string => trim((string) ($slot ?? '')), array_values($subIds)),
            5,
            '',
        );

        foreach ($slots as $slot) {
            if (! preg_match(self::SUB_SLOT_PATTERN, $slot)) {
                return $this->verificationFailure(
                    'invalid_tracking_slot',
                    'Sub ID đối chiếu không hợp lệ (mỗi vị trí chỉ gồm chữ không dấu, số và dấu gạch dưới _, tối đa 50 ký tự).',
                );
            }
        }

        try {
            $curlOptions = [];
            if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
                $curlOptions[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            if (defined('CURLOPT_TCP_KEEPALIVE')) {
                $curlOptions[CURLOPT_TCP_KEEPALIVE] = 1;
            }

            $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(4)->withOptions([
                'curl' => $curlOptions,
            ])->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
            ])->get($short);
        } catch (Throwable) {
            return $this->verificationFailure(
                'redirect_request_failed',
                'Không thể kết nối tới Shopee để kiểm tra chuyển hướng của link rút gọn. Vui lòng thử lại.',
            );
        }

        $location = $response->header('Location');
        if ($response->status() < 300 || $response->status() >= 400 || ! is_string($location) || trim($location) === '') {
            return $this->verificationFailure(
                'redirect_not_3xx',
                'Link rút gọn không trả về chuyển hướng hợp lệ từ Shopee (không có mã 3xx hoặc thiếu header Location).',
            );
        }

        if (preg_match('/[\r\n\x00-\x1f]/', $location) === 1) {
            return $this->verificationFailure(
                'unsafe_redirect_host',
                'Đích chuyển hướng của link rút gọn không thuộc domain Shopee VN an toàn (chỉ chấp nhận https://shopee.vn).',
            );
        }

        $parts = parse_url($location);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $path = is_array($parts) ? strtolower((string) ($parts['path'] ?? '')) : '';
        $normalizedPath = rtrim($path, '/');
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! in_array($host, ['shopee.vn', 'www.shopee.vn', 'm.shopee.vn'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || $normalizedPath === '/an_redir'
            || str_starts_with($path, '/an_redir/')
            || $normalizedPath === '/universal-link') {
            return $this->verificationFailure(
                'unsafe_redirect_host',
                'Đích chuyển hướng của link rút gọn không thuộc domain Shopee VN an toàn (chỉ chấp nhận link sản phẩm trực tiếp trên https://shopee.vn).',
            );
        }

        $tracking = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $val] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            if (preg_match('/^(?:redir|url|origin_link)(?:\[|$)/i', $key) === 1) {
                return $this->verificationFailure(
                    'unsafe_redirect_host',
                    'Đích chuyển hướng của link rút gọn chứa tham số chuyển hướng lồng nhau không an toàn.',
                );
            }

            if (in_array($key, ['utm_source', 'utm_content'], true)) {
                if (array_key_exists($key, $tracking)) {
                    if ($key === 'utm_source') {
                        return $this->verificationFailure(
                            'affiliate_mismatch',
                            "Link rút gọn chứa tham số Affiliate ID trùng lặp không hợp lệ (yêu cầu {$affiliate}).",
                        );
                    }

                    return $this->verificationFailure(
                        'sub_id_mismatch',
                        'Link rút gọn chứa tham số Sub ID tracking trùng lặp không hợp lệ.',
                    );
                }

                $tracking[$key] = urldecode($val);
            }
        }

        if (($tracking['utm_source'] ?? null) !== 'an_'.$affiliate) {
            return $this->verificationFailure(
                'affiliate_mismatch',
                "Affiliate ID trong link rút gọn không khớp với tài khoản đang áp dụng ({$affiliate}).",
            );
        }

        $service = app(ShopeeAffiliateService::class);
        $formattedSubId = $service->formatSubId($slots);
        $expectedSubIds = [implode('-', $slots), $formattedSubId];
        $actualSubId = $tracking['utm_content'] ?? null;
        $subIdMatches = ($actualSubId === null && $formattedSubId === '')
            || in_array($actualSubId, $expectedSubIds, true);

        if (! $subIdMatches) {
            return $this->verificationFailure(
                'sub_id_mismatch',
                'Sub ID tracking trong link rút gọn không khớp chính xác theo 5 vị trí đã cấu hình. Vui lòng dán đúng đủ 5 ô Sub_id trên Shopee Affiliate Portal.',
            );
        }

        try {
            $parsedDestination = $service->parseCleanProductUrl($location);
        } catch (ShopeeLinkException) {
            $parsedDestination = null;
        }

        if (($parsedDestination['clean_landing_url'] ?? null) !== $product) {
            return $this->verificationFailure(
                'product_mismatch',
                'Đích sản phẩm của link rút gọn không khớp với sản phẩm mục tiêu.',
            );
        }

        return [
            'ok' => true,
            'reason' => null,
            'message' => null,
        ];
    }

    /**
     * @param  array<int, string|null>  $slots
     */
    private function verifyRedirect(string $short, string $product, string $affiliateId, array $slots): bool
    {
        return $this->verifyOfficialShortLink($short, $product, $affiliateId, $slots)['ok'];
    }

    /**
     * @return array{ok: bool, reason: string, message: string}
     */
    private function verificationFailure(string $reason, string $message): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'message' => $message,
        ];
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

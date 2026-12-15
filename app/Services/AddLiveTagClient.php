<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class AddLiveTagClient
{
    public const SOURCE_COOLDOWN_CACHE_KEY = 'addlivetag.source_cooldown_until';

    public const SHORTLINK_COOLDOWN_CACHE_KEY = 'addlivetag.shortlink_cooldown_until';

    public function dataBaseUrl(?AppSetting $settings = null): string
    {
        return ($settings ?? AppSetting::current())->effectiveAddLiveTagDataBaseUrl();
    }

    public function apiBaseUrl(?AppSetting $settings = null): string
    {
        return ($settings ?? AppSetting::current())->effectiveAddLiveTagApiBaseUrl();
    }

    public function isAllowedEndpoint(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > 2048 || ! filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '' || ! $this->isSafePublicHost($host)) {
            return false;
        }

        return in_array($host, $this->allowedHosts(), true);
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $hosts = ['data.addlivetag.com', 'addlivetag.com'];

        $configuredHosts = config('shopee.allowed_data_api_hosts', []);
        if (is_array($configuredHosts)) {
            foreach ($configuredHosts as $candidate) {
                if (! is_string($candidate)) {
                    continue;
                }
                $normalized = strtolower(rtrim(trim($candidate), '.'));
                if ($normalized !== '' && $this->isSafePublicHost($normalized)) {
                    $hosts[] = $normalized;
                }
            }
        }

        foreach (['shopee.data_api_url', 'shopee.addlivetag_data_base_url', 'shopee.addlivetag_api_base_url'] as $configKey) {
            $configuredUrl = config($configKey);
            if (! is_string($configuredUrl) || trim($configuredUrl) === '') {
                continue;
            }
            $parts = parse_url(trim($configuredUrl));
            if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                continue;
            }
            $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
            if ($host !== '' && $this->isSafePublicHost($host)) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    private function isSafePublicHost(string $host): bool
    {
        $bare = trim($host, '[]');
        if ($bare === '' || $bare === 'localhost' || str_ends_with($bare, '.localhost') || str_ends_with($bare, '.local') || str_ends_with($bare, '.internal')) {
            return false;
        }

        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return (bool) preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $bare);
    }

    /**
     * @template T of array<string, mixed>
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function rememberWithLock(string $cacheKey, callable $callback): array
    {
        try {
            /** @var T $result */
            $result = Cache::lock($cacheKey.':lock', 10)->block(3, static function () use ($cacheKey, $callback): array {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }

                return $callback();
            });

            return $result;
        } catch (LockTimeoutException) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                /** @var T $cached */
                return $cached;
            }

            return $callback();
        }
    }

    public function sourceCooldownRemainingSeconds(): int
    {
        $until = (int) Cache::get(self::SOURCE_COOLDOWN_CACHE_KEY, 0);

        return max(0, $until - time());
    }

    public function shortlinkCooldownRemainingSeconds(): int
    {
        $until = (int) Cache::get(self::SHORTLINK_COOLDOWN_CACHE_KEY, 0);

        return max(0, $until - time());
    }

    /**
     * Fetches rich single-product metadata from `product-data.php` (or custom configured Data API URL).
     *
     * @return array{
     *   ok: bool,
     *   data: ?array<string, mixed>,
     *   error: ?string,
     *   warning: ?string,
     *   http_status: ?int
     * }
     */
    public function getProductData(
        string $itemId,
        ?AppSetting $settings = null,
        bool $bypassCache = false,
        ?string $onlyApiKey = null,
    ): array {
        $settings ??= AppSetting::current();
        if ($onlyApiKey !== null) {
            $bypassCache = true;
            $onlyApiKey = trim($onlyApiKey);
        }

        if ($onlyApiKey === '' || ($onlyApiKey === null && ! $settings->isShopeeDataApiConfigured())) {
            return $this->errorResult('Hệ thống dữ liệu sản phẩm chưa được cấu hình.');
        }

        $cleanItemId = preg_replace('/\D+/', '', $itemId) ?? '';
        if ($cleanItemId === '') {
            return $this->errorResult('Mã sản phẩm (item_id) không hợp lệ.');
        }

        $endpoint = $settings->effectiveShopeeDataApiUrl();
        if (! $this->isAllowedEndpoint($endpoint)) {
            return $this->errorResult('URL dữ liệu sản phẩm không hợp lệ hoặc không được phép.');
        }

        $baseRate = $settings->effectiveShopeeDataApiBaseRate();
        $capVnd = $settings->effectiveShopeeDataApiCapVnd();
        $cacheKey = sprintf(
            'addlivetag.product.v2.%s.%s.%s.%s',
            md5($endpoint),
            $cleanItemId,
            $baseRate !== null ? (string) $baseRate : 'auto',
            $capVnd !== null ? (string) $capVnd : 'auto',
        );

        if (! $bypassCache) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $query = ['item_id' => $cleanItemId];
        if ($baseRate !== null) {
            $query['base_rate'] = $baseRate;
        }
        if ($capVnd !== null) {
            $query['cap'] = $capVnd;
        }

        $fetch = function () use ($onlyApiKey, $endpoint, $query, $settings, $bypassCache, $cleanItemId, $cacheKey): array {
            $raw = $onlyApiKey !== null
                ? $this->probeDataKey($endpoint, $query, $onlyApiKey)
                : $this->sendDataRequest($endpoint, ['query' => $query], $settings, timeout: 6);
            if (! $raw['ok']) {
                return $raw;
            }

            $json = $raw['json'];
            $node = $this->extractProductNode($json);
            $parsed = $this->parseProductInfoNode($node, is_string($json['warning'] ?? null) ? trim($json['warning']) : null);

            if ($parsed && (! empty($json['stale']) || ! empty($node['stale']))) {
                $parsed['stale'] = true;
            }

            if (! $bypassCache && $parsed && self::isStaleProduct($parsed) && $this->sourceCooldownRemainingSeconds() === 0) {
                $retry = $this->getProductData($cleanItemId, $settings, bypassCache: true);
                if ($retry['ok'] && ! self::isStaleProduct($retry['data'])) {
                    $parsed = $retry['data'];
                }
            }

            if ($parsed === null) {
                $notFound = [
                    'ok' => false,
                    'data' => null,
                    'error' => 'Không tìm thấy thông tin sản phẩm trong phản hồi từ dịch vụ dữ liệu.',
                    'warning' => null,
                    'http_status' => $raw['http_status'],
                ];
                if (! $bypassCache && $raw['http_status'] === 200) {
                    Cache::put($cacheKey, $notFound, 300);
                }

                return $notFound;
            }

            $result = [
                'ok' => true,
                'data' => $parsed,
                'error' => null,
                'warning' => $parsed['warning'],
                'http_status' => $raw['http_status'],
            ];

            if (! $bypassCache) {
                Cache::put($cacheKey, $result, self::productCacheSeconds($parsed));
            }

            return $result;
        };

        if ($bypassCache || $onlyApiKey !== null) {
            return $fetch();
        }

        return $this->rememberWithLock($cacheKey, $fetch);
    }

    public static function isStaleProduct(array $product): bool
    {
        $warning = $product['warning'] ?? null;

        return ($product['stale'] ?? false)
            || (is_string($warning) && strcasecmp(trim($warning), 'Using cached data - API fetch failed') === 0);
    }

    public static function productCacheSeconds(array $product): int
    {
        return self::isStaleProduct($product) ? 60 : AppSetting::current()->effectiveShopeeOpenApiCacheTtlSeconds();
    }

    /**
     * Batch product lookup (`product-data-batch.php`, up to 100 items per request).
     *
     * @param  array<int, string|int>  $itemIds
     * @param  array<string, mixed>  $options
     * @return array{
     *   ok: bool,
     *   requested: int,
     *   returned: int,
     *   summary: array<string, int>,
     *   limits: array<string, mixed>,
     *   products: array<int, array<string, mixed>>,
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    public function getProductDataBatch(
        array $itemIds,
        array $options = [],
        ?AppSetting $settings = null,
    ): array {
        $settings ??= AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            return [
                'ok' => false,
                'requested' => 0,
                'returned' => 0,
                'summary' => [],
                'limits' => [],
                'products' => [],
                'error' => 'Hệ thống dữ liệu sản phẩm chưa được cấu hình.',
                'http_status' => null,
            ];
        }

        $cleanedIds = [];
        foreach ($itemIds as $rawId) {
            $id = trim((string) $rawId);
            if ($id !== '') {
                $cleanedIds[] = $id;
            }
            if (count($cleanedIds) >= 100) {
                break;
            }
        }

        if ($cleanedIds === []) {
            return [
                'ok' => false,
                'requested' => 0,
                'returned' => 0,
                'summary' => [],
                'limits' => [],
                'products' => [],
                'error' => 'Vui lòng cung cấp ít nhất 1 mã sản phẩm hoặc URL hợp lệ.',
                'http_status' => null,
            ];
        }

        $allNumeric = collect($cleanedIds)->every(fn (string $v): bool => ctype_digit($v));
        $payload = $allNumeric
            ? ['item_ids' => array_map(static fn (string $id): int => (int) $id, $cleanedIds)]
            : ['items' => $cleanedIds];

        $baseRate = $options['base_rate'] ?? $settings->effectiveShopeeDataApiBaseRate();
        $capVnd = $options['cap'] ?? $settings->effectiveShopeeDataApiCapVnd();
        if ($baseRate !== null && (float) $baseRate > 0) {
            $payload['base_rate'] = (float) $baseRate;
        }
        if ($capVnd !== null && (int) $capVnd > 0) {
            $payload['cap'] = (int) $capVnd;
        }

        // Respect source cooldown automatically by switching to cache_only while cooling down.
        $forceCacheOnly = ! empty($options['cache_only']) || $this->sourceCooldownRemainingSeconds() > 0;
        if ($forceCacheOnly) {
            $payload['cache_only'] = 1;
        } elseif (isset($options['max_api']) && is_numeric($options['max_api'])) {
            $payload['max_api'] = max(0, min(50, (int) $options['max_api']));
        }

        if (! empty($options['clear_cache']) && ! $forceCacheOnly) {
            $payload['clear_cache'] = 1;
        }

        foreach (['affid', 'sub_id', 'sub1', 'sub2', 'sub3', 'sub4', 'sub5'] as $affKey) {
            if (isset($options[$affKey]) && trim((string) $options[$affKey]) !== '') {
                $payload[$affKey] = trim((string) $options[$affKey]);
            }
        }

        $endpoint = $this->dataBaseUrl().'/product-data/product-data-batch.php';
        $raw = $this->sendDataRequest($endpoint, ['json' => $payload], $settings, timeout: 15);
        if (! $raw['ok']) {
            return [
                'ok' => false,
                'requested' => count($cleanedIds),
                'returned' => 0,
                'summary' => [],
                'limits' => [],
                'products' => [],
                'error' => $raw['error'],
                'http_status' => $raw['http_status'],
            ];
        }

        $json = $raw['json'];
        $limits = is_array($json['limits'] ?? null) ? $json['limits'] : [];
        if (! empty($limits['sourceRateLimited']) && ! empty($limits['sourceCooldownSeconds'])) {
            $cooldown = max(10, min(600, (int) $limits['sourceCooldownSeconds']));
            Cache::put(self::SOURCE_COOLDOWN_CACHE_KEY, time() + $cooldown, $cooldown + 5);
        }

        $products = [];
        foreach (is_array($json['products'] ?? null) ? $json['products'] : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $parsedInfo = is_array($entry['productInfo'] ?? null)
                ? $this->parseProductInfoNode($entry['productInfo'])
                : null;
            $products[] = [
                'input' => (string) ($entry['input'] ?? ''),
                'item_id' => isset($entry['itemId']) ? (string) $entry['itemId'] : null,
                'status' => (string) ($entry['status'] ?? 'error'),
                'data_source' => isset($entry['dataSource']) ? (string) $entry['dataSource'] : null,
                'reason' => isset($entry['reason']) ? (string) $entry['reason'] : null,
                'message' => isset($entry['message']) ? (string) $entry['message'] : null,
                'aff_link' => is_array($entry['productInfo'] ?? null) && is_string($entry['productInfo']['affLink'] ?? null)
                    ? $entry['productInfo']['affLink']
                    : null,
                'product' => $parsedInfo,
            ];
        }

        return [
            'ok' => true,
            'requested' => (int) ($json['requested'] ?? count($cleanedIds)),
            'returned' => (int) ($json['returned'] ?? count($products)),
            'summary' => is_array($json['summary'] ?? null) ? $json['summary'] : [],
            'limits' => $limits,
            'products' => $products,
            'error' => null,
            'http_status' => $raw['http_status'],
        ];
    }

    /**
     * Fetches daily price & commission history (`price-tracking/history.php`) in lightweight chart format.
     *
     * @return array{
     *   ok: bool,
     *   item_id: string,
     *   status: string,
     *   range: array<string, mixed>,
     *   normalized: bool,
     *   notice: ?string,
     *   price: ?array<string, mixed>,
     *   commission: ?array<string, mixed>,
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    public function getPriceCommissionHistory(
        string $itemId,
        string $type = 'price',
        int $days = 90,
        bool $changesOnly = true,
        ?AppSetting $settings = null,
    ): array {
        $settings ??= AppSetting::current();
        $cleanItemId = preg_replace('/\D+/', '', $itemId) ?? '';
        $safeType = in_array($type, ['price', 'commission', 'both'], true) ? $type : 'price';
        $safeDays = max(7, min(730, $days));

        if (! $settings->isShopeeDataApiConfigured()) {
            return [
                'ok' => false,
                'item_id' => $cleanItemId,
                'status' => 'unconfigured',
                'range' => [],
                'normalized' => false,
                'notice' => null,
                'price' => null,
                'commission' => null,
                'error' => 'Hệ thống dữ liệu sản phẩm chưa được cấu hình.',
                'http_status' => null,
            ];
        }

        if ($cleanItemId === '') {
            return [
                'ok' => false,
                'item_id' => '',
                'status' => 'error',
                'range' => [],
                'normalized' => false,
                'notice' => null,
                'price' => null,
                'commission' => null,
                'error' => 'Mã sản phẩm không hợp lệ.',
                'http_status' => null,
            ];
        }

        $baseRate = $settings->effectiveShopeeDataApiBaseRate();
        $capVnd = $settings->effectiveShopeeDataApiCapVnd();
        $cacheKey = sprintf(
            'addlivetag.history.v1.%s.%s.%d.%d.%s.%s',
            $cleanItemId,
            $safeType,
            $safeDays,
            $changesOnly ? 1 : 0,
            $baseRate !== null ? (string) $baseRate : 'auto',
            $capVnd !== null ? (string) $capVnd : 'auto',
        );

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $query = [
            'item_ids' => $cleanItemId,
            'type' => $safeType,
            'days' => $safeDays,
            'changes_only' => $changesOnly ? 1 : 0,
            'format' => 'chart',
            'no_product' => 1,
        ];
        if ($safeType !== 'price') {
            if ($baseRate !== null) {
                $query['base_rate'] = $baseRate;
            }
            if ($capVnd !== null) {
                $query['cap'] = $capVnd;
            }
        }

        $endpoint = $this->dataBaseUrl().'/price-tracking/history.php';

        return $this->rememberWithLock($cacheKey, function () use ($endpoint, $query, $settings, $cleanItemId, $cacheKey): array {
            $raw = $this->sendDataRequest($endpoint, ['query' => $query], $settings, timeout: 8);
            if (! $raw['ok']) {
                return [
                    'ok' => false,
                    'item_id' => $cleanItemId,
                    'status' => 'error',
                    'range' => [],
                    'normalized' => false,
                    'notice' => null,
                    'price' => null,
                    'commission' => null,
                    'error' => $raw['error'],
                    'http_status' => $raw['http_status'],
                ];
            }

            $json = $raw['json'];
            $first = is_array($json['items'][0] ?? null) ? $json['items'][0] : [];
            $itemStatus = (string) ($first['status'] ?? 'no_data');

            $result = [
                'ok' => true,
                'item_id' => $cleanItemId,
                'status' => $itemStatus,
                'range' => is_array($json['range'] ?? null) ? $json['range'] : [],
                'normalized' => (bool) ($json['normalized'] ?? false),
                'notice' => is_string($json['notice'] ?? null) ? $json['notice'] : null,
                'price' => is_array($first['price'] ?? null) ? $first['price'] : null,
                'commission' => is_array($first['commission'] ?? null) ? $first['commission'] : null,
                'error' => null,
                'http_status' => $raw['http_status'],
            ];

            Cache::put($cacheKey, $result, $itemStatus === 'success' ? 1800 : 600);

            return $result;
        });
    }

    /**
     * Fetches Offers API lists: `product` | `shopee` | `shop` | `shop_products`.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *   ok: bool,
     *   items: array<int, array<string, mixed>>,
     *   page: int,
     *   limit: int,
     *   has_next_page: bool,
     *   count: int,
     *   shop_id: ?int,
     *   shop_name: ?string,
     *   data_source: ?string,
     *   stale: bool,
     *   warning: ?string,
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    public function getOffers(
        string $kind,
        array $params = [],
        ?AppSetting $settings = null,
        bool $cacheOnly = false,
    ): array {
        $settings ??= AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            return $this->emptyOffersResult('Hệ thống dữ liệu sản phẩm chưa được cấu hình.');
        }

        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = max(1, min(50, (int) ($params['limit'] ?? 18)));
        $sortType = max(1, (int) ($params['sortType'] ?? 1));
        $keyword = trim((string) ($params['keyword'] ?? ''));
        $shopId = isset($params['shopId']) ? (int) $params['shopId'] : null;

        $offersTtl = $settings->effectiveShopeeOffersCacheTtlSeconds();
        [$path, $listKey, $ttl] = match ($kind) {
            'shopee' => ['/offers/shopee-offer.php', 'offers', $offersTtl],
            'shop' => ['/offers/shop-offer.php', 'shops', $offersTtl],
            'shop_products' => ['/offers/shop-products.php', 'products', min($offersTtl, 600)],
            default => ['/offers/product-offer.php', 'products', $offersTtl],
        };

        $query = [
            'page' => $page,
            'limit' => $limit,
            'sortType' => $sortType,
        ];

        if ($kind === 'shop_products') {
            if ($shopId === null || $shopId <= 0) {
                return $this->emptyOffersResult('Thiếu mã Shop (shopId) hợp lệ.');
            }
            $query['shopId'] = $shopId;
        } elseif ($keyword !== '') {
            $query['keyword'] = mb_substr($keyword, 0, 120);
        }

        $cacheKey = 'addlivetag.offers.v2.'.md5($path.'|'.json_encode($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if ($cacheOnly) {
            return $this->emptyOffersResult('Chưa có dữ liệu ưu đãi trong bộ nhớ đệm.');
        }

        return $this->rememberWithLock($cacheKey, function () use ($path, $query, $settings, $listKey, $kind, $page, $limit, $shopId, $ttl, $cacheKey): array {
            $raw = $this->sendDataRequest($this->dataBaseUrl().$path, ['query' => $query], $settings, timeout: 10);
            if (! $raw['ok']) {
                return $this->emptyOffersResult($raw['error'] ?? 'Không tải được dữ liệu ưu đãi.', $raw['http_status']);
            }

            $json = $raw['json'];
            // A fallback response is not equivalent to a fresh offer feed. Retry once,
            // but retain the usable fallback if the provider is still unavailable.
            if (self::isStaleProduct($json) && $this->sourceCooldownRemainingSeconds() === 0) {
                $retry = $this->sendDataRequest($this->dataBaseUrl().$path, ['query' => $query], $settings, timeout: 10);
                if ($retry['ok'] && ! self::isStaleProduct($retry['json']) && is_array($retry['json'][$listKey] ?? null)) {
                    $raw = $retry;
                    $json = $retry['json'];
                }
            }
            $rawItems = is_array($json[$listKey] ?? null) ? $json[$listKey] : [];
            $items = [];
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $items[] = $this->normalizeOfferItem($kind, $item);
            }

            $result = [
                'ok' => true,
                'items' => $items,
                'page' => (int) ($json['page'] ?? $page),
                'limit' => (int) ($json['limit'] ?? $limit),
                'has_next_page' => (bool) ($json['hasNextPage'] ?? false),
                'count' => (int) ($json['count'] ?? count($items)),
                'shop_id' => isset($json['shopId']) && is_numeric($json['shopId']) ? (int) $json['shopId'] : $shopId,
                'shop_name' => is_string($json['shopName'] ?? null) ? trim($json['shopName']) : null,
                'data_source' => is_string($json['dataSource'] ?? null) ? $json['dataSource'] : null,
                'stale' => (bool) ($json['stale'] ?? false),
                'warning' => is_string($json['warning'] ?? null) ? trim($json['warning']) : null,
                'error' => null,
                'http_status' => $raw['http_status'],
            ];

            Cache::put($cacheKey, $result, self::isStaleProduct($result) || ! empty($result['warning']) ? 60 : $ttl);

            return $result;
        });
    }

    /**
     * Market Search API (`search/market.php`).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function searchMarket(string $keyword, array $filters = [], ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            return ['ok' => false, 'error' => 'Hệ thống dữ liệu sản phẩm chưa được cấu hình.', 'http_status' => null];
        }

        $q = trim($keyword);
        if ($q === '') {
            return ['ok' => false, 'error' => 'Vui lòng nhập từ khóa cần phân tích thị trường.', 'http_status' => null];
        }

        $query = ['q' => mb_substr($q, 0, 200)];
        $allowedSort = ['revenue_all', 'revenue_30d', 'sales', 'sold_30d', 'price', 'comm_rate', 'growth', 'rating_star'];
        if (! empty($filters['sort']) && in_array($filters['sort'], $allowedSort, true)) {
            $query['sort'] = $filters['sort'];
        }
        if (isset($filters['limit']) && is_numeric($filters['limit'])) {
            $query['limit'] = max(1, min(200, (int) $filters['limit']));
        }
        if (isset($filters['offset']) && is_numeric($filters['offset']) && (int) $filters['offset'] > 0) {
            $query['offset'] = (int) $filters['offset'];
        }
        foreach (['price_min', 'price_max', 'sales_min', 'cat_id'] as $intParam) {
            if (isset($filters[$intParam]) && is_numeric($filters[$intParam]) && (int) $filters[$intParam] > 0) {
                $query[$intParam] = (int) $filters[$intParam];
            }
        }
        if (isset($filters['commission_min']) && is_numeric($filters['commission_min']) && (float) $filters['commission_min'] > 0) {
            $val = (float) $filters['commission_min'];
            $query['commission_min'] = $val > 1 ? round($val / 100, 4) : $val;
        }
        if (! empty($filters['include_gifts'])) {
            $query['include_gifts'] = 1;
        }
        $noCache = ! empty($filters['no_cache']);
        if ($noCache) {
            $query['no_cache'] = 1;
        }

        $cacheKey = 'addlivetag.market.v1.'.md5(json_encode($query));
        if (! $noCache && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $raw = $this->sendDataRequest($this->dataBaseUrl().'/search/market.php', ['query' => $query], $settings, timeout: 12);
        if (! $raw['ok']) {
            return ['ok' => false, 'error' => $raw['error'], 'http_status' => $raw['http_status']];
        }

        $json = $raw['json'];
        $result = [
            'ok' => true,
            'query' => is_array($json['query'] ?? null) ? $json['query'] : [],
            'market' => is_array($json['market'] ?? null) ? $json['market'] : [],
            'last30Days' => is_array($json['last30Days'] ?? null) ? $json['last30Days'] : [],
            'giftsExcluded' => is_array($json['giftsExcluded'] ?? null) ? $json['giftsExcluded'] : [],
            'topShops' => is_array($json['topShops'] ?? null) ? $json['topShops'] : [],
            'products' => is_array($json['products'] ?? null) ? $json['products'] : [],
            'paging' => is_array($json['paging'] ?? null) ? $json['paging'] : [],
            'cached' => (bool) ($json['cached'] ?? false),
            'tookMs' => isset($json['tookMs']) ? (int) $json['tookMs'] : null,
            'error' => null,
            'http_status' => $raw['http_status'],
        ];

        if (! $noCache) {
            Cache::put($cacheKey, $result, 1800);
        }

        return $result;
    }

    /**
     * Shopee Live Cart Suggest API (`live/cart-suggest.php`).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function suggestLiveCart(array $filters = [], ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            return ['ok' => false, 'error' => 'Hệ thống dữ liệu sản phẩm chưa được cấu hình.', 'http_status' => null];
        }

        $allowedModes = ['hot', 'rising', 'commission', 'live_hot', 'social_gap'];
        $mode = in_array($filters['mode'] ?? 'hot', $allowedModes, true) ? (string) $filters['mode'] : 'hot';
        $query = ['mode' => $mode];

        if (! empty($filters['q'])) {
            $query['q'] = mb_substr(trim((string) $filters['q']), 0, 200);
        }
        if (! empty($filters['cat_id'])) {
            $query['cat_id'] = trim((string) $filters['cat_id']);
        }
        foreach (['price_min', 'price_max', 'sales_min', 'max_per_shop'] as $intParam) {
            if (isset($filters[$intParam]) && is_numeric($filters[$intParam]) && (int) $filters[$intParam] > 0) {
                $query[$intParam] = (int) $filters[$intParam];
            }
        }
        if (isset($filters['limit']) && is_numeric($filters['limit'])) {
            $query['limit'] = max(1, min(500, (int) $filters['limit']));
        }
        if (isset($filters['commission_min']) && is_numeric($filters['commission_min']) && (float) $filters['commission_min'] > 0) {
            $query['commission_min'] = (float) $filters['commission_min'];
        }
        $noCache = ! empty($filters['no_cache']);
        if ($noCache) {
            $query['no_cache'] = 1;
        }

        $cacheKey = 'addlivetag.live_cart.v1.'.md5(json_encode($query));
        if (! $noCache && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $raw = $this->sendDataRequest($this->dataBaseUrl().'/live/cart-suggest.php', ['query' => $query], $settings, timeout: 12);
        if (! $raw['ok']) {
            return ['ok' => false, 'error' => $raw['error'], 'http_status' => $raw['http_status']];
        }

        $json = $raw['json'];
        $result = [
            'ok' => true,
            'mode' => (string) ($json['mode'] ?? $mode),
            'count' => (int) ($json['count'] ?? 0),
            'shops' => (int) ($json['shops'] ?? 0),
            'poolSize' => (int) ($json['poolSize'] ?? 0),
            'coverage' => $json['coverage'] ?? null,
            'dataAsOf' => $json['dataAsOf'] ?? null,
            'generatedAt' => $json['generatedAt'] ?? null,
            'cached' => (bool) ($json['cached'] ?? false),
            'tookMs' => isset($json['tookMs']) ? (int) $json['tookMs'] : null,
            'items' => is_array($json['items'] ?? null) ? $json['items'] : [],
            'chunks' => is_array($json['chunks'] ?? null) ? $json['chunks'] : [],
            'error' => null,
            'http_status' => $raw['http_status'],
        ];

        if (! $noCache) {
            Cache::put($cacheKey, $result, 600);
        }

        return $result;
    }

    /**
     * Generates `https://s.shopee.vn/xxxx` short affiliate links using the AddLiveTag cookie account (`shopee-link.php`).
     * Supports up to 5 URLs per request and honors HTTP 429 `Retry-After` cooldown.
     *
     * @param  array<int, string>  $urls
     * @param  array<int, string|null>  $subIds
     * @return array{
     *   ok: bool,
     *   account: ?array<string, mixed>,
     *   data: array<int, array{input: string, ok: bool, short_link: ?string, long_link: ?string, error: string}>,
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    public function createShortLinks(
        array $urls,
        string $affiliateId,
        array $subIds = [],
        ?AppSetting $settings = null,
    ): array {
        $settings ??= AppSetting::current();
        $apiKey = $settings->effectiveShopeeDataApiKey();
        if ($apiKey === '') {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'Hệ thống tạo link ngắn chưa được cấu hình.', 'http_status' => null];
        }

        if ($this->shortlinkCooldownRemainingSeconds() > 0) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'API rút gọn link đang tạm giãn nhịp do giới hạn 429.', 'http_status' => 429];
        }

        $cleanUrls = array_values(array_slice(array_filter(array_map('trim', $urls)), 0, 5));
        if ($cleanUrls === []) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'Thiếu URL cần rút gọn.', 'http_status' => null];
        }

        $configuredAffiliateId = $settings->effectiveShopeeShortlinkAffId();
        if (! preg_match('/^[0-9]+$/', $affiliateId) || ($configuredAffiliateId !== null && $configuredAffiliateId !== $affiliateId)) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'Affiliate ID rút gọn không khớp tài khoản đang hoạt động.', 'http_status' => null];
        }

        $payload = ['urls' => $cleanUrls, 'aff_id' => $affiliateId];

        foreach (array_values($subIds) as $index => $rawSub) {
            if ($index >= 5) {
                break;
            }
            $cleanSub = preg_replace('/[^A-Za-z0-9]/', '', (string) ($rawSub ?? '')) ?? '';
            if ($cleanSub !== '') {
                $payload['sub'.($index + 1)] = substr($cleanSub, 0, 50);
            }
        }

        $endpoint = $this->apiBaseUrl().'/shopee-link.php';
        if (! $this->isAllowedEndpoint($endpoint)) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'URL dịch vụ tạo link ngắn không hợp lệ hoặc không được phép.', 'http_status' => null];
        }

        try {
            $response = $this->httpClient($apiKey, timeout: 8)->post($endpoint, $payload);
        } catch (Throwable) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'Không kết nối được dịch vụ tạo link ngắn. Vui lòng thử lại sau.', 'http_status' => null];
        }

        $status = $response->status();
        if ($status === 429) {
            $retryAfter = max(15, min(300, (int) ($response->header('Retry-After') ?: 60)));
            Cache::put(self::SHORTLINK_COOLDOWN_CACHE_KEY, time() + $retryAfter, $retryAfter + 5);
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || empty($json['ok'])) {
            $errCode = is_array($json) ? (string) ($json['error'] ?? $json['message'] ?? '') : '';
            $friendly = match ($errCode) {
                'no_cookie_account' => 'Chưa có tài khoản liên kết đủ điều kiện (hoặc sai Affiliate ID).',
                'cookie_expired' => 'Phiên liên kết tài khoản rút gọn đã hết hạn, vui lòng cập nhật lại.',
                'rate_limited' => 'Vượt giới hạn gọi dịch vụ tạo link ngắn. Vui lòng thử lại sau.',
                'invalid_api_key', 'unauthorized' => 'Khóa API không hợp lệ hoặc đã hết hạn.',
                default => "Dịch vụ tạo link ngắn tạm thời gián đoạn (HTTP {$status}).",
            };

            return ['ok' => false, 'account' => null, 'data' => [], 'error' => $friendly, 'http_status' => $status];
        }

        $account = $json['account'] ?? null;
        if (! is_array($account) || (string) ($account['aff_id'] ?? '') !== $affiliateId) {
            return ['ok' => false, 'account' => null, 'data' => [], 'error' => 'Không xác minh được tài khoản Affiliate trả về.', 'http_status' => $status];
        }

        $items = [];
        foreach (is_array($json['data'] ?? null) ? $json['data'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $short = is_string($row['short_link'] ?? null) && filter_var($row['short_link'], FILTER_VALIDATE_URL)
                ? trim($row['short_link'])
                : null;
            $long = is_string($row['long_link'] ?? null) ? parse_url($row['long_link']) : false;
            $query = [];
            if (is_array($long)) {
                parse_str($long['query'] ?? '', $query);
            }
            $shortParts = $short !== null ? parse_url($short) : false;
            $valid = is_array($shortParts)
                && ($shortParts['scheme'] ?? '') === 'https'
                && ($shortParts['host'] ?? '') === 's.shopee.vn'
                && ! isset($shortParts['user']) && ! isset($shortParts['pass']) && ! isset($shortParts['port'])
                && preg_match('~^/[A-Za-z0-9]+$~', $shortParts['path'] ?? '')
                && ($shortParts['path'] ?? '') !== '/an_redir'
                && is_array($long)
                && ($long['scheme'] ?? '') === 'https'
                && ($long['host'] ?? '') === 'shopee.vn'
                && ($query['utm_source'] ?? null) === 'an_'.$affiliateId;
            $items[] = [
                'input' => (string) ($row['input'] ?? ''),
                'ok' => ! empty($row['ok']) && $valid,
                'short_link' => $valid ? $short : null,
                'long_link' => is_string($row['long_link'] ?? null) ? trim($row['long_link']) : null,
                'error' => (string) ($row['error'] ?? ''),
            ];
        }

        return [
            'ok' => true,
            'account' => is_array($json['account'] ?? null) ? $json['account'] : null,
            'data' => $items,
            'error' => null,
            'http_status' => $status,
        ];
    }

    /**
     * Fetches Shopee affiliate conversions (`addlivetag.com/api/v1/conversions.php`).
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *   ok: bool,
     *   meta: array<string, mixed>,
     *   summary: array<string, mixed>,
     *   data: array<int, array<string, mixed>>,
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    public function fetchConversions(array $params = [], ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current();
        $apiKey = $settings->effectiveShopeeDataApiKey();
        if ($apiKey === '') {
            return ['ok' => false, 'meta' => [], 'summary' => [], 'data' => [], 'error' => 'Hệ thống đồng bộ đơn hàng chưa được cấu hình.', 'http_status' => null];
        }

        $query = [
            'source' => 'shopee',
            'type' => in_array($params['type'] ?? 'items', ['items', 'orders', 'clicks'], true) ? (string) $params['type'] : 'items',
            'page' => max(1, (int) ($params['page'] ?? 1)),
            'page_size' => max(1, min(200, (int) ($params['page_size'] ?? 200))),
        ];

        foreach (['from', 'to', 'status', 'sub_id', 'order_id', 'account_id'] as $opt) {
            if (isset($params[$opt]) && trim((string) $params[$opt]) !== '') {
                $query[$opt] = trim((string) $params[$opt]);
            }
        }

        $endpoint = $this->apiBaseUrl().'/conversions.php';
        if (! $this->isAllowedEndpoint($endpoint)) {
            return ['ok' => false, 'meta' => [], 'summary' => [], 'data' => [], 'error' => 'URL dịch vụ đồng bộ đơn hàng không hợp lệ hoặc không được phép.', 'http_status' => null];
        }

        try {
            $response = $this->httpClient($apiKey, timeout: 15)->get($endpoint, $query);
        } catch (Throwable) {
            return ['ok' => false, 'meta' => [], 'summary' => [], 'data' => [], 'error' => 'Không kết nối được dịch vụ đồng bộ đơn hàng. Vui lòng thử lại sau.', 'http_status' => null];
        }

        $status = $response->status();
        $json = $response->json();

        if ($response->failed() || ! is_array($json) || empty($json['ok'])) {
            $msg = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : '';
            $fallback = match ($status) {
                401, 403 => 'API Key không hợp lệ hoặc không có quyền đọc đơn hàng (HTTP '.$status.').',
                429 => 'Đã vượt giới hạn 60 request/phút của Conversion API (HTTP 429).',
                default => "Conversion API trả về lỗi HTTP {$status}.",
            };

            return [
                'ok' => false,
                'meta' => [],
                'summary' => [],
                'data' => [],
                'error' => $msg !== '' ? $msg : $fallback,
                'http_status' => $status,
            ];
        }

        return [
            'ok' => true,
            'meta' => is_array($json['meta'] ?? null) ? $json['meta'] : [],
            'summary' => is_array($json['summary'] ?? null) ? $json['summary'] : [],
            'data' => is_array($json['data'] ?? null) ? $json['data'] : [],
            'error' => null,
            'http_status' => $status,
        ];
    }

    /**
     * Parses a `productInfo` node from AddLiveTag `product-data.php` or `product-data-batch.php`.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    public function parseProductInfoNode(array $node, ?string $warning = null): ?array
    {
        $productName = $this->firstNonEmptyString($node, ['productName', 'product_name', 'title', 'name', 'item_name'], 500);
        $shopName = $this->firstNonEmptyString($node, ['shopName', 'shop_name', 'sellerName', 'seller_name'], 255);
        $catName = $this->firstNonEmptyString($node, ['catName', 'cat_name'], 160);
        $catPath = $this->firstNonEmptyString($node, ['catPath', 'cat_path'], 300);

        $catId = isset($node['catId']) && is_numeric($node['catId']) ? (int) $node['catId'] : null;
        $catIds = is_array($node['catIds'] ?? null)
            ? array_values(array_map('intval', array_filter($node['catIds'], 'is_numeric')))
            : [];

        $productImage = null;
        foreach (['imageUrl', 'image_url', 'image', 'img', 'thumbnail', 'cover'] as $imgKey) {
            if (isset($node[$imgKey]) && is_string($node[$imgKey])) {
                $productImage = $this->normalizeImageUrl($node[$imgKey]);
                if ($productImage !== null) {
                    break;
                }
            }
        }
        if ($productImage === null) {
            foreach (['images', 'imageList'] as $listKey) {
                if (isset($node[$listKey]) && is_array($node[$listKey]) && isset($node[$listKey][0]) && is_string($node[$listKey][0])) {
                    $productImage = $this->normalizeImageUrl($node[$listKey][0]);
                    if ($productImage !== null) {
                        break;
                    }
                }
            }
        }

        $priceVnd = null;
        foreach (['price', 'priceMin', 'price_min', 'salePrice', 'priceMax', 'price_max'] as $priceKey) {
            if (isset($node[$priceKey]) && is_numeric($node[$priceKey]) && (float) $node[$priceKey] > 0) {
                $priceVnd = (int) round((float) $node[$priceKey]);
                break;
            }
        }

        $rating = null;
        foreach (['rating', 'ratingStar', 'rating_star', 'item_rating'] as $ratingKey) {
            if (isset($node[$ratingKey]) && is_numeric($node[$ratingKey]) && (float) $node[$ratingKey] > 0) {
                $rating = round((float) $node[$ratingKey], 2);
                break;
            }
        }

        $sales = null;
        foreach (['sales', 'sold', 'historical_sold'] as $salesKey) {
            if (isset($node[$salesKey]) && is_numeric($node[$salesKey]) && (int) $node[$salesKey] >= 0) {
                $sales = (int) $node[$salesKey];
                break;
            }
        }

        $sellerRatePercent = $this->normalizePercent($node['sellerRatePercent'] ?? null, $node['sellerRate'] ?? null);
        $shopeeRatePercent = $this->normalizePercent($node['shopeeRatePercent'] ?? null, $node['shopeeRate'] ?? null);

        $commPercent = null;
        foreach (['totalRatePercent', 'commissionRatePercent', 'commission_rate', 'commissionRate'] as $rateKey) {
            if (isset($node[$rateKey]) && is_numeric($node[$rateKey]) && (float) $node[$rateKey] > 0) {
                $val = (float) $node[$rateKey];
                $commPercent = $val <= 1 ? round($val * 100, 2) : round($val, 2);
                break;
            }
        }
        if ($commPercent === null && ($sellerRatePercent !== null || $shopeeRatePercent !== null)) {
            $sumRate = (float) ($sellerRatePercent ?? 0.0) + (float) ($shopeeRatePercent ?? 0.0);
            if ($sumRate > 0) {
                $commPercent = round($sumRate, 2);
            }
        }

        $sellerComVnd = isset($node['sellerComFinal']) && is_numeric($node['sellerComFinal'])
            ? (int) round((float) $node['sellerComFinal'])
            : null;
        $shopeeComVnd = isset($node['shopeeComFinal']) && is_numeric($node['shopeeComFinal'])
            ? (int) round((float) $node['shopeeComFinal'])
            : null;

        $commVnd = null;
        foreach (['commission', 'commissionVnd', 'commission_vnd', 'estimatedCommission'] as $commKey) {
            if (isset($node[$commKey]) && is_numeric($node[$commKey]) && (float) $node[$commKey] > 0) {
                $commVnd = (int) round((float) $node[$commKey]);
                break;
            }
        }
        if ($commVnd === null && ($sellerComVnd !== null || $shopeeComVnd !== null)) {
            $sumCom = (int) ($sellerComVnd ?? 0) + (int) ($shopeeComVnd ?? 0);
            if ($sumCom > 0) {
                $commVnd = $sumCom;
            }
        }

        if ($productName === null && $priceVnd === null && $productImage === null) {
            return null;
        }

        $isXtra = isset($node['isXtra'])
            ? (bool) $node['isXtra']
            : ($sellerComVnd !== null && $sellerComVnd > 0);
        $isCapped = (bool) ($node['isCapped'] ?? false);

        $rawShopId = $node['shopId'] ?? $node['shop_id'] ?? null;
        $shopId = (is_string($rawShopId) || is_int($rawShopId)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $rawShopId) ? (string) $rawShopId : null;

        return [
            'product_name' => $productName,
            'shop_id' => $shopId,
            'product_image' => $productImage,
            'product_price_vnd' => $priceVnd,
            'product_rating' => $rating,
            'product_sales' => $sales,
            'shop_name' => $shopName,
            'cat_id' => $catId,
            'cat_ids' => $catIds,
            'cat_name' => $catName,
            'cat_path' => $catPath,
            'estimated_commission_rate' => $commPercent,
            'estimated_commission_vnd' => $commVnd,
            'seller_rate_percent' => $sellerRatePercent,
            'shopee_rate_percent' => $shopeeRatePercent,
            'seller_com_vnd' => $sellerComVnd,
            'shopee_com_vnd' => $shopeeComVnd,
            'shopee_rate_source' => is_string($node['shopeeRateSource'] ?? null) ? $node['shopeeRateSource'] : null,
            'is_xtra' => $isXtra,
            'is_capped' => $isCapped,
            'price_statistics' => is_array($node['priceStatistics'] ?? null) ? $node['priceStatistics'] : null,
            'data_source' => is_string($node['dataSource'] ?? null) ? $node['dataSource'] : null,
            'warning' => $warning ?: (is_string($node['warning'] ?? null) ? trim($node['warning']) : null),
        ];
    }

    public function normalizeImageUrl(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL)) {
            $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
            if ($scheme === 'https' || $scheme === 'http') {
                return mb_substr($trimmed, 0, 500);
            }
        }

        if (! str_contains($trimmed, '..') && preg_match('/^[A-Za-z0-9._-]{8,120}$/', $trimmed)) {
            return 'https://cf.shopee.vn/file/'.$trimmed;
        }

        return null;
    }

    /**
     * Check exactly one key, without touching shared cache or rotation state.
     *
     * @param  array<string, mixed>  $query
     */
    private function probeDataKey(string $endpoint, array $query, string $key): array
    {
        if (! $this->isAllowedEndpoint($endpoint)) {
            return $this->errorResult('URL dữ liệu sản phẩm không hợp lệ hoặc không được phép.');
        }

        try {
            $response = $this->httpClient($key, 6)->get($endpoint, $query);
        } catch (Throwable) {
            return $this->errorResult('Hệ thống dữ liệu sản phẩm tạm thời gián đoạn. Vui lòng thử lại sau.');
        }

        return $this->validateJsonResponse($response);
    }

    private function httpClient(string $apiKey, int $timeout): PendingRequest
    {
        return Http::connectTimeout(3)
            ->timeout($timeout)
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([
                'X-API-Key' => $apiKey,
            ]);
    }

    /**
     * @param  array{query: array<string, mixed>}|array{json: array<string, mixed>}  $options
     * @return array{ok: bool, json: array<string, mixed>, error: ?string, warning: ?string, http_status: ?int, data: null}
     */
    private function sendDataRequest(string $url, array $options, AppSetting $settings, int $timeout): array
    {
        if (! $this->isAllowedEndpoint($url)) {
            return $this->errorResult('URL dữ liệu sản phẩm không hợp lệ hoặc không được phép.');
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        // Balance normal traffic over eligible keys only. A cooling-down key must not
        // occupy a round-robin slot and bias the next healthy key.
        $keys = array_values(array_filter(
            $settings->effectiveShopeeDataApiKeys(),
            fn (string $key): bool => ! Cache::has($this->dataKeyCooldownCacheKey($host, $key)),
        ));

        if (count($keys) > 1) {
            // Shared atomic cursor across web, bot and workers for every data endpoint on this host.
            $cursorKey = 'addlivetag.data.key_cursor.'.$host;
            Cache::add($cursorKey, 0, 86400);
            $offset = max(0, (int) Cache::increment($cursorKey) - 1) % count($keys);
            $keys = [...array_slice($keys, $offset), ...array_slice($keys, 0, $offset)];
        }

        $method = isset($options['json']) ? 'POST' : 'GET';
        $response = null;
        foreach ($keys as $key) {
            // Recheck because another worker may have received a 429 after selection.
            $cooldownKey = $this->dataKeyCooldownCacheKey($host, $key);
            if (Cache::has($cooldownKey)) {
                continue;
            }

            try {
                $response = $this->httpClient($key, $timeout)->send($method, $url, $options);
            } catch (Throwable) {
                return $this->errorResult('Hệ thống dữ liệu sản phẩm tạm thời gián đoạn. Vui lòng thử lại sau.');
            }

            if ($response->status() !== 429) {
                return $this->validateJsonResponse($response);
            }

            Cache::put($cooldownKey, true, $this->retryAfterSeconds($response));
        }

        return $response !== null
            ? $this->validateJsonResponse($response)
            : $this->errorResult('Hệ thống dữ liệu sản phẩm đang tạm quá tải. Vui lòng thử lại sau.', 429);
    }

    private function dataKeyCooldownCacheKey(string $host, string $key): string
    {
        return 'addlivetag.data.key_cooldown.'.hash('sha256', $host."\0".$key);
    }

    private function retryAfterSeconds(Response $response): int
    {
        $header = trim((string) $response->header('Retry-After'));
        if (ctype_digit($header)) {
            return max(1, (int) $header);
        }

        $retryAt = strtotime($header);

        return $retryAt !== false ? max(1, $retryAt - now()->getTimestamp()) : 60;
    }

    /**
     * @return array{ok: bool, json: array<string, mixed>, error: ?string, warning: ?string, http_status: ?int, data: null}
     */
    private function validateJsonResponse(Response $response): array
    {
        $status = $response->status();
        $json = $response->json();

        if ($response->failed()) {
            $fallbackMsg = match ($status) {
                401, 403 => 'Khóa API không hợp lệ hoặc đã hết hạn (HTTP '.$status.').',
                429 => 'Hệ thống dữ liệu đang tạm giới hạn tần suất (HTTP 429). Vui lòng thử lại sau giây lát.',
                default => "Dịch vụ dữ liệu sản phẩm tạm thời gián đoạn (HTTP {$status}).",
            };

            return [
                'ok' => false,
                'json' => [],
                'data' => null,
                'warning' => null,
                'error' => $fallbackMsg,
                'http_status' => $status,
            ];
        }

        if (! is_array($json)) {
            return [
                'ok' => false,
                'json' => [],
                'data' => null,
                'warning' => null,
                'error' => 'Dịch vụ dữ liệu sản phẩm trả về định dạng không hợp lệ.',
                'http_status' => $status,
            ];
        }

        if (isset($json['status']) && in_array(strtolower((string) $json['status']), ['error', 'fail', 'failed'], true)) {
            return [
                'ok' => false,
                'json' => [],
                'data' => null,
                'warning' => null,
                'error' => 'Dịch vụ dữ liệu sản phẩm tạm thời gián đoạn. Vui lòng thử lại sau.',
                'http_status' => $status,
            ];
        }

        if (isset($json['code']) && is_numeric($json['code']) && ! in_array((int) $json['code'], [0, 200], true)) {
            return [
                'ok' => false,
                'json' => [],
                'data' => null,
                'warning' => null,
                'error' => 'Dịch vụ dữ liệu sản phẩm tạm thời gián đoạn. Vui lòng thử lại sau.',
                'http_status' => $status,
            ];
        }

        return [
            'ok' => true,
            'json' => $json,
            'data' => null,
            'warning' => is_string($json['warning'] ?? null) ? trim($json['warning']) : null,
            'error' => null,
            'http_status' => $status,
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function extractProductNode(array $json): array
    {
        if (isset($json['productInfo']) && is_array($json['productInfo'])) {
            $node = $json['productInfo'];
        } elseif (isset($json['data']['productInfo']) && is_array($json['data']['productInfo'])) {
            $node = $json['data']['productInfo'];
        } elseif (isset($json['data']) && is_array($json['data'])) {
            $node = $json['data'];
        } else {
            $node = $json;
        }

        if (array_is_list($node)) {
            return isset($node[0]) && is_array($node[0]) ? $node[0] : [];
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function normalizeOfferItem(string $kind, array $item): array
    {
        $commRate = null;
        if (isset($item['commissionRate']) && is_numeric($item['commissionRate'])) {
            $val = (float) $item['commissionRate'];
            $commRate = $val > 0 && $val <= 1 ? round($val * 100, 2) : round($val, 2);
        }

        $price = null;
        foreach (['price', 'priceMin', 'priceMax'] as $priceKey) {
            if (isset($item[$priceKey]) && is_numeric($item[$priceKey]) && (float) $item[$priceKey] > 0) {
                $price = (int) round((float) $item[$priceKey]);
                break;
            }
        }

        return [
            'kind' => $kind,
            'item_id' => isset($item['itemId']) ? (string) $item['itemId'] : null,
            'shop_id' => isset($item['shopId']) ? (int) $item['shopId'] : null,
            'name' => trim((string) ($item['name'] ?? $item['productName'] ?? '')),
            'shop_name' => isset($item['shopName']) ? trim((string) $item['shopName']) : null,
            'image' => $this->normalizeImageUrl($item['image'] ?? $item['imageUrl'] ?? null),
            'link' => is_string($item['link'] ?? $item['productLink'] ?? $item['originalLink'] ?? null)
                ? trim((string) ($item['link'] ?? $item['productLink'] ?? $item['originalLink']))
                : null,
            'commission_rate' => $commRate,
            'price_vnd' => $price,
            'price_min_vnd' => isset($item['priceMin']) && is_numeric($item['priceMin']) ? (int) round((float) $item['priceMin']) : $price,
            'price_max_vnd' => isset($item['priceMax']) && is_numeric($item['priceMax']) ? (int) round((float) $item['priceMax']) : $price,
            'sales' => isset($item['sales']) && is_numeric($item['sales']) ? (int) $item['sales'] : null,
            'rating' => isset($item['rating']) && is_numeric($item['rating']) ? round((float) $item['rating'], 2) : null,
            'type' => $item['type'] ?? null,
            'remaining_budget' => isset($item['remainingBudget']) && is_numeric($item['remainingBudget']) ? (int) $item['remainingBudget'] : null,
            'start_time' => isset($item['startTime']) && is_numeric($item['startTime']) ? (int) $item['startTime'] : null,
            'end_time' => isset($item['endTime']) && is_numeric($item['endTime']) ? (int) $item['endTime'] : null,
        ];
    }

    private function normalizePercent(mixed $percentVal, mixed $decimalVal): ?float
    {
        if (is_numeric($percentVal)) {
            return round((float) $percentVal, 2);
        }
        if (is_numeric($decimalVal)) {
            $v = (float) $decimalVal;

            return $v > 0 && $v <= 1 ? round($v * 100, 2) : round($v, 2);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<int, string>  $keys
     */
    private function firstNonEmptyString(array $node, array $keys, int $maxLength): ?string
    {
        foreach ($keys as $key) {
            if (isset($node[$key]) && is_string($node[$key])) {
                $trimmed = trim($node[$key]);
                if ($trimmed !== '') {
                    return mb_substr($trimmed, 0, $maxLength);
                }
            }
        }

        return null;
    }

    /**
     * @return array{ok: false, json: array<never>, data: null, warning: null, error: string, http_status: ?int}
     */
    private function errorResult(string $message, ?int $status = null): array
    {
        return [
            'ok' => false,
            'json' => [],
            'data' => null,
            'warning' => null,
            'error' => $message,
            'http_status' => $status,
        ];
    }

    /**
     * @return array{
     *   ok: false,
     *   items: array<never>,
     *   page: int,
     *   limit: int,
     *   has_next_page: false,
     *   count: int,
     *   shop_id: null,
     *   shop_name: null,
     *   data_source: null,
     *   stale: false,
     *   warning: null,
     *   error: string,
     *   http_status: ?int
     * }
     */
    private function emptyOffersResult(string $message, ?int $status = null): array
    {
        return [
            'ok' => false,
            'items' => [],
            'page' => 1,
            'limit' => 18,
            'has_next_page' => false,
            'count' => 0,
            'shop_id' => null,
            'shop_name' => null,
            'data_source' => null,
            'stale' => false,
            'warning' => null,
            'error' => $message,
            'http_status' => $status,
        ];
    }
}

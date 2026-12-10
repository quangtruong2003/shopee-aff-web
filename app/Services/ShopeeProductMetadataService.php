<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ShopeeProductMetadataService
{
    /**
     * Extracts a human-readable Vietnamese product name from a Shopee slug URL
     * (e.g. `https://shopee.vn/T%E1%BB%A7-Nh%E1%BB%B1a-...-i.571893264.17447805763`).
     */
    public function extractNameFromSlugUrl(?string $rawUrl): ?string
    {
        if (! is_string($rawUrl) || trim($rawUrl) === '') {
            return null;
        }

        $path = parse_url($rawUrl, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (! preg_match('/^\/(?:universal-link\/)?(.+?)-i\.\d+\.\d+(?:\/|$)/', $path, $matches)) {
            return null;
        }

        $decoded = rawurldecode($matches[1]);
        $cleaned = preg_replace('/-+/', ' ', $decoded) ?? $decoded;
        $cleaned = preg_replace('/\s+/', ' ', trim($cleaned)) ?? trim($cleaned);

        if ($cleaned === '' || mb_strlen($cleaned) < 2) {
            return null;
        }

        return mb_substr($cleaned, 0, 500);
    }

    /**
     * Extracts a leading product title if the user pasted a full Shopee App share message
     * (e.g. "Áo thun nam cotton 100% https://vn.shp.ee/abc123").
     */
    public function extractNameFromShareText(?string $rawInput): ?string
    {
        if (! is_string($rawInput) || trim($rawInput) === '') {
            return null;
        }

        $withoutUrls = preg_replace('/https?:\/\/[^\s<>"\'`]+/i', ' ', $rawInput) ?? $rawInput;
        $withoutUrls = preg_replace('/\b(?:www\.|m\.|s\.)?shopee\.[a-z.]+\/[^\s]+/i', ' ', $withoutUrls) ?? $withoutUrls;
        $withoutUrls = preg_replace('/\b(?:[a-z]{2}\.)?shp\.ee\/[^\s]+/i', ' ', $withoutUrls) ?? $withoutUrls;

        // Strip common Shopee Vietnamese share prefixes.
        $cleaned = preg_replace('/^(?:Xem ngay sản phẩm này trên Shopee!?|Mua ngay trên Shopee!?|Shopee:?)\s*/iu', '', trim($withoutUrls)) ?? trim($withoutUrls);
        $cleaned = preg_replace('/\s+/', ' ', trim($cleaned, " \t\n\r\0\x0B:-–—|!")) ?? '';

        if ($cleaned === '' || mb_strlen($cleaned) < 4) {
            return null;
        }

        return mb_substr($cleaned, 0, 500);
    }

    /**
     * Resolves product card metadata using:
     *  1. Official Shopee Affiliate Open API (`productOfferV2`) when AppId & Secret are configured (cached 30 min).
     *  2. Shopee Product Data API (e.g. `data.addlivetag.com/product-data/product-data.php`) when API Key is configured (cached 30 min).
     *  3. Decoded URL slug / app share text fallback (instant, zero scraping).
     *
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_cashback_vnd: ?int,
     *   metadata_source: string
     * }
     */
    public function resolveMetadata(
        string $country,
        string $shopId,
        string $itemId,
        ?string $slugName = null,
        ?string $rawInput = null,
        int $userCashbackRate = 70,
    ): array {
        $fallbackName = $slugName ?: $this->extractNameFromShareText($rawInput);

        $base = [
            'product_name' => $fallbackName,
            'product_image' => null,
            'product_price_vnd' => null,
            'product_rating' => null,
            'product_sales' => null,
            'shop_name' => null,
            'estimated_commission_rate' => null,
            'estimated_cashback_vnd' => null,
            'metadata_source' => $fallbackName !== null ? 'slug' : 'id_only',
        ];

        $settings = AppSetting::current();

        if ($settings->isShopeeOpenApiConfigured()) {
            $openApiData = $this->fetchFromOpenApi($country, $itemId, $settings);
            if ($openApiData !== null) {
                return $this->buildResolvedPayload($openApiData, $fallbackName, $userCashbackRate, 'open_api');
            }
        }

        if ($settings->isShopeeDataApiConfigured()) {
            $dataApiData = $this->fetchFromDataApi($country, $itemId, $settings);
            if ($dataApiData !== null) {
                return $this->buildResolvedPayload($dataApiData, $fallbackName, $userCashbackRate, 'data_api');
            }
        }

        return $base;
    }

    /**
     * Live connection test for the configured Product Data API (bypasses cache).
     *
     * @return array{
     *   ok: bool,
     *   message: string,
     *   http_status: ?int,
     *   data: ?array{
     *     product_name: ?string,
     *     product_image: ?string,
     *     product_price_vnd: ?int,
     *     product_rating: ?float,
     *     product_sales: ?int,
     *     shop_name: ?string,
     *     estimated_commission_rate: ?float,
     *     estimated_commission_vnd: ?int
     *   }
     * }
     */
    public function testDataApiConnection(string $sampleItemId = '1589295236', ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current(fresh: true);

        if (! $settings->isShopeeDataApiConfigured()) {
            return [
                'ok' => false,
                'message' => 'Chưa nhập Shopee Data API Key (addlivetag.com).',
                'http_status' => null,
                'data' => null,
            ];
        }

        $cleanItemId = preg_replace('/\D+/', '', $sampleItemId) ?? '';
        if ($cleanItemId === '') {
            $cleanItemId = '1589295236';
        }

        $result = $this->requestDataApi('vn', $cleanItemId, $settings);
        if (! $result['ok'] || $result['data'] === null) {
            return [
                'ok' => false,
                'message' => $result['error'] ?? 'API không trả về thông tin sản phẩm.',
                'http_status' => $result['http_status'],
                'data' => null,
            ];
        }

        return [
            'ok' => true,
            'message' => 'Kết nối Product Data API thành công.',
            'http_status' => $result['http_status'],
            'data' => $result['data'],
        ];
    }

    /**
     * @param  array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd?: ?int
     * }  $apiData
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_cashback_vnd: ?int,
     *   metadata_source: string
     * }
     */
    private function buildResolvedPayload(
        array $apiData,
        ?string $fallbackName,
        int $userCashbackRate,
        string $source,
    ): array {
        $priceVnd = $apiData['product_price_vnd'];
        $commRate = $apiData['estimated_commission_rate'];
        $commVnd = $apiData['estimated_commission_vnd'] ?? null;

        if ($commRate === null && $commVnd !== null && $commVnd > 0 && $priceVnd !== null && $priceVnd > 0) {
            $commRate = round(($commVnd / $priceVnd) * 100, 2);
        }

        $estimatedCashback = null;
        if ($userCashbackRate > 0) {
            if ($commVnd !== null && $commVnd > 0) {
                $estimatedCashback = (int) floor($commVnd * ($userCashbackRate / 100));
            } elseif ($priceVnd !== null && $priceVnd > 0 && $commRate !== null && $commRate > 0) {
                $estimatedCashback = (int) floor($priceVnd * ($commRate / 100) * ($userCashbackRate / 100));
            }
        }

        return [
            'product_name' => $apiData['product_name'] ?: $fallbackName,
            'product_image' => $apiData['product_image'],
            'product_price_vnd' => $priceVnd,
            'product_rating' => $apiData['product_rating'],
            'product_sales' => $apiData['product_sales'],
            'shop_name' => $apiData['shop_name'],
            'estimated_commission_rate' => $commRate,
            'estimated_cashback_vnd' => $estimatedCashback,
            'metadata_source' => $source,
        ];
    }

    /**
     * Calls official Shopee Affiliate GraphQL Open API `productOfferV2` with SHA256 signature.
     *
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd: ?int
     * }|null
     */
    private function fetchFromOpenApi(string $country, string $itemId, AppSetting $settings): ?array
    {
        if (! ctype_digit($itemId)) {
            return null;
        }

        $cacheKey = "shopee.open_api.item.v1.{$country}.{$itemId}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached['found'] ? $cached['data'] : null;
        }

        $countries = config('shopee.countries', []);
        $storefront = $countries[$country]['storefront'] ?? 'shopee.vn';
        $endpoint = "https://open-api.affiliate.{$storefront}/graphql";

        $appId = $settings->effectiveShopeeOpenApiAppId();
        $secret = $settings->effectiveShopeeOpenApiSecret();
        $timestamp = time();

        $query = sprintf(
            'query { productOfferV2(itemId: %s, listType: 0, limit: 1) { nodes { productName imageUrl priceMin priceMax ratingStar sales shopName commissionRate } } }',
            $itemId
        );
        $payloadJson = json_encode(['query' => $query], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($payloadJson)) {
            return null;
        }

        $signature = hash('sha256', $appId.$timestamp.$payloadJson.$secret);
        $authHeader = "SHA256 Credential={$appId}, Timestamp={$timestamp}, Signature={$signature}";

        try {
            $response = Http::timeout(4)
                ->withHeaders([
                    'Authorization' => $authHeader,
                    'Content-Type' => 'application/json',
                ])
                ->withBody($payloadJson, 'application/json')
                ->post($endpoint);

            if ($response->failed()) {
                return null;
            }

            $node = $response->json('data.productOfferV2.nodes.0');
            if (! is_array($node)) {
                Cache::put($cacheKey, ['found' => false, 'data' => null], 300);

                return null;
            }

            $rawPrice = $node['priceMin'] ?? $node['priceMax'] ?? null;
            $priceVnd = is_numeric($rawPrice) ? (int) round((float) $rawPrice) : null;

            $rawComm = $node['commissionRate'] ?? null;
            $commPercent = null;
            if (is_numeric($rawComm)) {
                $val = (float) $rawComm;
                // Shopee returns decimal ratio (0.05 = 5%) or percentage (> 1).
                $commPercent = $val > 0 && $val <= 1 ? round($val * 100, 2) : round($val, 2);
            }

            $data = [
                'product_name' => isset($node['productName']) && trim((string) $node['productName']) !== ''
                    ? mb_substr(trim((string) $node['productName']), 0, 500)
                    : null,
                'product_image' => $this->normalizeImageUrl($node['imageUrl'] ?? null),
                'product_price_vnd' => $priceVnd,
                'product_rating' => isset($node['ratingStar']) && is_numeric($node['ratingStar'])
                    ? round((float) $node['ratingStar'], 2)
                    : null,
                'product_sales' => isset($node['sales']) && is_numeric($node['sales'])
                    ? (int) $node['sales']
                    : null,
                'shop_name' => isset($node['shopName']) && trim((string) $node['shopName']) !== ''
                    ? mb_substr(trim((string) $node['shopName']), 0, 255)
                    : null,
                'estimated_commission_rate' => $commPercent,
                'estimated_commission_vnd' => null,
            ];

            Cache::put($cacheKey, ['found' => true, 'data' => $data], 1800);

            return $data;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Fetches product metadata from the configured Product Data API (default: data.addlivetag.com) with 30-min cache.
     *
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd: ?int
     * }|null
     */
    private function fetchFromDataApi(string $country, string $itemId, AppSetting $settings): ?array
    {
        if (! ctype_digit($itemId)) {
            return null;
        }

        $cacheKey = "shopee.data_api.item.v1.{$country}.{$itemId}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached['found'] ? $cached['data'] : null;
        }

        $result = $this->requestDataApi($country, $itemId, $settings);
        if ($result['ok'] && $result['data'] !== null) {
            Cache::put($cacheKey, ['found' => true, 'data' => $result['data']], 1800);

            return $result['data'];
        }

        // Only cache clean "not found" 200 responses briefly; never cache transient 429/5xx network errors.
        if ($result['http_status'] === 200) {
            Cache::put($cacheKey, ['found' => false, 'data' => null], 300);
        }

        return null;
    }

    /**
     * @return array{
     *   ok: bool,
     *   data: ?array{
     *     product_name: ?string,
     *     product_image: ?string,
     *     product_price_vnd: ?int,
     *     product_rating: ?float,
     *     product_sales: ?int,
     *     shop_name: ?string,
     *     estimated_commission_rate: ?float,
     *     estimated_commission_vnd: ?int
     *   },
     *   error: ?string,
     *   http_status: ?int
     * }
     */
    private function requestDataApi(string $country, string $itemId, AppSetting $settings): array
    {
        $endpoint = $settings->effectiveShopeeDataApiUrl();
        $apiKey = $settings->effectiveShopeeDataApiKey();

        $parts = parse_url($endpoint);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($scheme !== 'https' && $scheme !== 'http') || $host === '') {
            return ['ok' => false, 'data' => null, 'error' => 'URL Shopee Data API không hợp lệ.', 'http_status' => null];
        }

        if ($host === 'data.addlivetag.com' && $country !== 'vn') {
            return ['ok' => false, 'data' => null, 'error' => 'data.addlivetag.com chỉ hỗ trợ sản phẩm Shopee Việt Nam.', 'http_status' => null];
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders([
                    'X-API-Key' => $apiKey,
                ])
                ->get($endpoint, [
                    'item_id' => $itemId,
                ]);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'data' => null,
                'error' => 'Không kết nối được Data API: '.$e->getMessage(),
                'http_status' => null,
            ];
        }

        $status = $response->status();
        $json = $response->json();

        if ($response->failed()) {
            $apiMsg = is_array($json) ? ($json['message'] ?? $json['error'] ?? null) : null;
            $fallbackMsg = match ($status) {
                401, 403 => 'API Key không hợp lệ hoặc đã hết hạn (HTTP '.$status.').',
                429 => 'Đã vượt giới hạn gọi API tạm thời (HTTP 429).',
                default => "Data API trả về lỗi HTTP {$status}.",
            };

            return [
                'ok' => false,
                'data' => null,
                'error' => is_string($apiMsg) && trim($apiMsg) !== '' ? trim($apiMsg) : $fallbackMsg,
                'http_status' => $status,
            ];
        }

        if (! is_array($json)) {
            return ['ok' => false, 'data' => null, 'error' => 'Data API không trả về JSON hợp lệ.', 'http_status' => $status];
        }

        if (isset($json['status']) && in_array(strtolower((string) $json['status']), ['error', 'fail', 'failed'], true)) {
            return [
                'ok' => false,
                'data' => null,
                'error' => trim((string) ($json['message'] ?? $json['error'] ?? 'Data API trả về trạng thái lỗi.')),
                'http_status' => $status,
            ];
        }

        if (isset($json['code']) && is_numeric($json['code']) && ! in_array((int) $json['code'], [0, 200], true)) {
            return [
                'ok' => false,
                'data' => null,
                'error' => trim((string) ($json['message'] ?? $json['error'] ?? 'Data API trả về mã lỗi '.$json['code'].'.')),
                'http_status' => $status,
            ];
        }

        $node = null;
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
            $node = isset($node[0]) && is_array($node[0]) ? $node[0] : [];
        }

        $parsed = $this->parseDataApiNode($node);
        if ($parsed === null) {
            return [
                'ok' => false,
                'data' => null,
                'error' => 'Không tìm thấy tên/giá sản phẩm trong phản hồi từ Data API.',
                'http_status' => $status,
            ];
        }

        return [
            'ok' => true,
            'data' => $parsed,
            'error' => null,
            'http_status' => $status,
        ];
    }

    /**
     * Defensively parses product fields from data.addlivetag.com (`productInfo`) or compatible JSON APIs.
     *
     * @param  array<string, mixed>  $node
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd: ?int
     * }|null
     */
    private function parseDataApiNode(array $node): ?array
    {
        $productName = $this->firstNonEmptyString($node, ['productName', 'product_name', 'title', 'name', 'item_name'], 500);
        $shopName = $this->firstNonEmptyString($node, ['shopName', 'shop_name', 'sellerName', 'seller_name'], 255);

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

        $hubRate = $node['commissionRate'] ?? null;
        $usesHubContract = is_bool($node['stale'] ?? null) && is_string($node['updatedAt'] ?? null)
            && in_array($node['dataSource'] ?? null, ['cache', 'db', 'open_api', 'slug'], true);
        $commPercent = $usesHubContract && is_numeric($hubRate) && $hubRate >= 0 && $hubRate <= 100
            ? round((float) $hubRate, 2)
            : null;
        foreach ($commPercent === null ? ['totalRatePercent', 'commissionRatePercent', 'commission_rate', 'commissionRate'] : [] as $rateKey) {
            if (isset($node[$rateKey]) && is_numeric($node[$rateKey]) && (float) $node[$rateKey] > 0) {
                $val = (float) $node[$rateKey];
                $commPercent = $val <= 1 ? round($val * 100, 2) : round($val, 2);
                break;
            }
        }
        if ($commPercent === null && (isset($node['sellerRatePercent']) || isset($node['shopeeRatePercent']))) {
            $sumRate = (is_numeric($node['sellerRatePercent'] ?? null) ? (float) $node['sellerRatePercent'] : 0.0)
                + (is_numeric($node['shopeeRatePercent'] ?? null) ? (float) $node['shopeeRatePercent'] : 0.0);
            if ($sumRate > 0) {
                $commPercent = round($sumRate, 2);
            }
        }

        $commVnd = null;
        foreach (['commission', 'commissionVnd', 'commission_vnd', 'estimatedCommission'] as $commKey) {
            if (isset($node[$commKey]) && is_numeric($node[$commKey]) && (float) $node[$commKey] > 0) {
                $commVnd = (int) round((float) $node[$commKey]);
                break;
            }
        }
        if ($commVnd === null && (isset($node['sellerComFinal']) || isset($node['shopeeComFinal']))) {
            $sumCom = (is_numeric($node['sellerComFinal'] ?? null) ? (float) $node['sellerComFinal'] : 0.0)
                + (is_numeric($node['shopeeComFinal'] ?? null) ? (float) $node['shopeeComFinal'] : 0.0);
            if ($sumCom > 0) {
                $commVnd = (int) round($sumCom);
            }
        }

        if ($productName === null && $priceVnd === null && $productImage === null) {
            return null;
        }

        return [
            'product_name' => $productName,
            'product_image' => $productImage,
            'product_price_vnd' => $priceVnd,
            'product_rating' => $rating,
            'product_sales' => $sales,
            'shop_name' => $shopName,
            'estimated_commission_rate' => $commPercent,
            'estimated_commission_vnd' => $commVnd,
        ];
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

    private function normalizeImageUrl(mixed $raw): ?string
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

        // Support bare Shopee CDN image hashes returned by some data APIs (e.g. vn-11134207-7r98o-...).
        if (! str_contains($trimmed, '..') && preg_match('/^[A-Za-z0-9._-]{8,120}$/', $trimmed)) {
            return 'https://cf.shopee.vn/file/'.$trimmed;
        }

        return null;
    }
}

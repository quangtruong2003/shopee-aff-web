<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Support\ShopeeOfferDiagnostics;
use App\Support\ShopeeOfferMissReason as Miss;
use App\Support\ShopeeOfferMissStage as Stage;
use App\Support\ShopeeOfferObservation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShopeeProductMetadataService
{
    public function __construct(
        private readonly AddLiveTagClient $addLiveTag,
        private readonly ShopeeProductOfferService $offers,
    ) {}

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
     * Resolves metadata using a clean 3-tier priority chain:
     *  1. Official Shopee Affiliate Open API (`productOfferV2`) when AppId & Secret are configured (cached 30 min).
     *  2. AddLiveTag Product Data API (`data.addlivetag.com/product-data/product-data.php`) when API Key is configured (cached 30 min).
     *  3. Decoded URL slug / app share text fallback (instant, zero outbound HTTP).
     *
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   category_name: ?string,
     *   cat_id: ?int,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd: ?int,
     *   seller_rate_percent: ?float,
     *   shopee_rate_percent: ?float,
     *   seller_com_vnd: ?int,
     *   shopee_com_vnd: ?int,
     *   is_xtra: bool,
     *   is_capped: bool,
     *   price_statistics: ?array<string, mixed>,
     *   data_source: ?string,
     *   data_warning: ?string,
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
        bool $cachedAccountOfferOnly = false,
        ?ShopeeOfferObservation $observation = null,
    ): array {
        $fallbackName = $slugName ?: $this->extractNameFromShareText($rawInput);

        $base = [
            'product_name' => $fallbackName,
            'product_image' => null,
            'product_price_vnd' => null,
            'product_rating' => null,
            'product_sales' => null,
            'shop_name' => null,
            'category_name' => null,
            'cat_id' => null,
            'estimated_commission_rate' => null,
            'estimated_commission_vnd' => null,
            'seller_rate_percent' => null,
            'shopee_rate_percent' => null,
            'seller_com_vnd' => null,
            'shopee_com_vnd' => null,
            'is_xtra' => false,
            'is_capped' => false,
            'price_statistics' => null,
            'data_source' => null,
            'data_warning' => null,
            'estimated_cashback_vnd' => null,
            'metadata_source' => $fallbackName !== null ? 'slug' : 'id_only',
        ];

        $settings = AppSetting::current();
        $apiFailure = null;

        if ($country === 'vn') {
            $offer = $observation === null
                ? $this->offers->find($settings, $shopId, $itemId, cacheOnly: $cachedAccountOfferOnly)
                : $this->offers->find($settings, $shopId, $itemId, cacheOnly: $cachedAccountOfferOnly, observation: $observation);
            if ($offer !== null) {
                if ($observation !== null) {
                    $observation->verified = true;
                    $observation->capVnd = $offer['cap_vnd'] ?? null;
                    $observation->affiliateMasked = ShopeeOfferObservation::maskAffiliateId($offer['account'] ?? null);
                }

                return $this->buildResolvedPayload($offer + $base, $fallbackName, $userCashbackRate, $offer['data_source']);
            }
        }

        if ($settings->isShopeeOpenApiConfigured()) {
            $openApiData = $this->fetchFromOpenApi($country, $itemId, $settings);
            if ($openApiData !== null) {
                if ($country === 'vn' && ! $cachedAccountOfferOnly) {
                    ShopeeOfferDiagnostics::record(Stage::Metadata, Miss::ReferenceOpenApi);
                }

                return $this->buildResolvedPayload($openApiData + $base, $fallbackName, $userCashbackRate, 'open_api');
            }
            $apiFailure = ['provider' => 'open_api', 'http_status' => null];
        }

        if ($settings->isShopeeDataApiConfigured() && $this->supportsDataApiForCountry($country, $settings)) {
            $dataApiResult = $this->addLiveTag->getProductData($itemId, $settings);
            if ($dataApiResult['ok'] && is_array($dataApiResult['data'])) {
                if ($country === 'vn' && ! $cachedAccountOfferOnly) {
                    ShopeeOfferDiagnostics::record(Stage::Metadata, Miss::ReferenceDataApi);
                }

                return $this->buildResolvedPayload(
                    $this->mapAddLiveTagData($dataApiResult['data']) + $base,
                    $fallbackName,
                    $userCashbackRate,
                    'data_api',
                );
            }
            $apiFailure = [
                'provider' => 'data_api',
                'http_status' => $dataApiResult['http_status'] ?? null,
                'error' => $dataApiResult['error'] ?? null,
            ];
        }

        if ($apiFailure !== null) {
            if ($observation === null) {
                Log::warning('Shopee product metadata API unavailable.', [
                    'country' => $country,
                    'item_id' => $itemId,
                    ...$apiFailure,
                ]);
            }
            $base['data_warning'] = 'Tạm thời chưa lấy được dữ liệu giá, vui lòng thử lại sau ít phút.';
        }

        if ($country === 'vn' && ! $cachedAccountOfferOnly) {
            ShopeeOfferDiagnostics::record(Stage::Metadata, Miss::ReferenceUnavailable);
        }

        return $this->buildResolvedPayload($base, $fallbackName, $userCashbackRate, $base['metadata_source']);
    }

    /**
     * Pre-warms product-data cache in a single Batch API request for bulk conversion workflows.
     *
     * @param  array<int, string>  $itemIds
     */
    public function prewarmBatchCache(array $itemIds, ?AppSetting $settings = null): void
    {
        $settings ??= AppSetting::current();
        if (app(ShopeePortalApiClient::class)->available($settings)) {
            return;
        }
        if (! $settings->isShopeeDataApiConfigured() || $settings->isShopeeOpenApiConfigured()) {
            return;
        }

        $uniqueIds = array_values(array_unique(array_filter($itemIds, static fn (string $id): bool => ctype_digit($id))));
        if (count($uniqueIds) < 2) {
            return;
        }

        $batch = $this->addLiveTag->getProductDataBatch($uniqueIds, [], $settings);
        if (! $batch['ok']) {
            return;
        }

        $endpoint = $settings->effectiveShopeeDataApiUrl();
        $baseRate = $settings->effectiveShopeeDataApiBaseRate();
        $capVnd = $settings->effectiveShopeeDataApiCapVnd();

        foreach ($batch['products'] as $entry) {
            $itemId = $entry['item_id'] ?? null;
            if (! is_string($itemId) || ! ctype_digit($itemId) || ! is_array($entry['product'] ?? null)) {
                continue;
            }
            if (! in_array($entry['status'] ?? '', ['success', 'stale'], true)) {
                continue;
            }

            $cacheKey = sprintf(
                'addlivetag.product.v2.%s.%s.%s.%s',
                md5($endpoint),
                $itemId,
                $baseRate !== null ? (string) $baseRate : 'auto',
                $capVnd !== null ? (string) $capVnd : 'auto',
            );

            $product = $entry['product'];
            if ($entry['status'] === 'stale') {
                $product['stale'] = true;
            }
            Cache::put($cacheKey, [
                'ok' => true,
                'data' => $product,
                'error' => null,
                'warning' => $entry['product']['warning'] ?? null,
                'http_status' => 200,
            ], AddLiveTagClient::productCacheSeconds($product));
        }
    }

    /**
     * Live connection test for AddLiveTag Product Data API (bypasses cache).
     *
     * @return array{
     *   ok: bool,
     *   message: string,
     *   http_status: ?int,
     *   data: ?array<string, mixed>
     * }
     */
    public function testDataApiConnection(?string $sampleItemId = null, ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current(fresh: true);

        if (! $settings->isShopeeDataApiConfigured()) {
            return [
                'ok' => false,
                'message' => 'Chưa nhập AddLiveTag API Key trong Cài đặt hệ thống.',
                'http_status' => null,
                'data' => null,
            ];
        }

        $cleanItemId = preg_replace('/\D+/', '', (string) ($sampleItemId ?? '')) ?? '';
        if ($cleanItemId === '') {
            $cleanItemId = $settings->effectiveShopeeProbeItemId();
        }

        $result = $this->addLiveTag->getProductData($cleanItemId, $settings, bypassCache: true);
        if (! $result['ok'] || ! is_array($result['data'])) {
            return [
                'ok' => false,
                'message' => $result['error'] ?? 'API không trả về thông tin sản phẩm.',
                'http_status' => $result['http_status'],
                'data' => null,
            ];
        }

        return [
            'ok' => true,
            'message' => 'Kết nối AddLiveTag Product Data API thành công.',
            'http_status' => $result['http_status'],
            'data' => $this->mapAddLiveTagData($result['data']),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapAddLiveTagData(array $raw): array
    {
        return [
            'product_name' => $raw['product_name'] ?? null,
            'product_image' => $raw['product_image'] ?? null,
            'product_price_vnd' => $raw['product_price_vnd'] ?? null,
            'product_rating' => $raw['product_rating'] ?? null,
            'product_sales' => $raw['product_sales'] ?? null,
            'shop_name' => $raw['shop_name'] ?? null,
            'category_name' => $raw['cat_name'] ?? null,
            'cat_id' => $raw['cat_id'] ?? null,
            'estimated_commission_rate' => $raw['estimated_commission_rate'] ?? null,
            'estimated_commission_vnd' => $raw['estimated_commission_vnd'] ?? null,
            'seller_rate_percent' => $raw['seller_rate_percent'] ?? null,
            'shopee_rate_percent' => $raw['shopee_rate_percent'] ?? null,
            'seller_com_vnd' => $raw['seller_com_vnd'] ?? null,
            'shopee_com_vnd' => $raw['shopee_com_vnd'] ?? null,
            'is_xtra' => (bool) ($raw['is_xtra'] ?? false),
            'is_capped' => (bool) ($raw['is_capped'] ?? false),
            'price_statistics' => $raw['price_statistics'] ?? null,
            'data_source' => $raw['data_source'] ?? null,
            'data_warning' => AddLiveTagClient::isStaleProduct($raw)
                ? 'Giá và tiền hoàn đang dựa trên lần cập nhật trước. Bạn có thể thử lại sau 1 phút.'
                : ($raw['warning'] ?? null),
        ];
    }

    private function supportsDataApiForCountry(string $country, AppSetting $settings): bool
    {
        $host = strtolower((string) parse_url($settings->effectiveShopeeDataApiUrl(), PHP_URL_HOST));
        if ($host === 'data.addlivetag.com' && $country !== 'vn') {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $apiData
     * @return array{
     *   product_name: ?string,
     *   product_image: ?string,
     *   product_price_vnd: ?int,
     *   product_rating: ?float,
     *   product_sales: ?int,
     *   shop_name: ?string,
     *   category_name: ?string,
     *   cat_id: ?int,
     *   estimated_commission_rate: ?float,
     *   estimated_commission_vnd: ?int,
     *   seller_rate_percent: ?float,
     *   shopee_rate_percent: ?float,
     *   seller_com_vnd: ?int,
     *   shopee_com_vnd: ?int,
     *   is_xtra: bool,
     *   is_capped: bool,
     *   price_statistics: ?array<string, mixed>,
     *   data_source: ?string,
     *   data_warning: ?string,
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
        if ($userCashbackRate >= 0) {
            if ($commVnd !== null && $commVnd >= 0) {
                $estimatedCashback = (int) floor($commVnd * $userCashbackRate / 100);
            } elseif ($priceVnd !== null && $priceVnd > 0 && $commRate !== null && $commRate >= 0) {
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
            'category_name' => $apiData['category_name'] ?? null,
            'cat_id' => $apiData['cat_id'] ?? null,
            'estimated_commission_rate' => $commRate,
            'estimated_commission_vnd' => $commVnd,
            'seller_rate_percent' => $apiData['seller_rate_percent'] ?? null,
            'shopee_rate_percent' => $apiData['shopee_rate_percent'] ?? null,
            'seller_com_vnd' => $apiData['seller_com_vnd'] ?? null,
            'shopee_com_vnd' => $apiData['shopee_com_vnd'] ?? null,
            'is_xtra' => (bool) ($apiData['is_xtra'] ?? false),
            'is_capped' => (bool) ($apiData['is_capped'] ?? false),
            'price_statistics' => $apiData['price_statistics'] ?? null,
            'data_source' => $apiData['data_source'] ?? null,
            'data_warning' => $apiData['data_warning'] ?? null,
            'estimated_cashback_vnd' => $estimatedCashback,
            'metadata_source' => $source,
        ];
    }

    /**
     * Calls official Shopee Affiliate GraphQL Open API `productOfferV2` with SHA256 signature.
     *
     * @return array<string, mixed>|null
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
            $response = Http::connectTimeout(3)
                ->timeout(4)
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
                $commPercent = $val > 0 && $val <= 1 ? round($val * 100, 2) : round($val, 2);
            }

            $data = [
                'product_name' => isset($node['productName']) && trim((string) $node['productName']) !== ''
                    ? mb_substr(trim((string) $node['productName']), 0, 500)
                    : null,
                'product_image' => $this->addLiveTag->normalizeImageUrl($node['imageUrl'] ?? null),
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

            Cache::put($cacheKey, ['found' => true, 'data' => $data], $settings->effectiveShopeeOpenApiCacheTtlSeconds());

            return $data;
        } catch (Throwable) {
            return null;
        }
    }
}

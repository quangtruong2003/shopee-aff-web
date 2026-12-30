<?php

namespace App\Services;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * First-party Shopee Affiliate portal API client.
 *
 * Query endpoints are called on the fixed portal origin with the active session cookie and CSRF
 * token. The product-offer endpoints are protected by Shopee's browser SDK signature and are
 * therefore executed inside the authenticated LG Chromium session instead of direct REST.
 */
class ShopeePortalApiClient
{
    private const LG_PORTAL_BASE_URL = 'http://127.0.0.1:8767';

    public function __construct(
        private readonly ShopeePortalShortlinkClient $portal,
        private readonly ShopeeBrowserShortlinkClient $worker,
    ) {}

    public function available(?AppSetting $settings = null): bool
    {
        $settings ??= AppSetting::current();
        $meta = $settings->shopeePortalCookieMeta();

        return $this->portal->configured($settings)
            && $this->portal->enabled($settings)
            && $meta['status'] === 'ready';
    }

    public function workerAvailable(): bool
    {
        return $this->worker->localLgConsoleToken() !== '';
    }

    /**
     * Shop offer list (shopOfferV2).
     *
     * @return array{ok: bool, status: string, http_status: ?int, items: array<int, array<string, mixed>>, data: ?array<string, mixed>, page: int, limit: int, has_next_page: bool, count: int, error: ?string, error_code: ?string}
     */
    public function shopOffers(array $params = []): array
    {
        $query = [
            'page_offset' => max(0, (int) ($params['page_offset'] ?? 0)),
            'page_limit' => max(1, min(50, (int) ($params['page_limit'] ?? 20))),
            'sort_type' => max(1, min(20, (int) ($params['sort_type'] ?? 1))),
        ];
        if (! empty($params['keyword'])) {
            $query['keyword'] = mb_substr(trim((string) $params['keyword']), 0, 120);
        }
        if (isset($params['shop_type']) && is_numeric($params['shop_type'])) {
            $query['shop_type'] = (int) $params['shop_type'];
        }

        $result = $this->portal->portalApiRequest('GET', '/api/v3/offer/shop/list', $query, '/offer/shop_offer');
        if (! $result['ok']) {
            return $this->listFailure($result, (int) $query['page_offset'], (int) $query['page_limit']);
        }

        $data = $result['data'] ?? [];
        $items = array_values(array_filter(array_map(
            fn (mixed $row): ?array => is_array($row) ? $this->normalizeShopOffer($row) : null,
            is_array($data['list'] ?? null) ? $data['list'] : [],
        )));

        return [
            ...$result,
            'items' => $items,
            'data' => $data,
            'page' => (int) (($data['page_offset'] ?? $query['page_offset']) / max(1, (int) $query['page_limit'])) + 1,
            'limit' => (int) $query['page_limit'],
            'has_next_page' => (bool) ($data['has_more'] ?? false),
            'count' => count($items),
        ];
    }

    /** @return array<string, mixed> */
    public function shopOffer(string $shopId): array
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $shopId) !== 1) {
            return $this->invalidInput();
        }

        $result = $this->portal->portalApiRequest('GET', '/api/v3/offer/shop', ['shop_id' => $shopId], '/offer/shop_offer');
        $result['item'] = $result['ok'] && is_array($result['data'] ?? null) ? $this->normalizeShopOffer($result['data']) : null;

        return $result;
    }

    /**
     * Shopee campaign offer list (shopeeOfferV2).
     *
     * @return array{ok: bool, status: string, http_status: ?int, items: array<int, array<string, mixed>>, data: ?array<string, mixed>, page: int, limit: int, has_next_page: bool, count: int, error: ?string, error_code: ?string}
     */
    public function shopeeOffers(array $params = []): array
    {
        $query = [
            'page_offset' => max(0, (int) ($params['page_offset'] ?? 0)),
            'page_limit' => max(1, min(50, (int) ($params['page_limit'] ?? 20))),
            'sort_type' => max(1, min(20, (int) ($params['sort_type'] ?? 1))),
        ];
        if (! empty($params['keyword'])) {
            $query['keyword'] = mb_substr(trim((string) $params['keyword']), 0, 120);
        }

        $result = $this->portal->portalApiRequest('GET', '/api/v3/offer/campaign/list', $query, '/offer/shopee_offer');
        if (! $result['ok']) {
            return $this->listFailure($result, (int) $query['page_offset'], (int) $query['page_limit']);
        }

        $data = $result['data'] ?? [];
        $items = array_values(array_filter(array_map(
            fn (mixed $row): ?array => is_array($row) ? $this->normalizeCampaignOffer($row) : null,
            is_array($data['list'] ?? null) ? $data['list'] : [],
        )));

        return [
            ...$result,
            'items' => $items,
            'data' => $data,
            'page' => (int) (($data['page_offset'] ?? $query['page_offset']) / max(1, (int) $query['page_limit'])) + 1,
            'limit' => (int) $query['page_limit'],
            'has_next_page' => (bool) ($data['has_more'] ?? false),
            'count' => count($items),
        ];
    }

    /** @return array<string, mixed> */
    public function shopeeOffer(string|int $type, string $id): array
    {
        $type = is_int($type) ? (string) $type : strtolower(trim($type));
        $typeValid = ctype_digit($type) || preg_match('/^[a-z_]{1,20}$/D', $type) === 1;
        if (! $typeValid || preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1) {
            return $this->invalidInput();
        }

        return $this->portal->portalApiRequest(
            'GET',
            '/api/v3/offer/campaign',
            ['type' => $type, 'id' => $id],
            '/offer/shopee_offer',
        );
    }

    /**
     * Product offer list (productOfferV2), executed inside the signed LG Chromium product-offer page.
     *
     * @return array{ok: bool, status: string, http_status: ?int, items: array<int, array<string, mixed>>, data: ?array<string, mixed>, page: int, limit: int, has_next_page: bool, count: int, error: ?string, error_code: ?string}
     */
    public function productOffers(array $params = []): array
    {
        $listType = max(0, min(20, (int) ($params['list_type'] ?? 0)));
        $sortType = max(1, min(20, (int) ($params['sort_type'] ?? 1)));
        $pageOffset = max(0, (int) ($params['page_offset'] ?? 0));
        $pageLimit = max(1, min(50, (int) ($params['page_limit'] ?? 20)));
        $keyword = isset($params['keyword']) ? mb_substr(trim((string) $params['keyword']), 0, 120) : '';

        $job = [
            'affiliate_id' => $this->activeAffiliateId(),
            'list_type' => $listType,
            'sort_type' => $sortType,
            'page_offset' => $pageOffset,
            'page_limit' => $pageLimit,
        ];
        if ($keyword !== '') {
            $job['keyword'] = $keyword;
        }
        if (isset($params['match_type']) && is_numeric($params['match_type']) && ! empty($params['match_id'])) {
            $job['match_type'] = (int) $params['match_type'];
            $job['match_id'] = mb_substr(trim((string) $params['match_id']), 0, 40);
        }
        foreach (['filter_types', 'filter_shop_types'] as $filterKey) {
            if (isset($params[$filterKey]) && is_array($params[$filterKey])) {
                $job[$filterKey] = array_slice(array_values(array_filter($params[$filterKey], 'is_scalar')), 0, 20);
            }
        }

        $result = $this->lgWorkerProductOffers($job);
        if (! $result['ok']) {
            return $this->listFailure($result, $pageOffset, $pageLimit);
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $items = array_values(array_filter(array_map(
            fn (mixed $row): ?array => is_array($row) ? $this->normalizeProductOffer($row) : null,
            is_array($data['list'] ?? null) ? $data['list'] : [],
        )));

        return [
            'ok' => true,
            'status' => 'ready',
            'http_status' => $result['http_status'] ?? 200,
            'error' => null,
            'error_code' => null,
            'items' => $items,
            'data' => $data,
            'page' => (int) (($data['page_offset'] ?? $pageOffset) / max(1, $pageLimit)) + 1,
            'limit' => (int) ($data['page_limit'] ?? $pageLimit),
            'has_next_page' => (bool) ($data['has_more'] ?? false),
            'count' => count($items),
        ];
    }

    /** @return array<string, mixed> */
    public function productOffer(string $itemId): array
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $itemId) !== 1) {
            return $this->invalidInput();
        }

        $result = $this->lgWorkerProductOffers([
            'affiliate_id' => $this->activeAffiliateId(),
            'item_ids' => [$itemId],
        ]);
        $offer = $result['ok'] ? ($result['data']['offers'][0] ?? null) : null;

        return [
            ...$result,
            'data' => is_array($offer) ? $offer : null,
            'item' => is_array($offer) ? $this->normalizeProductOffer($offer) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function conversionReport(array $params = []): array
    {
        $query = $this->reportWindow($params, ['purchase_time_s', 'purchase_time_e']);
        $query['page_num'] = max(1, (int) ($params['page_num'] ?? 1));
        $query['page_size'] = max(1, min(500, (int) ($params['page_size'] ?? 50)));
        $query['version'] = 1;

        return $this->portal->portalApiRequest('GET', '/api/v3/report/list', $query, '/report/conversion_report');
    }

    /** @return array<string, mixed> */
    public function validatedReport(array $params = []): array
    {
        $query = $this->reportWindow($params, ['start_time', 'end_time']);
        $query['page_num'] = max(1, (int) ($params['page_num'] ?? 1));
        $query['page_size'] = max(1, min(500, (int) ($params['page_size'] ?? 50)));

        return $this->portal->portalApiRequest('GET', '/api/v3/report/validation_detail/v2', $query, '/report/conversion_report');
    }

    /** @return array<string, mixed> */
    public function listItemFeeds(array $params = []): array
    {
        $query = [
            'page_num' => max(1, (int) ($params['page_num'] ?? 1)),
            'page_size' => max(1, min(100, (int) ($params['page_size'] ?? 20))),
        ];

        return $this->portal->portalApiRequest('GET', '/api/v1/datafeed/list', $query, '/creative/product_feed');
    }

    /**
     * Fetches the download links for a product feed snapshot (getItemFeedData).
     *
     * @return array<string, mixed>
     */
    public function getItemFeedData(string $datafeedId, array $params = []): array
    {
        $datafeedId = trim($datafeedId);
        if (preg_match('/^[A-Za-z0-9_.-]{1,160}$/D', $datafeedId) !== 1) {
            return $this->invalidInput();
        }

        $result = $this->portal->portalApiRequest(
            'GET',
            '/api/v1/datafeed/link',
            ['datafeed_id' => $datafeedId],
            '/creative/product_feed',
        );
        if ($result['ok'] && is_array($result['data'] ?? null)) {
            $result['links'] = $result['data']['link'] ?? $result['data']['links'] ?? [];
            $result['amount'] = (int) ($result['data']['amount'] ?? 0);
        } else {
            $result['links'] = [];
            $result['amount'] = 0;
        }

        return $result;
    }

    /**
     * Generates one affiliate short link through the non-SAP link conversion endpoint.
     *
     * @return array<string, mixed>
     */
    public function generateShortLink(string $link, array $subIds = [], ?string $extInfo = null): array
    {
        if (! $this->isShopeeLink($link)) {
            return $this->invalidInput();
        }

        $payload = [
            'link' => $link,
            'sub_ids' => $this->normalizeSubIds($subIds),
            'sub_client_channel' => 'website',
        ];
        if (is_string($extInfo) && trim($extInfo) !== '') {
            $payload['ext_info'] = mb_substr(trim($extInfo), 0, 200);
        }

        $result = $this->portal->portalApiRequest('POST', '/api/v3/link/conversion', $payload, '/offer/custom_link');
        $data = $result['ok'] && is_array($result['data'] ?? null) ? $result['data'] : null;
        $result['short_link'] = is_array($data) && is_string($data['link'] ?? null) ? trim($data['link']) : null;
        $result['long_link'] = is_array($data) && is_string($data['long_link'] ?? null) ? trim($data['long_link']) : null;

        return $result;
    }

    /**
     * Generates multiple affiliate short links through the non-SAP batch conversion endpoint.
     *
     * @param  array<int, string>  $links
     * @return array<string, mixed>
     */
    public function generateBatchShortLink(array $links, array $subIds = [], ?string $extInfo = null): array
    {
        $clean = [];
        foreach (array_slice($links, 0, 50) as $link) {
            if (! is_string($link) || ! $this->isShopeeLink($link)) {
                return $this->invalidInput();
            }
            $clean[] = trim($link);
        }
        if ($clean === []) {
            return $this->invalidInput();
        }

        $payload = [
            'links' => $clean,
            'sub_ids' => $this->normalizeSubIds($subIds),
            'sub_client_channel' => 'website',
        ];
        if (is_string($extInfo) && trim($extInfo) !== '') {
            $payload['ext_info'] = mb_substr(trim($extInfo), 0, 200);
        }

        $result = $this->portal->portalApiRequest('POST', '/api/v3/link/affiliate/batch/conversion', $payload, '/offer/custom_link');
        if ($result['ok']) {
            $result['items'] = $this->mapBatchShortRows(
                is_array($result['data'] ?? null) ? $result['data'] : [],
                $clean,
            );

            return $result;
        }

        // The bundle also exposes this legacy batch route, but it can be absent on some
        // deployments; fall back to the unit conversion endpoint instead of failing the batch.
        if (($result['error_code'] ?? null) !== 'shopee_code_404'
            && ! str_contains(strtolower((string) ($result['error'] ?? '')), 'cannot post')) {
            $result['items'] = [];

            return $result;
        }

        $items = [];
        $firstFailure = null;
        foreach ($clean as $index => $link) {
            $single = $this->generateShortLink($link, $payload['sub_ids'], $extInfo);
            if (! $single['ok'] || ! is_string($single['short_link'] ?? null) || $single['short_link'] === '') {
                $firstFailure ??= $single;
                $items[] = [
                    'index' => $index,
                    'original_url' => $link,
                    'short_url' => null,
                    'error' => (string) ($single['error'] ?? 'Không tạo được link rút gọn.'),
                ];

                continue;
            }
            $items[] = [
                'index' => $index,
                'original_url' => $link,
                'short_url' => $single['short_link'],
            ];
        }

        $successful = array_filter($items, static fn (array $item): bool => is_string($item['short_url'] ?? null));
        if ($successful === []) {
            return [
                ...($firstFailure ?? $result),
                'ok' => false,
                'items' => [],
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'http_status' => $firstFailure['http_status'] ?? 200,
            'code' => 0,
            'data' => $items,
            'error' => null,
            'error_code' => null,
            'items' => $items,
        ];
    }

    /**
     * AddLiveTag-shaped offers feed used by existing Deals/Telegram/admin consumers.
     *
     * @return array<string, mixed>
     */
    public function offersFeed(string $kind, array $params = []): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = max(1, min(50, (int) ($params['limit'] ?? 18)));
        $sortType = max(1, (int) ($params['sortType'] ?? 1));
        $keyword = trim((string) ($params['keyword'] ?? ''));
        $shopId = isset($params['shopId']) && is_numeric($params['shopId']) ? (int) $params['shopId'] : null;

        $query = [
            'page_offset' => ($page - 1) * $limit,
            'page_limit' => $limit,
            'sort_type' => $sortType,
        ];
        if ($keyword !== '') {
            $query['keyword'] = mb_substr($keyword, 0, 120);
        }

        $result = match ($kind) {
            'shopee' => $this->shopeeOffers($query),
            'shop' => $this->shopOffers($query),
            'shop_products' => $shopId !== null && $shopId > 0
                ? $this->productOffers($query + ['list_type' => 5, 'match_type' => 1, 'match_id' => (string) $shopId])
                : $this->invalidInput(),
            default => $this->productOffers($query),
        };

        return [
            'ok' => (bool) $result['ok'],
            'items' => $result['items'] ?? [],
            'page' => $result['page'] ?? $page,
            'limit' => $result['limit'] ?? $limit,
            'has_next_page' => (bool) ($result['has_next_page'] ?? false),
            'count' => count($result['items'] ?? []),
            'shop_id' => $shopId,
            'shop_name' => null,
            'data_source' => 'shopee_portal',
            'stale' => false,
            'warning' => null,
            'error' => $result['error'] ?? null,
            'http_status' => $result['http_status'] ?? null,
        ];
    }

    /**
     * @return array{ok: bool, status: string, http_status: ?int, code: ?int, data: ?array<string, mixed>, error: ?string, error_code: ?string}
     */
    private function lgWorkerProductOffers(array $job): array
    {
        $affiliateId = (string) ($job['affiliate_id'] ?? '');
        if (preg_match('/^[0-9]{5,20}$/D', $affiliateId) !== 1) {
            return $this->invalidInput();
        }

        $token = $this->worker->localLgConsoleToken();
        if ($token === '') {
            return $this->portalApiFailure('worker_unconfigured', 'Chưa cấu hình LG Shopee Browser Worker.');
        }

        try {
            $response = Http::acceptJson()
                ->withToken($token)
                ->withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(30)
                ->post(self::LG_PORTAL_BASE_URL.'/v1/product-offers', $job);
        } catch (Throwable) {
            return $this->portalApiFailure('network_error', 'Không kết nối được tới LG Shopee Browser Worker.');
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || ($json['ok'] ?? false) !== true) {
            $code = is_array($json) && is_string($json['error_code'] ?? null)
                ? $json['error_code']
                : 'worker_error';

            return [
                'ok' => false,
                'status' => $code,
                'http_status' => $response->status(),
                'code' => null,
                'data' => null,
                'error' => $code,
                'error_code' => $code,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'http_status' => $response->status(),
            'code' => 0,
            'data' => isset($job['item_ids'][0]) ? ['offers' => $json['offers'] ?? []] : ($json['search'] ?? []),
            'error' => null,
            'error_code' => null,
        ];
    }

    private function activeAffiliateId(): string
    {
        $settings = AppSetting::current();

        return (string) (AffiliateAccount::active()?->affiliate_id ?? $settings->effectiveShopeeFallbackAffiliateId() ?? '');
    }

    /** @return array<string, mixed> */
    private function normalizeProductOffer(array $item): ?array
    {
        $card = is_array($item['batch_item_for_item_card_full'] ?? null) ? $item['batch_item_for_item_card_full'] : [];
        $itemId = $this->firstIdentifier([$item['item_id'] ?? null, $card['itemid'] ?? null]);
        $shopId = $this->firstIdentifier([$card['shopid'] ?? null, $card['shop_id'] ?? null]);
        if ($itemId === null) {
            return null;
        }

        $image = OrderImageResolver::sanitizeUrl(is_string($card['image'] ?? null) ? $card['image'] : null);
        $name = is_string($card['name'] ?? null) ? trim($card['name']) : '';
        if ($name === '') {
            $name = is_string($item['item_name'] ?? null) ? trim($item['item_name']) : '';
        }

        $rate = max(
            0.0,
            $this->parsePercent($item['max_commission_rate'] ?? null) ?? 0.0,
            $this->parsePercent($item['default_commission_rate'] ?? null) ?? 0.0,
        );
        if ($rate <= 0.0) {
            $rate = $this->parsePercent($item['commission_rate'] ?? null) ?? 0.0;
        }

        $price = is_numeric($card['price'] ?? null) ? intdiv((int) $card['price'], 100000) : null;
        $rating = $card['item_rating']['rating_star'] ?? null;
        $breakdown = $this->offerBreakdown($item, $price);
        if ($breakdown !== null) {
            $rate = $breakdown['estimated_commission_rate'];
        }

        return [
            'kind' => 'product',
            'item_id' => $itemId,
            'shop_id' => $shopId !== null ? (int) $shopId : null,
            'name' => $name,
            'shop_name' => is_string($card['shop_name'] ?? null) ? trim($card['shop_name']) : null,
            'image' => $image,
            'link' => is_string($item['product_link'] ?? null)
                ? trim($item['product_link'])
                : ($shopId !== null ? "https://shopee.vn/product/{$shopId}/{$itemId}" : null),
            'commission_rate' => $rate > 0 ? round($rate, 2) : null,
            'price_vnd' => $price,
            'price_min_vnd' => $price,
            'price_max_vnd' => $price,
            'sales' => is_numeric($card['historical_sold'] ?? null) ? (int) $card['historical_sold'] : null,
            'rating' => is_numeric($rating) ? round((float) $rating, 2) : null,
            'type' => $item['offer_card_type'] ?? null,
            'remaining_budget' => null,
            'start_time' => null,
            'end_time' => null,
            ...($breakdown ?? []),
        ];
    }

    /**
     * @return array{estimated_commission_rate: float, shopee_rate_percent: float, seller_rate_percent: float, shopee_com_vnd: int, seller_com_vnd: int, estimated_commission_vnd: int, cap_vnd: ?int, is_capped: bool, is_xtra: bool}|null
     */
    private function offerBreakdown(array $offer, ?int $price): ?array
    {
        $rates = is_array($offer['commission_rate_detail'] ?? null) ? $offer['commission_rate_detail'] : null;
        if ($rates === null || $price === null || $price <= 0) {
            return null;
        }
        $platformUnits = $rates['shopee_commission_detail']['social_media_shop_base_exist_commission_rate'] ?? null;
        $sellerUnits = $rates['seller_commission_detail']['social_media_default_exist_commission_rate']
            ?? $rates['seller_commission_rate']
            ?? null;
        if (! is_numeric($platformUnits) || ! is_numeric($sellerUnits) || (int) $platformUnits < 0 || (int) $sellerUnits < 0) {
            return null;
        }

        $platform = (int) $platformUnits / 1000;
        $seller = (int) $sellerUnits / 1000;
        $rawCap = $rates['channel_cap']['exist_user']['social_media_cap'] ?? $rates['commission_cap'] ?? null;
        $cap = is_numeric($rawCap) && (int) $rawCap > 0 ? intdiv((int) $rawCap, 100000) : null;
        $base = $price * (int) $platformUnits;
        $shopeeUnits = $cap !== null ? min($base, $cap * 100000) : $base;
        $xtraUnits = $price * (int) $sellerUnits;
        $vnd = static fn (int $units): int => intdiv($units + 50_000, 100_000);

        return [
            'estimated_commission_rate' => round($platform + $seller, 3),
            'shopee_rate_percent' => round($platform, 3),
            'seller_rate_percent' => round($seller, 3),
            'shopee_com_vnd' => $vnd($shopeeUnits),
            'seller_com_vnd' => $vnd($xtraUnits),
            'estimated_commission_vnd' => $vnd($shopeeUnits + $xtraUnits),
            'cap_vnd' => $cap,
            'is_capped' => $shopeeUnits < $base,
            'is_xtra' => $seller > 0,
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeShopOffer(array $row): array
    {
        $shopId = $this->firstIdentifier([$row['shop_id'] ?? null]);

        return [
            'kind' => 'shop',
            'item_id' => null,
            'shop_id' => $shopId !== null ? (int) $shopId : null,
            'name' => trim((string) ($row['shop_name'] ?? '')),
            'shop_name' => trim((string) ($row['shop_name'] ?? '')),
            'image' => OrderImageResolver::sanitizeUrl(is_string($row['shop_image'] ?? null) ? $row['shop_image'] : null),
            'link' => is_string($row['shop_link'] ?? null) ? trim($row['shop_link']) : null,
            'commission_rate' => $this->parsePercent($row['commission_rate'] ?? null),
            'price_vnd' => null,
            'price_min_vnd' => null,
            'price_max_vnd' => null,
            'sales' => is_numeric($row['sold_total'] ?? null) ? (int) $row['sold_total'] : null,
            'rating' => is_numeric($row['rating'] ?? null) ? round((float) $row['rating'], 2) : null,
            'type' => $row['type'] ?? null,
            'remaining_budget' => null,
            'start_time' => is_numeric($row['period_start_time'] ?? null) ? (int) $row['period_start_time'] : null,
            'end_time' => is_numeric($row['period_end_time'] ?? null) ? (int) $row['period_end_time'] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeCampaignOffer(array $row): array
    {
        return [
            'kind' => 'shopee',
            'item_id' => null,
            'shop_id' => null,
            'name' => trim((string) ($row['offer_name'] ?? '')),
            'shop_name' => null,
            'image' => OrderImageResolver::sanitizeUrl(is_string($row['offer_image'] ?? null) ? $row['offer_image'] : null),
            'link' => is_string($row['campaign_link'] ?? null) ? trim($row['campaign_link']) : null,
            'commission_rate' => $this->parsePercent($row['commission_rate'] ?? null),
            'price_vnd' => null,
            'price_min_vnd' => null,
            'price_max_vnd' => null,
            'sales' => null,
            'rating' => null,
            'type' => $row['offer_type'] ?? null,
            'remaining_budget' => null,
            'start_time' => is_numeric($row['period_start_time'] ?? null) ? (int) $row['period_start_time'] : null,
            'end_time' => is_numeric($row['period_end_time'] ?? null) ? (int) $row['period_end_time'] : null,
        ];
    }

    private function parsePercent(mixed $value): ?float
    {
        if (is_numeric($value)) {
            $numeric = (float) $value;

            return $numeric > 0 && $numeric <= 1 ? round($numeric * 100, 2) : round($numeric, 2);
        }
        if (! is_string($value) || preg_match('/^\s*([0-9]+(?:[.,][0-9]+)?)\s*%\s*$/D', $value, $m) !== 1) {
            return null;
        }

        return round((float) str_replace(',', '.', $m[1]), 2);
    }

    private function firstIdentifier(array $values): ?string
    {
        foreach ($values as $value) {
            if ((is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $value) === 1) {
                return (string) $value;
            }
        }

        return null;
    }

    private function isShopeeLink(string $link): bool
    {
        $parts = parse_url(trim($link));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user'], $parts['pass'], $parts['port'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host === 'shopee.vn'
            || str_ends_with($host, '.shopee.vn')
            || $host === 'shp.ee'
            || str_ends_with($host, '.shp.ee')
            || in_array($host, ['shopee.ee', 'shope.ee'], true);
    }

    /** @return array<int, array{index: int, original_url: ?string, short_url: string}> */
    private function mapBatchShortRows(array $rows, array $links): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $short = trim((string) ($row['short_url'] ?? $row['short_link'] ?? $row['link'] ?? ''));
            if ($short === '') {
                continue;
            }
            $index = isset($row['index']) && is_numeric($row['index']) ? (int) $row['index'] : count($items);
            $items[] = [
                'index' => $index,
                'original_url' => is_string($row['original_url'] ?? null)
                    ? trim($row['original_url'])
                    : ($links[$index] ?? null),
                'short_url' => $short,
            ];
        }

        return $items;
    }

    /** @return list<string> */
    private function normalizeSubIds(array $subIds): array
    {
        $clean = [];
        for ($i = 0; $i < 5; $i++) {
            $slot = is_string($subIds[$i] ?? null) ? trim($subIds[$i]) : '';
            $clean[] = preg_match('/^[A-Za-z0-9_]{0,50}$/D', $slot) === 1 ? $slot : '';
        }

        return $clean;
    }

    /** @return array<string, int> */
    private function reportWindow(array $params, array $keys): array
    {
        $start = null;
        $end = null;
        foreach ($keys as $index => $key) {
            $candidate = $params[$key] ?? null;
            if (is_numeric($candidate)) {
                if ($index === 0) {
                    $start = (int) $candidate;
                } else {
                    $end = (int) $candidate;
                }
            }
        }
        if ($start === null || $end === null) {
            $from = $params['from'] ?? null;
            $to = $params['to'] ?? null;
            if (is_string($from) && is_string($to)) {
                $start = strtotime($from.' 00:00:00');
                $end = strtotime($to.' 23:59:59');
            }
        }
        $start ??= now()->subDays(7)->timestamp;
        $end ??= now()->timestamp;

        return [$keys[0] => $start, $keys[1] => $end];
    }

    /** @return array<string, mixed> */
    private function listFailure(array $result, int $offset, int $limit): array
    {
        return [
            'ok' => false,
            'status' => (string) ($result['status'] ?? 'error'),
            'http_status' => $result['http_status'] ?? null,
            'code' => $result['code'] ?? null,
            'data' => null,
            'error' => $result['error'] ?? 'Không tải được dữ liệu từ Shopee Affiliate.',
            'error_code' => $result['error_code'] ?? 'api_error',
            'items' => [],
            'page' => (int) ($offset / max(1, $limit)) + 1,
            'limit' => $limit,
            'has_next_page' => false,
            'count' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function invalidInput(): array
    {
        return [
            'ok' => false,
            'status' => 'invalid_input',
            'http_status' => null,
            'code' => null,
            'data' => null,
            'error' => 'Dữ liệu đầu vào không hợp lệ.',
            'error_code' => 'invalid_input',
            'items' => [],
            'page' => 1,
            'limit' => 20,
            'has_next_page' => false,
            'count' => 0,
        ];
    }

    /** @return array{ok: false, status: string, http_status: ?int, code: null, data: null, error: string, error_code: string} */
    private function portalApiFailure(string $status, string $message): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'http_status' => null,
            'code' => null,
            'data' => null,
            'error' => $message,
            'error_code' => $status,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ShopeeOpenApiConversionClient
{
    public const COOLDOWN_CACHE_KEY = 'shopee.open_api_conversion_cooldown_until';

    public const MAX_WINDOW_DAYS = 30;

    public const MAX_PAGES_PER_WINDOW = 25;

    public const PAGE_LIMIT = 500;

    public function cooldownRemainingSeconds(): int
    {
        $until = (int) Cache::get(self::COOLDOWN_CACHE_KEY, 0);

        return max(0, $until - time());
    }

    /**
     * Fetches Shopee Affiliate Open API `conversionReport` rows across 30-day chunks with sequential `scrollId` pagination,
     * returning canonical rows ready for `ShopeeReportImportService`.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   error: ?string,
     *   error_code: ?string,
     *   provider: string,
     *   parsed: array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>},
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool
     * }
     */
    public function fetchNormalizedConversions(array $filters = [], ?AppSetting $settings = null, ?callable $heartbeat = null): array
    {
        $settings ??= AppSetting::current();
        if (! $settings->isShopeeOpenApiConfigured()) {
            return $this->failed(
                'Chưa cấu hình Shopee Affiliate Open API (App ID & Secret) trong Cài đặt hệ thống.',
                'unconfigured',
            );
        }

        if ($this->cooldownRemainingSeconds() > 0) {
            return $this->failed(
                'Shopee Open API đang tạm giãn nhịp do giới hạn 429. Vui lòng thử lại sau.',
                'rate_limited',
            );
        }

        $tz = 'Asia/Ho_Chi_Minh';
        $from = trim((string) ($filters['from'] ?? now($tz)->subDays($settings->effectiveShopeeOrderSyncLookbackDays())->format('Y-m-d')));
        $to = trim((string) ($filters['to'] ?? now($tz)->format('Y-m-d')));

        try {
            $startDate = Carbon::createFromFormat('!Y-m-d', $from, $tz);
            $endDate = Carbon::createFromFormat('!Y-m-d', $to, $tz);
        } catch (Throwable) {
            return $this->failed('Khoảng ngày đồng bộ không hợp lệ (cần định dạng YYYY-MM-DD).', 'invalid_range');
        }

        if (! $startDate instanceof Carbon || ! $endDate instanceof Carbon
            || $startDate->format('Y-m-d') !== $from || $endDate->format('Y-m-d') !== $to) {
            return $this->failed('Khoảng ngày đồng bộ không hợp lệ (ngày không tồn tại).', 'invalid_range');
        }

        $startDate = $startDate->startOfDay();
        $endDate = $endDate->endOfDay();

        if ($startDate->greaterThan($endDate)) {
            return $this->failed('Ngày bắt đầu không được lớn hơn ngày kết thúc.', 'invalid_range');
        }

        $country = strtolower(trim((string) ($filters['country'] ?? 'vn')));
        $countries = config('shopee.countries', []);
        $storefront = $countries[$country]['storefront'] ?? 'shopee.vn';
        $endpoint = "https://open-api.affiliate.{$storefront}/graphql";

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($statusFilter === 'all') {
            $statusFilter = '';
        }
        $subIdFilter = trim((string) ($filters['sub_id'] ?? ''));
        $orderIdFilter = trim((string) ($filters['order_id'] ?? ''));

        $apiOrderStatus = match ($statusFilter) {
            'unpaid' => 'UNPAID',
            'pending' => 'PENDING',
            'completed' => 'COMPLETED',
            'cancelled' => 'CANCELLED',
            default => null,
        };

        $windows = $this->splitDateWindows($startDate, $endDate, self::MAX_WINDOW_DAYS);
        $allNodes = [];
        $fetchedPages = 0;
        $truncated = false;

        foreach ($windows as [$winStart, $winEnd]) {
            $scrollId = null;

            for ($page = 1; $page <= self::MAX_PAGES_PER_WINDOW; $page++) {
                if ($heartbeat !== null && ! $heartbeat()) {
                    return $this->failed('Mất quyền sở hữu khóa đồng bộ đơn hàng. Tiến trình đã dừng để tránh ghi chồng dữ liệu.', 'lock_lost');
                }

                $response = $this->executeGraphQlQuery(
                    endpoint: $endpoint,
                    appId: $settings->effectiveShopeeOpenApiAppId(),
                    secret: $settings->effectiveShopeeOpenApiSecret(),
                    purchaseTimeStart: $winStart->getTimestamp(),
                    purchaseTimeEnd: $winEnd->getTimestamp(),
                    orderStatus: $apiOrderStatus,
                    scrollId: $scrollId,
                );

                if (! $response['ok']) {
                    return $this->failed($response['error'] ?? 'Lỗi gọi Shopee Open API.', $response['error_code'] ?? 'api_error');
                }

                $fetchedPages++;
                $report = $response['report'];
                $nodes = is_array($report['nodes'] ?? null) ? $report['nodes'] : [];
                foreach ($nodes as $node) {
                    if (is_array($node)) {
                        $allNodes[] = $node;
                    }
                }

                $pageInfo = is_array($report['pageInfo'] ?? null) ? $report['pageInfo'] : [];
                $hasNext = (bool) ($pageInfo['hasNextPage'] ?? false);
                $nextScrollId = is_string($pageInfo['scrollId'] ?? null) ? trim($pageInfo['scrollId']) : '';

                if (! $hasNext || $nextScrollId === '' || $nodes === []) {
                    break;
                }

                if ($page === self::MAX_PAGES_PER_WINDOW) {
                    $truncated = true;
                    break;
                }

                // scrollId expires quickly (~30s); paginate sequentially without sleeping.
                $scrollId = $nextScrollId;
            }
        }

        $rows = [];
        $seenBaseKeys = [];
        $uniqueOrderIds = [];
        $totalGmv = 0;
        $totalNetCommission = 0;
        $lineNumber = 0;

        foreach ($allNodes as $node) {
            $flattened = $this->flattenNode($node, $tz);
            foreach ($flattened as $row) {
                if ($orderIdFilter !== '' && strcasecmp($row['order_id'], $orderIdFilter) !== 0) {
                    continue;
                }
                if ($subIdFilter !== '' && ! $this->matchesSubFilter($row, $subIdFilter)) {
                    continue;
                }
                if ($statusFilter !== '' && CashbackOrder::normalizeShopeeStatusCode($row['shopee_status']) !== $statusFilter) {
                    continue;
                }

                $lineNumber++;
                $orderId = $row['order_id'];
                $itemId = $row['item_id'];
                $modelId = $row['model_id'];

                $uniqueKey = '';
                if ($orderId !== '') {
                    $baseKey = sprintf(
                        '%s:%s:%s',
                        $orderId,
                        $itemId !== '' ? $itemId : 'noitem',
                        $modelId !== '' ? $modelId : 'nomodel',
                    );
                    $seenBaseKeys[$baseKey] = ($seenBaseKeys[$baseKey] ?? 0) + 1;
                    $occurrence = $seenBaseKeys[$baseKey];
                    $uniqueKey = $occurrence === 1 ? $baseKey : "{$baseKey}#{$occurrence}";
                    if (strlen($uniqueKey) > 191) {
                        $uniqueKey = substr($uniqueKey, 0, 148).':'.sha1($uniqueKey);
                    }
                    $uniqueOrderIds[$orderId] = true;
                }

                $row['line_number'] = $lineNumber;
                $row['unique_item_key'] = $uniqueKey;
                $rows[] = $row;

                $totalGmv += (int) $row['order_amount_vnd'];
                $totalNetCommission += (int) $row['net_commission_vnd'];
            }
        }

        return [
            'ok' => true,
            'error' => null,
            'error_code' => null,
            'provider' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'parsed' => [
                'filename' => "shopee-open-api ({$from}..{$to})",
                'detected_columns' => [
                    'source' => 'Shopee Affiliate Open API (conversionReport)',
                    'order_id' => 'orders[].orderId',
                    'net_commission_vnd' => 'itemTotalCommission - mcnManagementFee',
                    'sub_id' => 'utmContent',
                ],
                'rows' => $rows,
            ],
            'summary' => [
                'orders' => count($uniqueOrderIds),
                'gmv' => $totalGmv,
                'estimated_total_commission' => $totalNetCommission,
            ],
            'fetched_pages' => $fetchedPages,
            'total_available' => count($rows),
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{ok: bool, report: array<string, mixed>, error: ?string, error_code: ?string}
     */
    private function executeGraphQlQuery(
        string $endpoint,
        string $appId,
        string $secret,
        int $purchaseTimeStart,
        int $purchaseTimeEnd,
        ?string $orderStatus,
        ?string $scrollId,
    ): array {
        $args = [
            "purchaseTimeStart: {$purchaseTimeStart}",
            "purchaseTimeEnd: {$purchaseTimeEnd}",
            'limit: '.self::PAGE_LIMIT,
        ];

        if ($orderStatus !== null) {
            $args[] = "orderStatus: {$orderStatus}";
        }

        if ($scrollId !== null && $scrollId !== '') {
            $escapedScroll = str_replace(['\\', '"'], ['\\\\', '\\"'], $scrollId);
            $args[] = "scrollId: \"{$escapedScroll}\"";
        }

        $argString = implode(', ', $args);
        $query = "query { conversionReport({$argString}) { nodes { conversionId clickTime purchaseTime conversionStatus buyerType utmContent totalCommission sellerCommission shopeeCommissionCapped netCommission mcnManagementFee mcnManagementFeeRate orders { orderId orderStatus completeTime actualAmount items { itemId modelId itemName shopId shopName itemPrice qty itemStatus fraudStatus itemTotalCommission itemSellerCommission itemShopeeCommissionCapped itemNetCommission itemNotes refundAmount } } } pageInfo { limit hasNextPage scrollId } } }";

        $payloadJson = json_encode(['query' => $query], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($payloadJson)) {
            return ['ok' => false, 'report' => [], 'error' => 'Không thể mã hóa truy vấn GraphQL.', 'error_code' => 'encode_error'];
        }

        $timestamp = time();
        $signature = hash('sha256', $appId.$timestamp.$payloadJson.$secret);
        $authHeader = "SHA256 Credential={$appId}, Timestamp={$timestamp}, Signature={$signature}";

        try {
            $response = Http::connectTimeout(5)
                ->timeout(15)
                ->withHeaders([
                    'Authorization' => $authHeader,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->withBody($payloadJson, 'application/json')
                ->post($endpoint);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'report' => [],
                'error' => 'Không kết nối được Shopee Open API: '.$e->getMessage(),
                'error_code' => 'network_error',
            ];
        }

        $status = $response->status();
        if ($status === 429) {
            $retryAfter = max(15, min(300, (int) ($response->header('Retry-After') ?: 60)));
            Cache::put(self::COOLDOWN_CACHE_KEY, time() + $retryAfter, $retryAfter + 5);

            return [
                'ok' => false,
                'report' => [],
                'error' => 'Shopee Open API vượt giới hạn tốc độ gọi (HTTP 429).',
                'error_code' => 'rate_limited',
            ];
        }

        $json = $response->json();

        if ($response->failed() || ! is_array($json)) {
            $errorCode = in_array($status, [401, 403], true) ? 'auth_failed' : 'api_error';
            $message = in_array($status, [401, 403], true)
                ? "Shopee Open API từ chối xác thực (HTTP {$status}). Kiểm tra lại App ID / Secret."
                : "Shopee Open API trả về lỗi HTTP {$status}.";

            return ['ok' => false, 'report' => [], 'error' => $message, 'error_code' => $errorCode];
        }

        if (! empty($json['errors']) && is_array($json['errors'])) {
            $firstErr = is_array($json['errors'][0] ?? null) ? $json['errors'][0] : [];
            $errMsg = trim((string) ($firstErr['message'] ?? 'Shopee Open API trả về lỗi GraphQL.'));
            $extCode = (string) ($firstErr['extensions']['code'] ?? '');
            $haystack = strtolower($extCode.' '.$errMsg);

            [$errorCode, $friendly] = match (true) {
                $extCode === '10030' || str_contains($haystack, 'rate limit') || str_contains($haystack, 'too many') => [
                    'rate_limited',
                    'Shopee Open API vượt giới hạn tốc độ truy vấn: '.$errMsg,
                ],
                $extCode === '10020' || str_contains($haystack, 'signature') || str_contains($haystack, 'credential') || str_contains($haystack, 'unauthorized') => [
                    'auth_failed',
                    'Xác thực Shopee Open API thất bại: '.$errMsg,
                ],
                $extCode === '10035' || str_contains($haystack, 'permission') || str_contains($haystack, 'forbidden') || str_contains($haystack, 'scope') || str_contains($haystack, 'not authorized') => [
                    'permission_denied',
                    'Ứng dụng Shopee Open API chưa được cấp quyền conversionReport: '.$errMsg,
                ],
                default => ['graphql_error', $errMsg],
            };

            return ['ok' => false, 'report' => [], 'error' => $friendly, 'error_code' => $errorCode];
        }

        $report = $json['data']['conversionReport'] ?? null;
        if (! is_array($report)) {
            return [
                'ok' => false,
                'report' => [],
                'error' => 'Phản hồi Shopee Open API thiếu trường conversionReport.',
                'error_code' => 'invalid_response',
            ];
        }

        return ['ok' => true, 'report' => $report, 'error' => null, 'error_code' => null];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<int, array<string, mixed>>
     */
    private function flattenNode(array $node, string $tz): array
    {
        $conversionId = trim((string) ($node['conversionId'] ?? ''));
        $conversionStatus = trim((string) ($node['conversionStatus'] ?? 'Pending'));
        $buyerType = filled($node['buyerType'] ?? null) ? mb_substr(trim((string) $node['buyerType']), 0, 32) : null;
        $utm = trim((string) ($node['utmContent'] ?? ''));
        $subs = $utm !== ''
            ? ShopeeAffiliateService::parseSubIds($utm)
            : ['sub1' => null, 'sub2' => null, 'sub3' => null, 'sub4' => null, 'sub5' => null];

        $clickedAt = $this->fromUnixSeconds($node['clickTime'] ?? null, $tz);
        $orderedAt = $this->fromUnixSeconds($node['purchaseTime'] ?? null, $tz);

        $nodeTotal = $this->numericOrNull($node['totalCommission'] ?? null);
        $nodeCapped = $this->numericOrNull($node['shopeeCommissionCapped'] ?? null);
        $nodeGross = null;
        if ($nodeTotal !== null) {
            $nodeGross = max(0.0, $nodeCapped !== null ? min($nodeTotal, $nodeCapped) : $nodeTotal);
        } else {
            $seller = $this->numericOrNull($node['sellerCommission'] ?? null);
            if ($seller !== null || $nodeCapped !== null) {
                $nodeGross = max(0.0, ($seller ?? 0.0) + ($nodeCapped ?? 0.0));
            }
        }
        $nodeNet = $this->numericOrNull($node['netCommission'] ?? null);
        $nodeMcnFee = $this->numericOrNull($node['mcnManagementFee'] ?? null);
        $nodeMcnRate = $this->numericOrNull($node['mcnManagementFeeRate'] ?? null);

        $orders = is_array($node['orders'] ?? null) && $node['orders'] !== []
            ? $node['orders']
            : [[
                'orderId' => $conversionId,
                'orderStatus' => $conversionStatus,
                'completeTime' => null,
                'actualAmount' => 0,
                'items' => [],
            ]];

        // Collect all order+item entries to pro-rate node-level MCN fee cleanly across items.
        $entries = [];
        $itemsGrossSum = 0.0;

        foreach ($orders as $order) {
            if (! is_array($order)) {
                continue;
            }
            $items = is_array($order['items'] ?? null) && $order['items'] !== [] ? $order['items'] : [null];
            foreach ($items as $item) {
                $itemArr = is_array($item) ? $item : [];
                $itemGross = $this->resolveItemGross($itemArr);
                $entries[] = [
                    'order' => $order,
                    'item' => $itemArr,
                    'item_count_in_order' => count($items),
                    'item_gross' => $itemGross,
                    'item_net' => $this->resolveItemNet($itemArr),
                ];
                if ($itemGross !== null) {
                    $itemsGrossSum += $itemGross;
                }
            }
        }

        $totalEntries = count($entries);
        $hasItemNet = false;
        foreach ($entries as $entry) {
            if ($entry['item_net'] !== null) {
                $hasItemNet = true;
                break;
            }
        }
        $rows = [];

        foreach ($entries as $entry) {
            $order = $entry['order'];
            $item = $entry['item'];
            $orderId = trim((string) ($order['orderId'] ?? $conversionId));
            $itemId = trim((string) ($item['itemId'] ?? ''));
            $modelId = trim((string) ($item['modelId'] ?? ''));
            $itemName = trim((string) ($item['itemName'] ?? ''));

            $rawStatus = trim((string) ($order['orderStatus'] ?? $conversionStatus ?: 'Pending'));
            $shopeeStatus = $this->formatGranularStatus($rawStatus);
            $itemStatus = filled($item['itemStatus'] ?? null) ? mb_substr(trim((string) $item['itemStatus']), 0, 64) : null;
            $fraudStatus = filled($item['fraudStatus'] ?? null) ? mb_substr(trim((string) $item['fraudStatus']), 0, 64) : null;

            $itemNotes = filled($item['itemNotes'] ?? null) ? trim((string) $item['itemNotes']) : null;
            $invalidReason = $itemNotes;
            if ($invalidReason === null && $fraudStatus !== null && in_array(strtolower($fraudStatus), ['fraud', 'invalid', 'rejected'], true)) {
                $invalidReason = $fraudStatus;
            }

            $qty = is_numeric($item['qty'] ?? null) ? max(1, (int) $item['qty']) : 1;
            $itemPrice = $this->numericOrNull($item['itemPrice'] ?? null);
            $actualAmount = $this->numericOrNull($order['actualAmount'] ?? null);

            if ($entry['item_count_in_order'] === 1 && $actualAmount !== null && $actualAmount > 0) {
                $orderAmountVnd = (int) round($actualAmount);
            } elseif ($itemPrice !== null && $itemPrice > 0) {
                $orderAmountVnd = (int) round($itemPrice * $qty);
            } else {
                $orderAmountVnd = max(0, (int) round($actualAmount ?? 0.0));
            }

            // Compute item gross, MCN fee, and net commission accurately.
            $grossFloat = $entry['item_gross'];
            if ($grossFloat === null && $totalEntries === 1 && $nodeGross !== null) {
                $grossFloat = $nodeGross;
            }
            $grossFloat = max(0.0, $grossFloat ?? 0.0);

            $explicitNet = $entry['item_net'];
            if ($explicitNet === null && ! $hasItemNet && $nodeNet !== null) {
                if ($totalEntries === 1) {
                    $explicitNet = max(0.0, $nodeNet);
                } elseif ($itemsGrossSum > 0 && $grossFloat > 0) {
                    $explicitNet = max(0.0, $nodeNet * ($grossFloat / $itemsGrossSum));
                }
            }

            if ($explicitNet !== null) {
                $netFloat = max(0.0, $explicitNet);
                $mcnFeeFloat = max(0.0, $grossFloat - $netFloat);
            } else {
                $mcnFeeFloat = 0.0;
                if ($nodeMcnRate !== null && $nodeMcnRate > 0 && $grossFloat > 0) {
                    $rateDecimal = $nodeMcnRate > 1 ? $nodeMcnRate / 100 : $nodeMcnRate;
                    $mcnFeeFloat = $grossFloat * $rateDecimal;
                } elseif ($nodeMcnFee !== null && $nodeMcnFee > 0) {
                    if ($itemsGrossSum > 0 && $grossFloat > 0) {
                        $mcnFeeFloat = $nodeMcnFee * ($grossFloat / $itemsGrossSum);
                    } elseif ($totalEntries === 1) {
                        $mcnFeeFloat = $nodeMcnFee;
                    }
                }
                $netFloat = max(0.0, $grossFloat - $mcnFeeFloat);
            }

            $completedAt = $this->fromUnixSeconds($order['completeTime'] ?? null, $tz);

            $rows[] = [
                'order_id' => $orderId,
                'item_id' => $itemId,
                'model_id' => $modelId,
                'item_name' => $itemName,
                'quantity' => $qty,
                'buyer_type' => $buyerType,
                'shopee_status' => $shopeeStatus,
                'item_status' => $itemStatus,
                'shopee_item_status' => $itemStatus,
                'fraud_status' => $fraudStatus,
                'invalid_reason' => $invalidReason !== null ? mb_substr($invalidReason, 0, 255) : null,
                'order_amount_vnd' => max(0, $orderAmountVnd),
                'gross_commission_vnd' => (int) floor($grossFloat),
                'mcn_fee_vnd' => (int) round(max(0.0, $mcnFeeFloat)),
                'net_commission_float' => $netFloat,
                'net_commission_vnd' => (int) floor($netFloat),
                'sub1' => $subs['sub1'],
                'sub2' => $subs['sub2'],
                'sub3' => $subs['sub3'],
                'sub4' => $subs['sub4'],
                'sub5' => $subs['sub5'],
                'clicked_at' => $clickedAt,
                'ordered_at' => $orderedAt,
                'completed_at' => $completedAt,
                'sync_source' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
                'raw_row' => [
                    'conversionId' => $conversionId,
                    'order' => $order,
                    'item' => $item,
                    'utmContent' => $utm,
                ],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveItemGross(array $item): ?float
    {
        $total = $this->numericOrNull($item['itemTotalCommission'] ?? null);
        $capped = $this->numericOrNull($item['itemShopeeCommissionCapped'] ?? null);
        if ($total !== null) {
            return max(0.0, $capped !== null ? min($total, $capped) : $total);
        }

        $seller = $this->numericOrNull($item['itemSellerCommission'] ?? null);
        if ($seller !== null || $capped !== null) {
            return max(0.0, ($seller ?? 0.0) + ($capped ?? 0.0));
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveItemNet(array $item): ?float
    {
        $net = $this->numericOrNull($item['itemNetCommission'] ?? null);

        return $net === null ? null : max(0.0, $net);
    }

    private function formatGranularStatus(string $raw): string
    {
        return match (CashbackOrder::normalizeShopeeStatusCode($raw)) {
            'unpaid' => 'Unpaid',
            'pending' => 'Pending',
            'paid' => 'Paid',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'invalid' => 'Invalid',
            default => $raw !== '' ? $raw : 'Pending',
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesSubFilter(array $row, string $needle): bool
    {
        $needleLower = strtolower($needle);
        foreach (['sub1', 'sub2', 'sub3', 'sub4', 'sub5'] as $slot) {
            $val = strtolower((string) ($row[$slot] ?? ''));
            if ($val !== '' && str_contains($val, $needleLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function splitDateWindows(Carbon $start, Carbon $end, int $maxDays): array
    {
        $windows = [];
        $cursor = $start->copy();

        while ($cursor->lessThanOrEqualTo($end)) {
            $sliceEnd = $cursor->copy()->addDays($maxDays - 1)->endOfDay();
            if ($sliceEnd->greaterThan($end)) {
                $sliceEnd = $end->copy();
            }

            $windows[] = [$cursor->copy(), $sliceEnd];
            $cursor = $sliceEnd->copy()->addSecond()->startOfDay();
        }

        return $windows;
    }

    private function fromUnixSeconds(mixed $raw, string $tz): ?Carbon
    {
        if (! is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $raw, $tz);
    }

    private function numericOrNull(mixed $raw): ?float
    {
        return is_numeric($raw) ? (float) $raw : null;
    }

    /**
     * @return array{
     *   ok: false,
     *   error: string,
     *   error_code: string,
     *   provider: string,
     *   parsed: array{filename: string, detected_columns: array<never>, rows: array<never>},
     *   summary: array<never>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: false
     * }
     */
    private function failed(string $error, string $errorCode): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'error_code' => $errorCode,
            'provider' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            'parsed' => ['filename' => '', 'detected_columns' => [], 'rows' => []],
            'summary' => [],
            'fetched_pages' => 0,
            'total_available' => 0,
            'truncated' => false,
        ];
    }
}

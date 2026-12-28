<?php

namespace App\Services;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

class ShopeeBrowserConversionClient
{
    public const FULL_HISTORY_DAYS = 365;

    public const DEFAULT_PAGE_SIZE = 50;

    public const DEFAULT_MAX_PAGES = 20;

    public function __construct(
        private readonly ShopeeBrowserShortlinkClient $browserClient,
    ) {}

    public function isAvailable(): bool
    {
        if (! $this->browserClient->lgAvailable()) {
            return false;
        }

        return $this->resolveAffiliateId() !== '';
    }

    /**
     * Fetches Shopee Affiliate conversions directly from the authenticated LG Chromium session
     * (`http://127.0.0.1:8767/v1/conversions`) and normalizes them into canonical rows for `ShopeeReportImportService`.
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
     *   truncated: bool,
     *   cursor: ?array{from_ts: int, to_ts: int, windows: list<array{start: int, end: int, page: int}>}
     * }
     */
    public function fetchNormalizedConversions(array $filters = [], ?AppSetting $settings = null, ?callable $heartbeat = null): array
    {
        $settings ??= AppSetting::current();

        $token = $this->browserClient->localLgConsoleToken();
        if (strlen($token) < 32) {
            return $this->failed(
                'LG Shopee Worker chưa được cài đặt token cục bộ trên máy chủ.',
                'unconfigured',
            );
        }

        $affiliateId = $this->resolveAffiliateId();
        if ($affiliateId === '') {
            return $this->failed(
                'Chưa có Tài khoản Affiliate Shopee đang kích hoạt để đối chiếu với LG Worker.',
                'unconfigured',
            );
        }

        $tz = 'Asia/Ho_Chi_Minh';
        $allTime = ! empty($filters['all_time']);
        $today = now($tz)->format('Y-m-d');
        $defaultFrom = $allTime
            ? now($tz)->subDays(self::FULL_HISTORY_DAYS)->format('Y-m-d')
            : now($tz)->subDays($settings->effectiveShopeeOrderSyncLookbackDays())->format('Y-m-d');

        $from = trim((string) ($filters['from'] ?? $defaultFrom));
        $to = trim((string) ($filters['to'] ?? $today));

        if ($allTime && empty($filters['from'])) {
            $from = $defaultFrom;
        }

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

        $cursor = $this->normalizeCursor($filters['cursor'] ?? null);

        $payload = [
            'affiliate_id' => $affiliateId,
            'all_time' => $allTime,
            'from_ts' => $startDate->getTimestamp(),
            'to_ts' => $endDate->getTimestamp(),
            'page_size' => self::DEFAULT_PAGE_SIZE,
            'max_pages' => self::DEFAULT_MAX_PAGES,
        ];

        if ($cursor !== null) {
            $payload['from_ts'] = $cursor['from_ts'];
            $payload['to_ts'] = $cursor['to_ts'];
            $payload['cursor'] = $cursor;
        }

        if ($heartbeat !== null && ! $heartbeat()) {
            return $this->failed('Mất quyền sở hữu khóa đồng bộ đơn hàng. Tiến trình đã dừng để tránh ghi chồng dữ liệu.', 'lock_lost');
        }

        try {
            $response = Http::acceptJson()
                ->withToken($token)
                ->withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(115)
                ->post('http://127.0.0.1:8767/v1/conversions', $payload);
        } catch (Throwable $e) {
            return $this->failed(
                'Không kết nối được LG Shopee Worker (127.0.0.1:8767): '.$e->getMessage(),
                'offline',
            );
        }

        $status = $response->status();
        $json = $response->json();

        if ($response->failed() || ! is_array($json) || empty($json['ok'])) {
            $workerStatus = is_array($json) ? trim((string) ($json['status'] ?? $json['error_code'] ?? '')) : '';
            $workerMsg = is_array($json) ? trim((string) ($json['error'] ?? '')) : '';

            [$errorCode, $friendly] = match (true) {
                $workerStatus === 'login_required' => [
                    'login_required',
                    'Phiên đăng nhập Shopee Affiliate trên LG đã hết hạn. Vào Admin → Shopee Browser Worker để đăng nhập lại.',
                ],
                $workerStatus === 'account_mismatch' => [
                    'account_mismatch',
                    'Tài khoản Shopee đang đăng nhập trên LG không khớp Affiliate ID đang kích hoạt.',
                ],
                $workerStatus === 'busy' || $workerStatus === 'connecting' => [
                    'busy',
                    'LG Shopee Worker đang bận xử lý hoặc đang khởi động. Hệ thống sẽ thử lại ở lượt kế tiếp.',
                ],
                $status === 401 || $status === 403 => [
                    'auth_failed',
                    'Xác thực token cục bộ LG Shopee Worker thất bại (HTTP '.$status.').',
                ],
                $status === 404 => [
                    'unsupported_worker',
                    'LG Shopee Worker trên máy chủ chưa được cập nhật hỗ trợ endpoint đồng bộ đơn (/v1/conversions).',
                ],
                default => [
                    $workerStatus !== '' ? $workerStatus : 'api_error',
                    $workerMsg !== '' ? $workerMsg : "LG Shopee Worker trả về lỗi HTTP {$status}.",
                ],
            };

            return $this->failed($friendly, $errorCode);
        }

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($statusFilter === 'all') {
            $statusFilter = '';
        }
        $subIdFilter = trim((string) ($filters['sub_id'] ?? ''));
        $orderIdFilter = trim((string) ($filters['order_id'] ?? ''));

        $rawItems = is_array($json['items'] ?? null) ? $json['items'] : [];
        $rows = [];
        $seenBaseKeys = [];
        $uniqueOrderIds = [];
        $totalGmv = 0;
        $totalNetCommission = 0;
        $lineNumber = 0;

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $orderId = trim((string) ($item['order_sn'] ?? $item['order_id'] ?? $item['checkout_id'] ?? ''));
            $itemId = trim((string) ($item['item_id'] ?? ''));
            $modelId = trim((string) ($item['model_id'] ?? ''));
            $itemName = trim((string) ($item['item_name'] ?? ''));

            if ($orderIdFilter !== '' && strcasecmp($orderId, $orderIdFilter) !== 0) {
                continue;
            }

            $rawStatus = trim((string) ($item['status'] ?? $item['status_code'] ?? 'Pending'));
            $shopeeStatus = $this->formatGranularStatus($rawStatus);

            if ($statusFilter !== '' && CashbackOrder::normalizeShopeeStatusCode($shopeeStatus) !== $statusFilter) {
                continue;
            }

            $utm = trim((string) ($item['utm'] ?? $item['utm_content'] ?? ''));
            $subs = $utm !== ''
                ? ShopeeAffiliateService::parseSubIds($utm)
                : ['sub1' => null, 'sub2' => null, 'sub3' => null, 'sub4' => null, 'sub5' => null];

            for ($slot = 1; $slot <= 5; $slot++) {
                $subKey = "sub{$slot}";
                $altKey = "sub_id{$slot}";
                if ($subs[$subKey] === null && isset($item[$altKey]) && trim((string) $item[$altKey]) !== '') {
                    $subs[$subKey] = mb_substr(trim((string) $item[$altKey]), 0, 64);
                }
            }

            if ($subIdFilter !== '' && ! $this->matchesSubFilter($subs, $subIdFilter)) {
                continue;
            }

            $grossComm = is_numeric($item['commission'] ?? null) ? max(0.0, (float) $item['commission']) : 0.0;
            $mcnFee = is_numeric($item['mcn_fee'] ?? null) ? max(0.0, (float) $item['mcn_fee']) : 0.0;
            $netCommFloat = is_numeric($item['net_commission'] ?? null)
                ? max(0.0, (float) $item['net_commission'])
                : max(0.0, $grossComm - $mcnFee);

            $orderAmount = is_numeric($item['order_value'] ?? null)
                ? max(0, (int) round((float) $item['order_value']))
                : (is_numeric($item['price'] ?? null) ? max(0, (int) round((float) $item['price'])) : 0);

            $qty = is_numeric($item['qty'] ?? $item['quantity'] ?? null)
                ? max(1, (int) ($item['qty'] ?? $item['quantity']))
                : 1;

            $itemStatus = filled($item['item_status'] ?? null)
                ? mb_substr(trim((string) $item['item_status']), 0, 64)
                : null;
            $fraudStatus = filled($item['fraud_status'] ?? null)
                ? mb_substr(trim((string) $item['fraud_status']), 0, 64)
                : null;
            $invalidReason = filled($item['invalid_reason'] ?? null)
                ? mb_substr(trim((string) $item['invalid_reason']), 0, 255)
                : null;
            $buyerType = filled($item['buyer_type'] ?? null)
                ? mb_substr(trim((string) $item['buyer_type']), 0, 32)
                : null;

            $clickedAt = $this->fromUnixSeconds($item['click_time'] ?? null, $tz);
            $orderedAt = $this->fromUnixSeconds($item['purchase_time'] ?? null, $tz);
            $completedAt = $this->fromUnixSeconds($item['complete_time'] ?? null, $tz);

            $lineNumber++;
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

            $netCommVnd = (int) floor($netCommFloat);
            $totalGmv += $orderAmount;
            $totalNetCommission += $netCommVnd;

            $rows[] = [
                'line_number' => $lineNumber,
                'unique_item_key' => $uniqueKey,
                'order_id' => $orderId,
                'item_id' => $itemId,
                'model_id' => $modelId,
                'item_name' => $itemName,
                'quantity' => $qty,
                'buyer_type' => $buyerType,
                'shopee_status' => $shopeeStatus,
                'item_status' => $itemStatus,
                'fraud_status' => $fraudStatus,
                'invalid_reason' => $invalidReason,
                'order_amount_vnd' => $orderAmount,
                'gross_commission_vnd' => (int) floor($grossComm),
                'mcn_fee_vnd' => (int) round($mcnFee),
                'net_commission_float' => $netCommFloat,
                'net_commission_vnd' => $netCommVnd,
                'sub1' => $subs['sub1'],
                'sub2' => $subs['sub2'],
                'sub3' => $subs['sub3'],
                'sub4' => $subs['sub4'],
                'sub5' => $subs['sub5'],
                'affiliate_id' => $affiliateId,
                'clicked_at' => $clickedAt,
                'ordered_at' => $orderedAt,
                'completed_at' => $completedAt,
                'sync_source' => CashbackOrderEvent::SOURCE_LG_WORKER,
                'raw_row' => is_array($item['raw'] ?? null) ? $item['raw'] : $item,
            ];
        }

        $label = $allTime
            ? "lg-worker-all ({$from}..{$to})"
            : "lg-worker ({$from}..{$to})";

        return [
            'ok' => true,
            'error' => null,
            'error_code' => null,
            'provider' => CashbackOrderEvent::SOURCE_LG_WORKER,
            'parsed' => [
                'filename' => $label,
                'detected_columns' => [
                    'source' => 'LG Shopee Worker (affiliate.shopee.vn · '.(string) ($json['mode'] ?? 'rest_v3').')',
                    'order_id' => 'order_sn',
                    'net_commission_vnd' => 'commission - mcn_fee',
                    'sub_id' => 'utm_content / sub_id1..5',
                ],
                'rows' => $rows,
            ],
            'summary' => [
                'orders' => count($uniqueOrderIds),
                'gmv' => $totalGmv,
                'estimated_total_commission' => $totalNetCommission,
            ],
            'fetched_pages' => (int) ($json['fetched_pages'] ?? 0),
            'total_available' => (int) ($json['total_available'] ?? count($rows)),
            'truncated' => (bool) ($json['truncated'] ?? false),
            'cursor' => $this->normalizeCursor($json['cursor'] ?? null),
        ];
    }

    /**
     * @return array{from_ts: int, to_ts: int, windows: list<array{start: int, end: int, page: int}>}|null
     */
    private function normalizeCursor(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $fromTs = $raw['from_ts'] ?? null;
        $toTs = $raw['to_ts'] ?? null;
        $windows = $raw['windows'] ?? null;
        if (! is_int($fromTs) || ! is_int($toTs) || $fromTs <= 0 || $toTs < $fromTs
            || ! is_array($windows) || $windows === [] || count($windows) > 500) {
            return null;
        }

        $clean = [];
        foreach ($windows as $window) {
            if (! is_array($window)) {
                return null;
            }
            $start = $window['start'] ?? null;
            $end = $window['end'] ?? null;
            $page = $window['page'] ?? null;
            if (! is_int($start) || ! is_int($end) || ! is_int($page)
                || $page < 1 || $start < $fromTs || $end > $toTs || $start > $end) {
                return null;
            }
            $clean[] = ['start' => $start, 'end' => $end, 'page' => $page];
        }

        return ['from_ts' => $fromTs, 'to_ts' => $toTs, 'windows' => $clean];
    }

    private function resolveAffiliateId(): string
    {
        $active = AffiliateAccount::active();
        if ($active !== null && preg_match('/^[0-9]{5,20}$/D', (string) $active->affiliate_id)) {
            return (string) $active->affiliate_id;
        }

        $fallback = AppSetting::current()->effectiveShopeeFallbackAffiliateId();
        if ($fallback !== null && preg_match('/^[0-9]{5,20}$/D', $fallback)) {
            return $fallback;
        }

        return '';
    }

    private function formatGranularStatus(string $raw): string
    {
        $code = CashbackOrder::normalizeShopeeStatusCode($raw);

        return match ($code) {
            'unpaid' => 'Unpaid',
            'paid' => 'Paid',
            'pending' => 'Pending',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'invalid' => 'Invalid',
            default => trim($raw) !== '' ? mb_substr(trim($raw), 0, 64) : 'Pending',
        };
    }

    /**
     * @param  array{sub1: ?string, sub2: ?string, sub3: ?string, sub4: ?string, sub5: ?string}  $subs
     */
    private function matchesSubFilter(array $subs, string $needle): bool
    {
        $needleLower = strtolower($needle);
        $combined = implode('-', array_filter([
            $subs['sub1'] ?? '',
            $subs['sub2'] ?? '',
            $subs['sub3'] ?? '',
            $subs['sub4'] ?? '',
            $subs['sub5'] ?? '',
        ], static fn (string $v): bool => $v !== ''));

        if ($combined !== '' && str_contains(strtolower($combined), $needleLower)) {
            return true;
        }

        foreach ($subs as $val) {
            if ($val !== null && str_contains(strtolower($val), $needleLower)) {
                return true;
            }
        }

        return false;
    }

    private function fromUnixSeconds(mixed $value, string $tz): ?Carbon
    {
        if (! is_numeric($value)) {
            return null;
        }

        $ts = (int) $value;
        if ($ts <= 0) {
            return null;
        }

        return Carbon::createFromTimestamp($ts, $tz);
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
     *   truncated: false,
     *   cursor: null
     * }
     */
    private function failed(string $error, string $errorCode): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'error_code' => $errorCode,
            'provider' => CashbackOrderEvent::SOURCE_LG_WORKER,
            'parsed' => ['filename' => '', 'detected_columns' => [], 'rows' => []],
            'summary' => [],
            'fetched_pages' => 0,
            'total_available' => 0,
            'truncated' => false,
            'cursor' => null,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\ImportBatch;
use App\Models\User;
use Carbon\Carbon;

class AddLiveTagConversionSyncService
{
    public const MAX_PAGES = 25;

    public const PAGE_SIZE = 200;

    public function __construct(
        private readonly AddLiveTagClient $client,
        private readonly ShopeeReportImportService $importService,
    ) {}

    /**
     * Fetches paginated Shopee conversion items from AddLiveTag API and runs a zero-write dry-run preview.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   error: ?string,
     *   preview: ?array<string, mixed>,
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool
     * }
     */
    public function dryRun(array $filters = [], ?AppSetting $settings = null): array
    {
        $fetched = $this->fetchAndNormalize($filters, $settings);
        if (! $fetched['ok']) {
            return [
                'ok' => false,
                'error' => $fetched['error'],
                'preview' => null,
                'summary' => [],
                'fetched_pages' => 0,
                'total_available' => 0,
                'truncated' => false,
            ];
        }

        $preview = $this->importService->dryRunParsed($fetched['parsed']);

        return [
            'ok' => true,
            'error' => null,
            'preview' => $preview,
            'summary' => $fetched['summary'],
            'fetched_pages' => $fetched['fetched_pages'],
            'total_available' => $fetched['total_available'],
            'truncated' => $fetched['truncated'],
        ];
    }

    /**
     * Fetches paginated Shopee conversion items from AddLiveTag API and commits them into the cashback ledger.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   error: ?string,
     *   batch: ?ImportBatch,
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool
     * }
     */
    public function commit(array $filters = [], ?User $admin = null, ?AppSetting $settings = null): array
    {
        $fetched = $this->fetchAndNormalize($filters, $settings);
        if (! $fetched['ok']) {
            return [
                'ok' => false,
                'error' => $fetched['error'],
                'batch' => null,
                'summary' => [],
                'fetched_pages' => 0,
                'total_available' => 0,
                'truncated' => false,
            ];
        }

        if ($fetched['parsed']['rows'] === []) {
            return [
                'ok' => false,
                'error' => 'Không có đơn hàng nào từ AddLiveTag trong khoảng lọc đã chọn.',
                'batch' => null,
                'summary' => $fetched['summary'],
                'fetched_pages' => $fetched['fetched_pages'],
                'total_available' => $fetched['total_available'],
                'truncated' => $fetched['truncated'],
            ];
        }

        $batch = $this->importService->commitParsed($fetched['parsed'], $admin);

        AppSetting::current(fresh: true)->update([
            'addlivetag_last_conversion_sync_at' => now(),
        ]);

        return [
            'ok' => true,
            'error' => null,
            'batch' => $batch,
            'summary' => $fetched['summary'],
            'fetched_pages' => $fetched['fetched_pages'],
            'total_available' => $fetched['total_available'],
            'truncated' => $fetched['truncated'],
        ];
    }

    /**
     * Fetches paginated items from `addlivetag.com/api/v1/conversions.php?source=shopee&type=items`
     * and converts them to the canonical row structure expected by `ShopeeReportImportService`.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   error: ?string,
     *   parsed: array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>},
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool
     * }
     */
    private function fetchAndNormalize(array $filters, ?AppSetting $settings = null): array
    {
        $settings ??= AppSetting::current();
        if ($settings->effectiveShopeeDataApiKey() === '') {
            return $this->failedFetch('Chưa nhập AddLiveTag API Key chính trong Cài đặt hệ thống.');
        }

        $from = trim((string) ($filters['from'] ?? now('Asia/Ho_Chi_Minh')->subDays(7)->format('Y-m-d')));
        $to = trim((string) ($filters['to'] ?? now('Asia/Ho_Chi_Minh')->format('Y-m-d')));

        $queryBase = [
            'type' => 'items',
            'page_size' => self::PAGE_SIZE,
            'from' => $from,
            'to' => $to,
        ];

        foreach (['status', 'sub_id', 'order_id', 'account_id'] as $opt) {
            if (! empty($filters[$opt]) && (string) $filters[$opt] !== 'all') {
                $queryBase[$opt] = trim((string) $filters[$opt]);
            }
        }

        $allItems = [];
        $summary = [];
        $totalAvailable = 0;
        $fetchedPages = 0;
        $truncated = false;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $res = $this->client->fetchConversions([...$queryBase, 'page' => $page], $settings);
            if (! $res['ok']) {
                return $this->failedFetch($res['error'] ?? 'Lỗi khi gọi AddLiveTag Conversion API.');
            }

            $fetchedPages++;
            if ($page === 1) {
                $summary = $res['summary'];
                $totalAvailable = (int) ($res['meta']['total'] ?? count($res['data']));
            }

            $batchItems = $res['data'];
            foreach ($batchItems as $item) {
                $allItems[] = $item;
            }

            if ($batchItems === [] || ($page * self::PAGE_SIZE) >= $totalAvailable) {
                break;
            }

            if ($page === self::MAX_PAGES && ($page * self::PAGE_SIZE) < $totalAvailable) {
                $truncated = true;
            }
        }

        $rows = [];
        $seenBaseKeys = [];

        foreach ($allItems as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $orderId = trim((string) ($item['order_sn'] ?? $item['checkout_id'] ?? ''));
            $itemId = trim((string) ($item['item_id'] ?? ''));
            $itemName = trim((string) ($item['item_name'] ?? ''));

            // Per AddLiveTag docs: commission is gross before MCN fee; net = commission - mcn_fee.
            $grossComm = is_numeric($item['commission'] ?? null) ? (float) $item['commission'] : 0.0;
            $mcnFee = is_numeric($item['mcn_fee'] ?? null) ? (float) $item['mcn_fee'] : 0.0;
            $netCommFloat = max(0.0, $grossComm - $mcnFee);

            $orderAmount = is_numeric($item['order_value'] ?? null)
                ? (int) round((float) $item['order_value'])
                : (is_numeric($item['price'] ?? null) ? (int) round((float) $item['price']) : 0);

            // IMPORTANT: In AddLiveTag Conversion API, `paid` is treated like `pending` (paid by buyer, not yet completed).
            // Only `completed` (with complete_time > 0 or explicit status_code=completed) marks completion.
            $rawStatusCode = strtolower(trim((string) ($item['status_code'] ?? $item['status'] ?? 'pending')));
            $shopeeStatus = match ($rawStatusCode) {
                'completed', 'hoàn thành', 'da hoan thanh' => 'Completed',
                'cancelled', 'canceled', 'hủy', 'huỷ', 'không hợp lệ', 'invalid' => 'Cancelled',
                default => 'Pending',
            };

            $utm = trim((string) ($item['utm'] ?? ''));
            $subs = $utm !== ''
                ? ShopeeAffiliateService::parseSubIds($utm)
                : ['sub1' => null, 'sub2' => null, 'sub3' => null, 'sub4' => null, 'sub5' => null];
            if ($subs['sub1'] === null && ! empty($item['sub_id1'])) {
                $subs['sub1'] = mb_substr(trim((string) $item['sub_id1']), 0, 64);
            }

            $orderedAt = null;
            if (! empty($item['purchase_time']) && is_numeric($item['purchase_time']) && (int) $item['purchase_time'] > 0) {
                $orderedAt = Carbon::createFromTimestamp((int) $item['purchase_time'], 'Asia/Ho_Chi_Minh');
            }

            $uniqueKey = '';
            if ($orderId !== '') {
                $baseKey = sprintf('%s:%s:nomodel', $orderId, $itemId !== '' ? $itemId : 'noitem');
                $seenBaseKeys[$baseKey] = ($seenBaseKeys[$baseKey] ?? 0) + 1;
                $occurrence = $seenBaseKeys[$baseKey];
                $uniqueKey = $occurrence === 1 ? $baseKey : "{$baseKey}#{$occurrence}";
                if (strlen($uniqueKey) > 191) {
                    $uniqueKey = substr($uniqueKey, 0, 148).':'.sha1($uniqueKey);
                }
            }

            $rows[] = [
                'line_number' => $idx + 1,
                'unique_item_key' => $uniqueKey,
                'order_id' => $orderId,
                'item_id' => $itemId,
                'model_id' => '',
                'item_name' => $itemName,
                'shopee_status' => $shopeeStatus,
                'item_status' => null,
                'order_amount_vnd' => max(0, $orderAmount),
                'net_commission_float' => $netCommFloat,
                'net_commission_vnd' => (int) floor($netCommFloat),
                'sub1' => $subs['sub1'],
                'sub2' => $subs['sub2'],
                'sub3' => $subs['sub3'],
                'sub4' => $subs['sub4'],
                'sub5' => $subs['sub5'],
                'ordered_at' => $orderedAt,
                'raw_row' => $item,
            ];
        }

        $label = "addlivetag-api ({$from}..{$to})";

        return [
            'ok' => true,
            'error' => null,
            'parsed' => [
                'filename' => $label,
                'detected_columns' => [
                    'source' => 'AddLiveTag Conversion API (type=items)',
                    'order_id' => 'order_sn',
                    'net_commission_vnd' => 'commission - mcn_fee',
                    'sub_id' => 'utm / sub_id1',
                ],
                'rows' => $rows,
            ],
            'summary' => $summary,
            'fetched_pages' => $fetchedPages,
            'total_available' => $totalAvailable,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{ok: false, error: string, parsed: array{filename: string, detected_columns: array<never>, rows: array<never>}, summary: array<never>, fetched_pages: int, total_available: int, truncated: false}
     */
    private function failedFetch(string $error): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'parsed' => ['filename' => '', 'detected_columns' => [], 'rows' => []],
            'summary' => [],
            'fetched_pages' => 0,
            'total_available' => 0,
            'truncated' => false,
        ];
    }
}

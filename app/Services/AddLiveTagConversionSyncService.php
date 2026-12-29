<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ImportBatch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class AddLiveTagConversionSyncService
{
    public const MAX_PAGES = 25;

    public const PAGE_SIZE = 200;

    public const CHUNK_DAYS = 15;

    public const LOCK_KEY = 'shopee.conversion_sync';

    public const LOCK_SECONDS = 3600;

    public const IMPORT_RETENTION_HOURS = 24;

    private const LG_RESUME_CURSOR_KEY = '_order_sync_lg_conversion_cursor';

    public function __construct(
        private readonly AddLiveTagClient $client,
        private readonly ShopeeReportImportService $importService,
        private readonly ?ShopeeOpenApiConversionClient $openApiClient = null,
        private readonly ?ShopeeBrowserConversionClient $lgConversionClient = null,
        private readonly ?OrderCommissionResolver $commissionResolver = null,
    ) {}

    /**
     * Fetches paginated Shopee conversion items from the active provider (AddLiveTag or Shopee Open API)
     * and runs a zero-write dry-run preview.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   empty: bool,
     *   error: ?string,
     *   error_code: ?string,
     *   provider: string,
     *   preview: ?array<string, mixed>,
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool,
     *   digest: ?string
     * }
     */
    public function dryRun(array $filters = [], ?AppSetting $settings = null): array
    {
        $fetched = $this->fetchAndNormalize($filters, $settings);
        if (! $fetched['ok']) {
            return [
                'ok' => false,
                'empty' => false,
                'error' => $fetched['error'],
                'error_code' => $fetched['error_code'],
                'provider' => $fetched['provider'],
                'preview' => null,
                'summary' => [],
                'fetched_pages' => 0,
                'total_available' => 0,
                'truncated' => false,
                'digest' => null,
            ];
        }

        $preview = $this->importService->dryRunParsed($fetched['parsed']);

        return [
            'ok' => true,
            'empty' => $fetched['parsed']['rows'] === [],
            'error' => null,
            'error_code' => null,
            'provider' => $fetched['provider'],
            'preview' => $preview,
            'summary' => $fetched['summary'],
            'fetched_pages' => $fetched['fetched_pages'],
            'total_available' => $fetched['total_available'],
            'truncated' => $fetched['truncated'],
            'digest' => $this->rowsDigest($fetched['parsed']['rows']),
        ];
    }

    /**
     * Fetches paginated Shopee conversion items from the active provider and commits them into the cashback ledger.
     * Guarded by an atomic cache lock to prevent overlapping concurrent commits.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ok: bool,
     *   empty: bool,
     *   error: ?string,
     *   error_code: ?string,
     *   provider: string,
     *   batch: ?ImportBatch,
     *   summary: array<string, mixed>,
     *   fetched_pages: int,
     *   total_available: int,
     *   truncated: bool,
     *   partial: bool,
     *   digest: ?string
     * }
     */
    public function commit(array $filters = [], ?User $admin = null, ?AppSetting $settings = null, ?string $expectedDigest = null): array
    {
        $settings ??= AppSetting::current();
        $resolvedProvider = $this->resolveProvider($filters, $settings);
        $providerSource = match ($resolvedProvider) {
            'lg_worker' => CashbackOrderEvent::SOURCE_LG_WORKER,
            'shopee_open_api' => CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
            default => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
        };

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [
                'ok' => false,
                'empty' => false,
                'error' => 'Đang có một tiến trình đồng bộ đơn hàng khác chạy song song. Vui lòng thử lại sau ít phút.',
                'error_code' => 'locked',
                'provider' => $providerSource,
                'batch' => null,
                'summary' => [],
                'fetched_pages' => 0,
                'total_available' => 0,
                'truncated' => false,
                'partial' => false,
                'digest' => null,
            ];
        }

        $heartbeat = function () use ($lock): bool {
            if (! method_exists($lock, 'refresh')) {
                return true;
            }

            if ($lock->refresh(self::LOCK_SECONDS)) {
                return true;
            }

            // MySQL reports 0 affected rows when the new expiry equals the current one
            // (e.g. refresh within the same second), even though the lock is still ours.
            return method_exists($lock, 'isOwnedByCurrentProcess')
                && $lock->isOwnedByCurrentProcess();
        };

        $startedAt = hrtime(true);
        $tz = 'Asia/Ho_Chi_Minh';
        $allTime = ! empty($filters['all_time']);
        $defaultFrom = $allTime
            ? now($tz)->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d')
            : now($tz)->subDays($settings->effectiveShopeeOrderSyncLookbackDays())->format('Y-m-d');
        $from = trim((string) ($filters['from'] ?? $defaultFrom));
        $to = trim((string) ($filters['to'] ?? now($tz)->format('Y-m-d')));

        if ($allTime) {
            $filters['from'] = $from;
            $filters['to'] = $to;
        }

        $storedLgCursor = ($allTime && $resolvedProvider === 'lg_worker')
            ? $this->storedLgCursor($settings)
            : null;
        $hasFilterNarrowing = $this->hasNarrowingFilters($filters);
        $rangeNarrowed = $allTime && ($storedLgCursor !== null
            ? ! $storedLgCursor['full_history']
            : $this->isNarrowedHistoryRange($from, $to));
        $fullHistoryForCursor = $allTime && ! $hasFilterNarrowing && ! $rangeNarrowed;

        try {
            $fetched = $this->fetchAndNormalize($filters, $settings, $heartbeat);
            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            if (! $fetched['ok']) {
                $settings->recordOrderSyncTelemetry(
                    status: 'error',
                    source: $fetched['provider'],
                    error: $fetched['error'],
                    errorCode: $fetched['error_code'],
                    summary: [
                        'from' => $from,
                        'to' => $to,
                        'duration_ms' => $durationMs,
                    ],
                    markReconciled: false,
                );

                return [
                    'ok' => false,
                    'empty' => false,
                    'error' => $fetched['error'],
                    'error_code' => $fetched['error_code'],
                    'provider' => $fetched['provider'],
                    'batch' => null,
                    'summary' => [],
                    'fetched_pages' => 0,
                    'total_available' => 0,
                    'truncated' => false,
                    'partial' => false,
                    'digest' => null,
                ];
            }

            $digest = $this->rowsDigest($fetched['parsed']['rows']);
            if ($expectedDigest !== null && $expectedDigest !== '' && ! hash_equals($expectedDigest, $digest)) {
                $error = 'Dữ liệu nguồn đã thay đổi so với bản xem trước. Vui lòng chạy lại xem trước trước khi ghi.';
                $settings->recordOrderSyncTelemetry(
                    status: 'error',
                    source: $fetched['provider'],
                    error: $error,
                    errorCode: 'preview_mismatch',
                    summary: [
                        'from' => $from,
                        'to' => $to,
                        'duration_ms' => $durationMs,
                    ],
                    markReconciled: false,
                );

                return [
                    'ok' => false,
                    'empty' => false,
                    'error' => $error,
                    'error_code' => 'preview_mismatch',
                    'provider' => $fetched['provider'],
                    'batch' => null,
                    'summary' => [],
                    'fetched_pages' => $fetched['fetched_pages'],
                    'total_available' => $fetched['total_available'],
                    'truncated' => $fetched['truncated'],
                    'partial' => true,
                    'digest' => $digest,
                ];
            }

            $nextCursor = $fetched['cursor'] ?? null;
            $complete = array_key_exists('complete', $fetched)
                ? (bool) $fetched['complete']
                : ! $fetched['truncated'];
            $sessionLost = (bool) ($fetched['session_lost'] ?? false);
            $partial = $fetched['truncated'] || ! $complete || $sessionLost || $nextCursor !== null || $hasFilterNarrowing || $rangeNarrowed;
            $markReconciled = ! $partial;
            $markInitialBackfill = $allTime && ! $partial;

            if ($fetched['parsed']['rows'] === []) {
                if ($allTime && $resolvedProvider === 'lg_worker') {
                    $this->storeLgCursor($nextCursor, $fullHistoryForCursor);
                }

                $settings->recordOrderSyncTelemetry(
                    status: 'empty',
                    source: $fetched['provider'],
                    error: null,
                    errorCode: null,
                    summary: [
                        'from' => $from,
                        'to' => $to,
                        'all_time' => $allTime,
                        'total_rows' => 0,
                        'inserted_rows' => 0,
                        'updated_rows' => 0,
                        'cancelled_rows' => 0,
                        'clawback_rows' => 0,
                        'skipped_rows' => 0,
                        'total_delta_vnd' => 0,
                        'fetched_pages' => $fetched['fetched_pages'],
                        'truncated' => $fetched['truncated'],
                        'partial' => $partial,
                        'duration_ms' => $durationMs,
                    ],
                    markReconciled: $markReconciled,
                    markInitialBackfill: $markInitialBackfill,
                );

                return [
                    'ok' => true,
                    'empty' => true,
                    'error' => null,
                    'error_code' => null,
                    'provider' => $fetched['provider'],
                    'batch' => null,
                    'summary' => $fetched['summary'],
                    'fetched_pages' => $fetched['fetched_pages'],
                    'total_available' => $fetched['total_available'],
                    'truncated' => $fetched['truncated'],
                    'partial' => $partial,
                    'digest' => $digest,
                ];
            }

            if (! $heartbeat()) {
                $error = 'Mất quyền sở hữu khóa đồng bộ đơn hàng. Tiến trình đã dừng để tránh ghi chồng dữ liệu.';
                $settings->recordOrderSyncTelemetry(
                    status: 'error',
                    source: $fetched['provider'],
                    error: $error,
                    errorCode: 'lock_lost',
                    summary: [
                        'from' => $from,
                        'to' => $to,
                        'duration_ms' => $durationMs,
                    ],
                    markReconciled: false,
                );

                return [
                    'ok' => false,
                    'empty' => false,
                    'error' => $error,
                    'error_code' => 'lock_lost',
                    'provider' => $fetched['provider'],
                    'batch' => null,
                    'summary' => [],
                    'fetched_pages' => $fetched['fetched_pages'],
                    'total_available' => $fetched['total_available'],
                    'truncated' => $fetched['truncated'],
                    'partial' => true,
                    'digest' => $digest,
                ];
            }

            $batch = $this->importService->commitParsed($fetched['parsed'], $admin, $markReconciled);
            $summaryJson = is_array($batch->summary_json) ? $batch->summary_json : [];
            $errorRows = isset($summaryJson['error_rows']) && is_numeric($summaryJson['error_rows'])
                ? (int) $summaryJson['error_rows']
                : count(is_array($summaryJson['errors'] ?? null) ? $summaryJson['errors'] : []);
            // Unchanged rows (skipped_rows > 0, error_rows === 0) are healthy idempotent syncs, not failures.
            $allRowsFailed = (int) $batch->total_rows > 0 && $errorRows >= (int) $batch->total_rows;
            if ($allRowsFailed) {
                $partial = true;
                $markReconciled = false;
                $markInitialBackfill = false;
            } elseif ($allTime && $resolvedProvider === 'lg_worker' && ! $sessionLost) {
                $this->storeLgCursor($nextCursor, $fullHistoryForCursor);
            }
            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            $settings->recordOrderSyncTelemetry(
                status: 'ok',
                source: $fetched['provider'],
                error: null,
                errorCode: null,
                summary: [
                    'from' => $from,
                    'to' => $to,
                    'all_time' => $allTime,
                    'batch_id' => $batch->id,
                    'total_rows' => $batch->total_rows,
                    'inserted_rows' => $batch->inserted_rows,
                    'updated_rows' => $batch->updated_rows,
                    'cancelled_rows' => $batch->cancelled_rows,
                    'clawback_rows' => $batch->clawback_rows,
                    'skipped_rows' => $batch->skipped_rows,
                    'total_delta_vnd' => $batch->total_delta_vnd,
                    'fetched_pages' => $fetched['fetched_pages'],
                    'truncated' => $fetched['truncated'],
                    'partial' => $partial,
                    'duration_ms' => $durationMs,
                ],
                markReconciled: $markReconciled,
                markInitialBackfill: $markInitialBackfill,
            );

            return [
                'ok' => true,
                'empty' => false,
                'error' => null,
                'error_code' => null,
                'provider' => $fetched['provider'],
                'batch' => $batch,
                'summary' => $fetched['summary'],
                'fetched_pages' => $fetched['fetched_pages'],
                'total_available' => $fetched['total_available'],
                'truncated' => $fetched['truncated'],
                'partial' => $partial,
                'digest' => $digest,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Resolves active sync provider:
     * In `auto` mode, prefers local LG Shopee Worker when provisioned on the host (with active affiliate account),
     * otherwise AddLiveTag primary key first, falling back to Shopee Open API when AddLiveTag is unconfigured.
     *
     * @param  array<string, mixed>  $filters
     */
    public function resolveProvider(array $filters = [], ?AppSetting $settings = null): string
    {
        $settings ??= AppSetting::current();
        $requested = trim((string) ($filters['provider'] ?? ''));
        $mode = in_array($requested, ['auto', 'lg_worker', 'addlivetag', 'shopee_open_api'], true)
            ? $requested
            : $settings->effectiveShopeeOrderSyncProvider();

        if (in_array($mode, ['lg_worker', 'addlivetag', 'shopee_open_api'], true)) {
            return $mode;
        }

        $lgClient = $this->lgConversionClient ?? app(ShopeeBrowserConversionClient::class);
        if ($lgClient->isAvailable()) {
            return 'lg_worker';
        }

        if ($settings->effectiveShopeeDataApiKey() !== '') {
            return 'addlivetag';
        }

        if ($settings->isShopeeOpenApiConfigured()) {
            return 'shopee_open_api';
        }

        return 'addlivetag';
    }

    /**
     * Fetches normalized conversion rows for historical reconciliation using caller-supplied
     * filters/cursor without reading or modifying the recent-sync LG cursor.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function fetchWindowForReconciliation(array $filters, ?AppSetting $settings = null, ?callable $heartbeat = null): array
    {
        $settings ??= AppSetting::current();
        $provider = $this->resolveProvider($filters, $settings);

        if ($provider === 'lg_worker') {
            return ($this->lgConversionClient ?? app(ShopeeBrowserConversionClient::class))
                ->fetchNormalizedConversions($filters, $settings, $heartbeat);
        }

        if ($provider === 'shopee_open_api') {
            return ($this->openApiClient ?? app(ShopeeOpenApiConversionClient::class))
                ->fetchNormalizedConversions($filters, $settings, $heartbeat);
        }

        return $this->fetchFromAddLiveTag($filters, $settings, $heartbeat);
    }

    /**
     * Dispatches fetch & normalization to the resolved provider.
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
    private function fetchAndNormalize(array $filters, ?AppSetting $settings = null, ?callable $heartbeat = null): array
    {
        $settings ??= AppSetting::current();
        if (! empty($filters['all_time'])) {
            $tz = 'Asia/Ho_Chi_Minh';
            $filters['from'] = trim((string) ($filters['from'] ?? now($tz)->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d')));
            $filters['to'] = trim((string) ($filters['to'] ?? now($tz)->format('Y-m-d')));
        }

        $provider = $this->resolveProvider($filters, $settings);

        if ($provider === 'lg_worker') {
            if (! empty($filters['all_time']) && empty($filters['cursor'])) {
                $stored = $this->storedLgCursor($settings);
                if ($stored !== null) {
                    $filters['cursor'] = $stored['cursor'];
                }
            }

            return ($this->lgConversionClient ?? app(ShopeeBrowserConversionClient::class))
                ->fetchNormalizedConversions($filters, $settings, $heartbeat);
        }

        if ($provider === 'shopee_open_api') {
            return ($this->openApiClient ?? app(ShopeeOpenApiConversionClient::class))
                ->fetchNormalizedConversions($filters, $settings, $heartbeat);
        }

        return $this->fetchFromAddLiveTag($filters, $settings, $heartbeat);
    }

    /**
     * Fetches paginated items from `addlivetag.com/api/v1/conversions.php?source=shopee&type=items`
     * (chunking >15-day lookback windows cleanly) and converts them into canonical rows.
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
    private function fetchFromAddLiveTag(array $filters, AppSetting $settings, ?callable $heartbeat = null): array
    {
        if ($settings->effectiveShopeeDataApiKey() === '') {
            return $this->failedFetch(
                'Chưa nhập AddLiveTag API Key chính (hoặc Shopee Open API) trong Cài đặt hệ thống.',
                'unconfigured',
                CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            );
        }

        $tz = 'Asia/Ho_Chi_Minh';
        $from = trim((string) ($filters['from'] ?? now($tz)->subDays($settings->effectiveShopeeOrderSyncLookbackDays())->format('Y-m-d')));
        $to = trim((string) ($filters['to'] ?? now($tz)->format('Y-m-d')));

        $slices = $this->splitDateSlices($from, $to, self::CHUNK_DAYS, $tz);
        if ($slices === null) {
            return $this->failedFetch(
                'Khoảng ngày đồng bộ không hợp lệ (cần định dạng YYYY-MM-DD và từ ngày <= đến ngày).',
                'invalid_range',
                CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            );
        }

        $queryExtras = [
            'type' => 'items',
            'page_size' => self::PAGE_SIZE,
        ];

        foreach (['status', 'sub_id', 'order_id', 'account_id'] as $opt) {
            if (! empty($filters[$opt]) && (string) $filters[$opt] !== 'all') {
                $queryExtras[$opt] = trim((string) $filters[$opt]);
            }
        }

        $allItems = [];
        $summary = [];
        $totalAvailable = 0;
        $fetchedPages = 0;
        $truncated = false;

        foreach ($slices as [$sliceFrom, $sliceTo]) {
            $chunkTotal = null;
            $chunkCount = 0;

            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                if ($heartbeat !== null && ! $heartbeat()) {
                    return $this->failedFetch(
                        'Mất quyền sở hữu khóa đồng bộ đơn hàng. Tiến trình đã dừng để tránh ghi chồng dữ liệu.',
                        'lock_lost',
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                    );
                }

                $res = $this->client->fetchConversions([
                    ...$queryExtras,
                    'from' => $sliceFrom,
                    'to' => $sliceTo,
                    'page' => $page,
                ], $settings);

                if (! $res['ok']) {
                    return $this->failedFetch(
                        $res['error'] ?? 'Lỗi khi gọi AddLiveTag Conversion API.',
                        $res['error_code'] ?? 'api_error',
                        CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                    );
                }

                $fetchedPages++;
                $batchItems = $res['data'];
                $batchCount = count($batchItems);

                if ($page === 1) {
                    $summary = $this->mergeSummaries($summary, $res['summary']);
                    if (isset($res['meta']['total']) && is_numeric($res['meta']['total'])) {
                        $chunkTotal = (int) $res['meta']['total'];
                    }
                }

                foreach ($batchItems as $item) {
                    $allItems[] = $item;
                }
                $chunkCount += $batchCount;

                if ($batchCount === 0) {
                    break;
                }

                if ($chunkTotal !== null) {
                    if (($page * self::PAGE_SIZE) >= $chunkTotal) {
                        break;
                    }
                    if ($page === self::MAX_PAGES) {
                        $truncated = true;
                    }
                } else {
                    // When meta.total is absent, continue paging on full pages until a short/empty page arrives.
                    if ($batchCount < self::PAGE_SIZE) {
                        break;
                    }
                    if ($page === self::MAX_PAGES) {
                        $truncated = true;
                    }
                }
            }

            if ($chunkTotal !== null && $chunkCount < $chunkTotal) {
                $truncated = true;
            }

            $totalAvailable += $chunkTotal ?? $chunkCount;
        }

        $rows = [];
        $seenBaseKeys = [];
        $resolver = $this->commissionResolver ?? app(OrderCommissionResolver::class);

        foreach ($allItems as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $orderId = trim((string) ($item['order_sn'] ?? $item['order_id'] ?? $item['checkout_id'] ?? ''));
            $itemId = trim((string) ($item['item_id'] ?? ''));
            $modelId = trim((string) ($item['model_id'] ?? ''));
            $itemName = trim((string) ($item['item_name'] ?? ''));

            $resolved = $resolver->resolveAddLiveTagItem($item);

            $orderAmount = is_numeric($item['order_value'] ?? null)
                ? (int) round((float) $item['order_value'])
                : (is_numeric($item['price'] ?? null) ? (int) round((float) $item['price']) : 0);

            $buyerType = filled($item['buyer_type'] ?? null)
                ? mb_substr(trim((string) $item['buyer_type']), 0, 32)
                : null;

            $rawQty = $item['qty'] ?? $item['quantity'] ?? null;
            $quantity = is_numeric($rawQty) && (int) $rawQty > 0 ? (int) $rawQty : 1;

            // Populate affiliate_id ONLY from explicit affiliate_id / aff_id (never AddLiveTag internal account_id).
            $rawAffiliateId = $item['affiliate_id'] ?? $item['aff_id'] ?? null;
            $affiliateId = is_string($rawAffiliateId) || is_int($rawAffiliateId)
                ? (trim((string) $rawAffiliateId) !== '' ? mb_substr(trim((string) $rawAffiliateId), 0, 32) : null)
                : null;

            $utm = trim((string) ($item['utm'] ?? ''));
            $subs = $utm !== ''
                ? ShopeeAffiliateService::parseSubIds($utm)
                : ['sub1' => null, 'sub2' => null, 'sub3' => null, 'sub4' => null, 'sub5' => null];
            for ($slot = 1; $slot <= 5; $slot++) {
                $subKey = 'sub'.$slot;
                $apiKey = 'sub_id'.$slot;
                if ($subs[$subKey] === null && ! empty($item[$apiKey])) {
                    $clean = trim((string) $item[$apiKey]);
                    if ($clean !== '' && $clean !== '-' && $clean !== '--') {
                        $subs[$subKey] = mb_substr($clean, 0, 64);
                    }
                }
            }

            $clickedAt = $this->fromUnixSeconds($item['click_time'] ?? null, $tz);
            $orderedAt = $this->fromUnixSeconds($item['purchase_time'] ?? null, $tz);
            $completedAt = $this->fromUnixSeconds($item['complete_time'] ?? null, $tz);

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
            }

            $rows[] = [
                'line_number' => $idx + 1,
                'unique_item_key' => $uniqueKey,
                'order_id' => $orderId,
                'shop_id' => $resolved['shop_id'],
                'item_id' => $itemId,
                'model_id' => $modelId,
                'item_name' => $itemName,
                'item_image_url' => $resolved['item_image_url'],
                'item_image_source' => $resolved['item_image_source'],
                'quantity' => $quantity,
                'buyer_type' => $buyerType,
                'shopee_status' => $resolved['shopee_status'],
                'item_status' => $resolved['shopee_item_status'],
                'shopee_item_status' => $resolved['shopee_item_status'],
                'fraud_status' => $resolved['fraud_status'],
                'invalid_reason' => $resolved['invalid_reason'],
                'affiliate_id' => $affiliateId,
                'order_amount_vnd' => max(0, $orderAmount),
                'gross_commission_vnd' => $resolved['gross_commission_vnd'],
                'shopee_commission_vnd' => $resolved['shopee_commission_vnd'],
                'xtra_commission_vnd' => $resolved['xtra_commission_vnd'],
                'mcn_fee_vnd' => $resolved['has_mcn_fee'] ? $resolved['mcn_fee_vnd'] : null,
                'has_net_commission' => $resolved['has_net_commission'],
                'net_commission_float' => $resolved['net_commission_float'],
                'net_commission_vnd' => $resolved['net_commission_vnd'],
                'commission_certainty' => $resolved['commission_certainty'],
                'commission_certainty_reason' => $resolved['commission_certainty_reason'],
                'commission_source' => $resolved['commission_source'],
                'commission_confirmed_zero' => $resolved['commission_confirmed_zero'],
                'sub1' => $subs['sub1'],
                'sub2' => $subs['sub2'],
                'sub3' => $subs['sub3'],
                'sub4' => $subs['sub4'],
                'sub5' => $subs['sub5'],
                'clicked_at' => $clickedAt,
                'ordered_at' => $orderedAt,
                'completed_at' => $completedAt,
                'sync_source' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
                'raw_row' => $item,
            ];
        }

        $label = "addlivetag-api ({$from}..{$to})";

        return [
            'ok' => true,
            'error' => null,
            'error_code' => null,
            'provider' => CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            'parsed' => [
                'filename' => $label,
                'detected_columns' => [
                    'source' => 'AddLiveTag Conversion API (type=items)',
                    'order_id' => 'order_sn',
                    'net_commission_vnd' => 'commission - mcn_fee',
                    'sub_id' => 'utm / sub_id1..5',
                ],
                'rows' => $rows,
            ],
            'summary' => $summary,
            'fetched_pages' => $fetchedPages,
            'total_available' => $totalAvailable,
            'truncated' => $truncated,
            'complete' => ! $truncated,
            'session_lost' => false,
        ];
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
     * Splits date ranges longer than $chunkDays into inclusive slices.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private function splitDateSlices(string $from, string $to, int $chunkDays, string $tz): ?array
    {
        try {
            $start = Carbon::createFromFormat('!Y-m-d', $from, $tz);
            $end = Carbon::createFromFormat('!Y-m-d', $to, $tz);
        } catch (Throwable) {
            return null;
        }

        if (! $start instanceof Carbon || ! $end instanceof Carbon
            || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
            || $start->greaterThan($end)) {
            return null;
        }

        $start = $start->startOfDay();
        $end = $end->startOfDay();

        $slices = [];
        $cursor = $start->copy();

        while ($cursor->lessThanOrEqualTo($end)) {
            $sliceEnd = $cursor->copy()->addDays($chunkDays - 1);
            if ($sliceEnd->greaterThan($end)) {
                $sliceEnd = $end->copy();
            }

            $slices[] = [$cursor->format('Y-m-d'), $sliceEnd->format('Y-m-d')];
            $cursor = $sliceEnd->copy()->addDay();
        }

        return $slices;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasNarrowingFilters(array $filters): bool
    {
        $status = trim((string) ($filters['status'] ?? ''));

        return ($status !== '' && $status !== 'all')
            || trim((string) ($filters['sub_id'] ?? '')) !== ''
            || trim((string) ($filters['order_id'] ?? '')) !== ''
            || trim((string) ($filters['account_id'] ?? '')) !== '';
    }

    private function isNarrowedHistoryRange(string $from, string $to): bool
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $now = now($tz);

        return $from !== $now->copy()->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d')
            || $to !== $now->format('Y-m-d');
    }

    /**
     * @return array{cursor: array<string, mixed>, full_history: bool}|null
     */
    private function storedLgCursor(AppSetting $settings): ?array
    {
        $stored = $settings->extra(self::LG_RESUME_CURSOR_KEY);
        if (! is_array($stored) || ! is_array($stored['cursor'] ?? null)) {
            return null;
        }

        $cursor = $stored['cursor'];
        if (! is_int($cursor['from_ts'] ?? null) || ! is_int($cursor['to_ts'] ?? null)
            || ! is_array($cursor['windows'] ?? null) || $cursor['windows'] === []) {
            return null;
        }

        return [
            'cursor' => $cursor,
            'full_history' => (bool) ($stored['full_history'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    private function storeLgCursor(?array $cursor, bool $fullHistory): void
    {
        $settings = AppSetting::current(fresh: true);
        $extra = $settings->extraSettings();

        if ($cursor === null) {
            unset($extra[self::LG_RESUME_CURSOR_KEY]);
        } else {
            $extra[self::LG_RESUME_CURSOR_KEY] = [
                'cursor' => $cursor,
                'full_history' => $fullHistory,
            ];
        }

        $settings->forceFill(['extra_settings' => $extra])->save();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function rowsDigest(array $rows): string
    {
        return hash('sha256', serialize($rows));
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeSummaries(array $base, array $incoming): array
    {
        if ($base === []) {
            return $incoming;
        }

        $merged = $base;
        foreach (['orders', 'gmv', 'estimated_total_commission', 'clicks'] as $sumKey) {
            if (isset($incoming[$sumKey]) && is_numeric($incoming[$sumKey])) {
                $merged[$sumKey] = (is_numeric($merged[$sumKey] ?? null) ? (float) $merged[$sumKey] : 0.0)
                    + (float) $incoming[$sumKey];
            }
        }

        if (isset($merged['clicks'], $merged['orders']) && (float) $merged['clicks'] > 0) {
            $merged['conversion_rate'] = round(((float) $merged['orders'] / (float) $merged['clicks']) * 100, 2);
        }

        return $merged;
    }

    private function fromUnixSeconds(mixed $raw, string $tz): ?Carbon
    {
        if (! is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $raw, $tz);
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
    private function failedFetch(string $error, string $errorCode, string $provider): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'error_code' => $errorCode,
            'provider' => $provider,
            'parsed' => ['filename' => '', 'detected_columns' => [], 'rows' => []],
            'summary' => [],
            'fetched_pages' => 0,
            'total_available' => 0,
            'truncated' => false,
            'complete' => false,
            'session_lost' => false,
        ];
    }
}

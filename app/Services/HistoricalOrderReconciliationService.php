<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class HistoricalOrderReconciliationService
{
    private const DEFAULT_RECHECK_HOURS = 6;

    private const IMAGE_RECHECK_DAYS = 7;

    public function __construct(
        private readonly AddLiveTagConversionSyncService $syncService,
        private readonly ShopeeReportImportService $importService,
        private readonly OrderCommissionResolver $commissionResolver,
        private readonly OrderImageResolver $imageResolver,
        private readonly LedgerIntegrity $ledgerIntegrity,
    ) {}

    /**
     * Runs one bounded historical reconciliation pass: offline raw re-evaluation first, then a
     * cursor-backed network sweep. A shared sync lock prevents concurrent wallet mutations.
     *
     * @return array<string, mixed>
     */
    public function run(
        bool $dryRun = false,
        ?int $maxDays = null,
        ?int $batchSize = null,
        bool $includeNetwork = true,
    ): array {
        $settings = AppSetting::current(fresh: true);
        if (! $settings->isHistoricalReconcileEnabled()) {
            return ['ok' => true, 'skipped' => 'disabled', 'checked' => 0, 'updated' => 0, 'delta_vnd' => 0];
        }

        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, AddLiveTagConversionSyncService::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['ok' => true, 'skipped' => 'locked', 'checked' => 0, 'updated' => 0, 'delta_vnd' => 0];
        }

        $heartbeat = function () use ($lock): bool {
            if (! method_exists($lock, 'refresh')) {
                return true;
            }
            if ($lock->refresh(AddLiveTagConversionSyncService::LOCK_SECONDS)) {
                return true;
            }

            return method_exists($lock, 'isOwnedByCurrentProcess') && $lock->isOwnedByCurrentProcess();
        };

        $startedAt = hrtime(true);
        $maxDays = max(30, min(730, $maxDays ?? $settings->effectiveHistoricalReconcileMaxDays()));
        $batchSize = max(10, min(500, $batchSize ?? $settings->effectiveHistoricalReconcileBatchSize()));
        $stats = [
            'checked' => 0,
            'updated' => 0,
            'delta_vnd' => 0,
            'blocked' => 0,
            'batches' => 0,
            'image_backfilled' => 0,
            'ledger_ok' => true,
        ];

        try {
            $imageCursor = $this->backfillImages($settings, $batchSize, $stats);
            $this->reconcileStoredRaw($settings, $heartbeat, $dryRun, $batchSize, $stats);

            $state = $settings->historicalReconcileState();
            $cursor = is_array($state['cursor'] ?? null) ? $state['cursor'] : null;
            $windowFrom = is_string($state['window_from'] ?? null) ? $state['window_from'] : null;
            $windowTo = is_string($state['window_to'] ?? null) ? $state['window_to'] : null;

            $networkSummary = null;
            if ($includeNetwork && $heartbeat()) {
                if ($cursor === null || $windowFrom === null || $windowTo === null) {
                    $window = $this->determineNetworkWindow($settings, $maxDays);
                    if ($window !== null) {
                        $windowFrom = $window['from'];
                        $windowTo = $window['to'];
                        $cursor = null;
                    }
                }

                if ($windowFrom !== null && $windowTo !== null) {
                    $networkSummary = $this->runNetworkSweep(
                        $settings,
                        $windowFrom,
                        $windowTo,
                        $cursor,
                        $heartbeat,
                        $dryRun,
                        $batchSize,
                        $stats,
                    );
                }
            }

            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
            $defaultStatus = ($state['status'] ?? null) === 'in_progress' && is_array($state['cursor'] ?? null)
                ? 'in_progress'
                : ($dryRun ? 'dry_run' : 'completed');
            $patch = [
                'status' => $networkSummary['status'] ?? $defaultStatus,
                'processed_batches' => (int) $state['processed_batches'] + $stats['batches'],
                'total_checked' => (int) $state['total_checked'] + $stats['checked'],
                'total_updated' => (int) $state['total_updated'] + $stats['updated'],
                'total_delta_vnd' => (int) $state['total_delta_vnd'] + $stats['delta_vnd'],
                'anomaly_blocked_count' => (int) $state['anomaly_blocked_count'] + $stats['blocked'],
                'last_run_at' => now()->toIso8601String(),
                'image_backfill_after_id' => $imageCursor,
                'last_error' => null,
                'last_error_code' => null,
            ];
            if (is_array($networkSummary)) {
                $patch['cursor'] = $networkSummary['cursor'];
                $patch['window_from'] = $networkSummary['window_from'];
                $patch['window_to'] = $networkSummary['window_to'];
                if (($networkSummary['status'] ?? null) === 'completed') {
                    $patch['last_completed_at'] = now()->toIso8601String();
                }
            }
            if ($dryRun) {
                $patch['dry_run_summary'] = [
                    'at' => now()->toIso8601String(),
                    'checked' => $stats['checked'],
                    'updated' => $stats['updated'],
                    'delta_vnd' => $stats['delta_vnd'],
                    'blocked' => $stats['blocked'],
                ];
            }
            if (is_string($networkSummary['error'] ?? null) && $networkSummary['error'] !== '') {
                $patch['status'] = $networkSummary['status'] ?? 'error';
                $patch['last_error'] = $networkSummary['error'];
                $patch['last_error_code'] = $networkSummary['error_code'] ?? 'api_error';
                $patch['cursor'] = $networkSummary['cursor'] ?? $cursor;
                $patch['window_from'] = $networkSummary['window_from'] ?? $windowFrom;
                $patch['window_to'] = $networkSummary['window_to'] ?? $windowTo;
            }

            $settings->updateHistoricalReconcileState($patch);

            return array_merge([
                'ok' => ! isset($networkSummary['error']),
                'duration_ms' => $durationMs,
                'status' => $patch['status'],
                'processed_batches' => $stats['batches'],
                'checked' => $stats['checked'],
                'updated' => $stats['updated'],
                'delta_vnd' => $stats['delta_vnd'],
                'blocked' => $stats['blocked'],
                'image_backfilled' => $stats['image_backfilled'],
                'cursor' => $networkSummary['cursor'] ?? null,
                'window_from' => $networkSummary['window_from'] ?? $windowFrom,
                'window_to' => $networkSummary['window_to'] ?? $windowTo,
            ], is_string($networkSummary['error'] ?? null) ? ['error' => $networkSummary['error'], 'error_code' => $networkSummary['error_code'] ?? 'api_error'] : []);
        } catch (Throwable $e) {
            report($e);
            $settings->updateHistoricalReconcileState([
                'status' => 'error',
                'last_error' => mb_substr(trim($e->getMessage()), 0, 500),
                'last_error_code' => 'exception',
                'last_run_at' => now()->toIso8601String(),
            ]);

            return [
                'ok' => false,
                'status' => 'error',
                'error' => 'Không thể chạy đối soát lịch sử: '.$e->getMessage(),
                'error_code' => 'exception',
                'checked' => $stats['checked'],
                'updated' => $stats['updated'],
                'delta_vnd' => $stats['delta_vnd'],
                'blocked' => $stats['blocked'],
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function backfillImages(AppSetting $settings, int $batchSize, array &$stats): int
    {
        $afterId = (int) ($settings->historicalReconcileState()['image_backfill_after_id'] ?? 0);
        $orders = CashbackOrder::query()
            ->where('id', '>', $afterId)
            ->where(function ($query): void {
                $query->whereNull('item_image_url')
                    ->orWhere('item_image_url', '');
            })
            ->orderBy('id')
            ->limit($batchSize)
            ->get();

        if ($orders->isEmpty()) {
            return 0;
        }

        $stats['image_backfilled'] += $this->imageResolver->backfillStoredImages($orders);

        return $orders->count() < $batchSize ? 0 : (int) $orders->max('id');
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function reconcileStoredRaw(
        AppSetting $settings,
        callable $heartbeat,
        bool $dryRun,
        int $batchSize,
        array &$stats,
    ): void {
        $cutoff = now()->subHours(self::DEFAULT_RECHECK_HOURS);
        $rows = [];

        CashbackOrder::query()
            ->whereNotNull('user_id')
            ->whereNotNull('raw_row_json')
            ->whereIn('payout_status', [
                CashbackOrder::PAYOUT_PENDING,
                CashbackOrder::PAYOUT_READY,
                CashbackOrder::PAYOUT_UNLOCKED,
            ])
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('last_reconciled_checked_at')
                    ->orWhere('last_reconciled_checked_at', '<', $cutoff);
            })
            ->orderBy('id')
            ->chunkById(min(100, $batchSize), function ($orders) use (&$rows, &$stats, $settings, $dryRun, $heartbeat, $batchSize): void {
                foreach ($orders as $order) {
                    if (! $heartbeat()) {
                        return;
                    }
                    $resolved = $this->commissionResolver->resolveFromStoredOrder($order);
                    if ($resolved === null) {
                        continue;
                    }
                    $rows[] = $this->rowFromStoredResolution($order, $resolved);
                    if (count($rows) >= $batchSize) {
                        $stats['batches']++;
                        $result = $this->applyPreflightedRows($settings, $rows, $dryRun, 'historical-stored');
                        $this->mergeStats($stats, $result);
                        $rows = [];
                    }
                }
            });

        if ($rows !== []) {
            $stats['batches']++;
            $result = $this->applyPreflightedRows($settings, $rows, $dryRun, 'historical-stored');
            $this->mergeStats($stats, $result);
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array{status: string, cursor: ?array<string, mixed>, window_from: string, window_to: string, error: ?string, error_code: ?string}
     */
    private function runNetworkSweep(
        AppSetting $settings,
        string $windowFrom,
        string $windowTo,
        ?array $cursor,
        callable $heartbeat,
        bool $dryRun,
        int $batchSize,
        array &$stats,
    ): array {
        $provider = $this->syncService->resolveProvider([], $settings);
        $filters = [
            'from' => $windowFrom,
            'to' => $windowTo,
            'provider' => $provider,
        ];
        if ($cursor !== null) {
            $filters['cursor'] = $cursor;
        }

        $fetched = $this->syncService->fetchWindowForReconciliation($filters, $settings, $heartbeat);
        if (! $fetched['ok']) {
            return [
                'status' => 'error',
                'cursor' => $cursor,
                'window_from' => $windowFrom,
                'window_to' => $windowTo,
                'error' => (string) ($fetched['error'] ?? 'Không thể tải dữ liệu lịch sử.'),
                'error_code' => (string) ($fetched['error_code'] ?? 'api_error'),
            ];
        }

        $rows = is_array($fetched['parsed']['rows'] ?? null) ? $fetched['parsed']['rows'] : [];
        $sessionLost = (bool) ($fetched['session_lost'] ?? false);
        $complete = (bool) ($fetched['complete'] ?? (! ($fetched['truncated'] ?? false)));
        $nextCursor = is_array($fetched['cursor'] ?? null) ? $fetched['cursor'] : null;

        foreach (array_chunk($rows, $batchSize) as $chunk) {
            if (! $heartbeat()) {
                return [
                    'status' => 'error',
                    'cursor' => $nextCursor,
                    'window_from' => $windowFrom,
                    'window_to' => $windowTo,
                    'error' => 'Mất quyền sở hữu khóa đồng bộ khi đối soát lịch sử.',
                    'error_code' => 'lock_lost',
                ];
            }
            $stats['batches']++;
            $result = $this->applyPreflightedRows($settings, $chunk, $dryRun, 'historical-network');
            $this->mergeStats($stats, $result);
            if (($result['ledger_ok'] ?? true) === false) {
                return [
                    'status' => 'error',
                    'cursor' => $nextCursor,
                    'window_from' => $windowFrom,
                    'window_to' => $windowTo,
                    'error' => 'Đối chiếu sổ ví phát hiện chênh lệch sau lô đối soát lịch sử; đã dừng an toàn.',
                    'error_code' => 'ledger_mismatch',
                ];
            }
        }

        if ($sessionLost) {
            return [
                'status' => 'error',
                'cursor' => $nextCursor,
                'window_from' => $windowFrom,
                'window_to' => $windowTo,
                'error' => (string) ($fetched['error'] ?? 'Phiên đăng nhập Shopee đã hết hạn; đối soát lịch sử sẽ thử lại sau.'),
                'error_code' => (string) ($fetched['error_code'] ?? 'login_required'),
            ];
        }

        if ($complete && $nextCursor === null) {
            if (! $dryRun) {
                $this->markWindowChecked($windowFrom, $windowTo);
            }

            return [
                'status' => 'completed',
                'cursor' => null,
                'window_from' => $windowFrom,
                'window_to' => $windowTo,
                'error' => null,
                'error_code' => null,
            ];
        }

        $partialError = is_string($fetched['partial_error'] ?? null) && trim($fetched['partial_error']) !== ''
            ? trim($fetched['partial_error'])
            : null;
        if ($partialError !== null) {
            return [
                'status' => 'in_progress',
                'cursor' => $nextCursor,
                'window_from' => $windowFrom,
                'window_to' => $windowTo,
                'error' => $partialError,
                'error_code' => 'partial_history',
            ];
        }

        return [
            'status' => 'in_progress',
            'cursor' => $nextCursor,
            'window_from' => $windowFrom,
            'window_to' => $windowTo,
            'error' => null,
            'error_code' => null,
        ];
    }

    /**
     * @return array{from: string, to: string}|null
     */
    private function determineNetworkWindow(AppSetting $settings, int $maxDays): ?array
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $now = now($tz);
        $minDate = $now->copy()->subDays($maxDays)->startOfDay();
        $cutoff = now()->subHours(self::DEFAULT_RECHECK_HOURS);
        $imageCutoff = now()->subDays(self::IMAGE_RECHECK_DAYS);

        $base = CashbackOrder::query()
            ->whereNotNull('user_id')
            ->whereNotNull('ordered_at')
            ->whereIn('payout_status', [
                CashbackOrder::PAYOUT_PENDING,
                CashbackOrder::PAYOUT_READY,
                CashbackOrder::PAYOUT_UNLOCKED,
            ])
            ->where('ordered_at', '>=', $minDate->copy()->timezone(config('app.timezone', 'UTC')));

        $base->where(function ($query) use ($cutoff, $imageCutoff): void {
            $query->where(function ($pending) use ($cutoff): void {
                $pending->whereIn('payout_status', [CashbackOrder::PAYOUT_PENDING, CashbackOrder::PAYOUT_READY])
                    ->where(function ($checked) use ($cutoff): void {
                        $checked->whereNull('last_reconciled_checked_at')
                            ->orWhere('last_reconciled_checked_at', '<', $cutoff);
                    });
            })->orWhere(function ($unlocked) use ($cutoff, $imageCutoff): void {
                $unlocked->where('payout_status', CashbackOrder::PAYOUT_UNLOCKED)
                    ->where(function ($uncertain): void {
                        $uncertain->whereNull('commission_certainty')
                            ->orWhere('commission_certainty', '!=', CashbackOrder::CERTAINTY_CONFIRMED)
                            ->orWhereNull('xtra_commission_vnd')
                            ->orWhereColumn('unlocked_amount_vnd', '<', 'cashback_amount_vnd');
                    })
                    ->where(function ($checked) use ($cutoff, $imageCutoff): void {
                        $checked->whereNull('last_reconciled_checked_at')
                            ->orWhere('last_reconciled_checked_at', '<', $cutoff)
                            ->orWhere(function ($staleXtra) use ($imageCutoff): void {
                                $staleXtra->whereNull('xtra_commission_vnd')
                                    ->where(function ($older) use ($imageCutoff): void {
                                        $older->whereNull('last_reconciled_checked_at')
                                            ->orWhere('last_reconciled_checked_at', '<', $imageCutoff);
                                    });
                            });
                    });
            });
        });

        $oldest = (clone $base)->min('ordered_at');
        if ($oldest === null) {
            return null;
        }

        $from = Carbon::parse($oldest)->timezone($tz)->subDay()->startOfDay();
        if ($from->lessThan($minDate)) {
            $from = $minDate;
        }
        $to = $now->copy()->endOfDay();

        if ($from->greaterThan($to)) {
            return null;
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
        ];
    }

    private function markWindowChecked(string $from, string $to): void
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $dbTz = (string) config('app.timezone', 'UTC');
        $start = Carbon::createFromFormat('!Y-m-d', $from, $tz)->startOfDay()->timezone($dbTz);
        $end = Carbon::createFromFormat('!Y-m-d', $to, $tz)->addDay()->startOfDay()->timezone($dbTz);

        CashbackOrder::query()
            ->whereNotNull('user_id')
            ->whereIn('payout_status', [
                CashbackOrder::PAYOUT_PENDING,
                CashbackOrder::PAYOUT_READY,
                CashbackOrder::PAYOUT_UNLOCKED,
            ])
            ->where('ordered_at', '>=', $start)
            ->where('ordered_at', '<', $end)
            ->update(['last_reconciled_checked_at' => now()]);
    }

    /**
     * Runs zero-write dry-run checks, filters anomalous rows, enforces batch thresholds, and applies safe rows.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{checked: int, updated: int, delta_vnd: int, blocked: int, ledger_ok: bool, dry_run: ?array<string, mixed>}
     */
    private function applyPreflightedRows(AppSetting $settings, array $rows, bool $dryRun, string $filenamePrefix): array
    {
        if ($rows === []) {
            return ['checked' => 0, 'updated' => 0, 'delta_vnd' => 0, 'blocked' => 0, 'ledger_ok' => true, 'dry_run' => null];
        }

        $normalizedRows = array_values($rows);
        foreach ($normalizedRows as $idx => &$row) {
            $row['line_number'] = $idx + 1;
        }
        unset($row);

        $parsed = [
            'filename' => $filenamePrefix.'-'.now()->format('Ymd-His'),
            'detected_columns' => ['source' => 'historical_reconcile'],
            'rows' => $normalizedRows,
        ];

        $preview = $this->importService->dryRunParsed($parsed, count($normalizedRows));
        $byKey = [];
        foreach ($preview['preview_rows'] as $previewRow) {
            $key = (string) ($previewRow['unique_item_key'] ?? '');
            if ($key !== '') {
                $byKey[$key] = $previewRow;
            }
        }

        $rowLimit = $settings->effectiveHistoricalReconcileAnomalyMaxRowDeltaVnd();
        $batchLimit = $settings->effectiveHistoricalReconcileAnomalyMaxBatchDeltaVnd();
        $safeRows = [];
        $blocked = 0;
        $sumDelta = 0;
        $increase = 0;
        $decrease = 0;
        $checked = 0;

        foreach ($normalizedRows as $row) {
            $key = (string) ($row['unique_item_key'] ?? '');
            $previewRow = $byKey[$key] ?? null;
            if ($previewRow === null) {
                $blocked++;

                continue;
            }
            $delta = (int) ($previewRow['delta_vnd'] ?? 0);
            $certainty = $previewRow['commission_certainty'] ?? null;
            if (abs($delta) > $rowLimit) {
                $blocked++;

                continue;
            }
            if ($delta !== 0 && $certainty !== CashbackOrder::CERTAINTY_CONFIRMED) {
                $blocked++;

                continue;
            }
            $safeRows[] = $row;
            $sumDelta += $delta;
            $checked++;
            if ($delta > 0) {
                $increase += $delta;
            } elseif ($delta < 0) {
                $decrease += abs($delta);
            }
        }

        if ($safeRows === []) {
            return ['checked' => 0, 'updated' => 0, 'delta_vnd' => 0, 'blocked' => $blocked, 'ledger_ok' => true, 'dry_run' => $preview];
        }

        if ($increase > $batchLimit || $decrease > $batchLimit || abs($sumDelta) > $batchLimit) {
            return [
                'checked' => $checked,
                'updated' => 0,
                'delta_vnd' => 0,
                'blocked' => $blocked + count($safeRows),
                'ledger_ok' => true,
                'dry_run' => $preview,
            ];
        }

        if ($dryRun) {
            return [
                'checked' => $checked,
                'updated' => 0,
                'delta_vnd' => $sumDelta,
                'blocked' => $blocked,
                'ledger_ok' => true,
                'dry_run' => $preview,
            ];
        }

        $safeParsed = [
            'filename' => $filenamePrefix.'-'.now()->format('Ymd-His'),
            'detected_columns' => ['source' => 'historical_reconcile'],
            'rows' => $safeRows,
        ];
        $batch = $this->importService->commitParsed($safeParsed, null, false);
        $updated = (int) $batch->inserted_rows + (int) $batch->updated_rows;
        $ledgerOk = $this->verifyLedgerForBatch($batch->id);

        app(AdminAuditLogService::class)->record(
            action: 'cashback_orders.historical_reconciled',
            admin: null,
            subject: $batch,
            newValues: [
                'source' => $filenamePrefix,
                'total_rows' => (int) $batch->total_rows,
                'inserted_rows' => (int) $batch->inserted_rows,
                'updated_rows' => (int) $batch->updated_rows,
                'cancelled_rows' => (int) $batch->cancelled_rows,
                'clawback_rows' => (int) $batch->clawback_rows,
                'skipped_rows' => (int) $batch->skipped_rows,
                'total_delta_vnd' => (int) $batch->total_delta_vnd,
                'blocked_rows' => $blocked,
                'ledger_ok' => $ledgerOk,
            ],
            reason: 'Đối soát lịch sử tự động sau kiểm tra không ghi tiền',
        );

        return [
            'checked' => $checked,
            'updated' => $updated,
            'delta_vnd' => $sumDelta,
            'blocked' => $blocked,
            'ledger_ok' => $ledgerOk,
            'dry_run' => $preview,
        ];
    }

    private function verifyLedgerForBatch(int $batchId): bool
    {
        $userIds = CashbackOrder::query()
            ->where('import_batch_id', $batchId)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id')
            ->all();

        foreach (array_chunk($userIds, 100) as $chunk) {
            $users = User::query()->whereIn('id', $chunk)->get();
            foreach ($users as $user) {
                if (! $this->ledgerIntegrity->matches($user)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    private function rowFromStoredResolution(CashbackOrder $order, array $resolved): array
    {
        return [
            'line_number' => 1,
            'unique_item_key' => $order->unique_item_key,
            'order_id' => $order->order_id,
            'shop_id' => $resolved['shop_id'] ?? $order->shop_id,
            'item_id' => (string) ($order->item_id ?? ''),
            'model_id' => (string) ($order->model_id ?? ''),
            'item_name' => (string) ($order->item_name ?? ''),
            'item_image_url' => $resolved['item_image_url'] ?? $order->item_image_url,
            'item_image_source' => $resolved['item_image_source'] ?? $order->item_image_source,
            'quantity' => max(1, (int) ($order->quantity ?? 1)),
            'buyer_type' => $order->buyer_type,
            'shopee_status' => $resolved['shopee_status'] ?? $order->shopee_status,
            'item_status' => $resolved['shopee_item_status'] ?? $order->shopee_item_status,
            'shopee_item_status' => $resolved['shopee_item_status'] ?? $order->shopee_item_status,
            'fraud_status' => $resolved['fraud_status'] ?? null,
            'invalid_reason' => $resolved['invalid_reason'] ?? $order->invalid_reason,
            'order_amount_vnd' => (int) ($order->order_amount_vnd ?? 0),
            'gross_commission_vnd' => $resolved['gross_commission_vnd'] ?? null,
            'shopee_commission_vnd' => $resolved['shopee_commission_vnd'] ?? null,
            'xtra_commission_vnd' => $resolved['xtra_commission_vnd'] ?? null,
            'mcn_fee_vnd' => ! empty($resolved['has_mcn_fee']) ? (int) $resolved['mcn_fee_vnd'] : null,
            'has_net_commission' => (bool) ($resolved['has_net_commission'] ?? false),
            'net_commission_float' => (float) ($resolved['net_commission_float'] ?? 0),
            'net_commission_vnd' => (int) ($resolved['net_commission_vnd'] ?? 0),
            'commission_certainty' => (string) ($resolved['commission_certainty'] ?? CashbackOrder::CERTAINTY_UNCONFIRMED),
            'commission_certainty_reason' => $resolved['commission_certainty_reason'] ?? null,
            'commission_source' => $resolved['commission_source'] ?? null,
            'commission_confirmed_zero' => (bool) ($resolved['commission_confirmed_zero'] ?? false),
            'effective_status' => $resolved['effective_status'] ?? null,
            'sub1' => $order->sub1,
            'sub2' => $order->sub2,
            'sub3' => $order->sub3,
            'sub4' => $order->sub4,
            'sub5' => $order->sub5,
            'clicked_at' => $order->clicked_at,
            'ordered_at' => $order->ordered_at,
            'completed_at' => $order->completed_at,
            'sync_source' => CashbackOrderEvent::SOURCE_HISTORICAL_RECONCILE,
            'raw_row' => $order->raw_row_json,
        ];
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  array<string, mixed>  $result
     */
    private function mergeStats(array &$stats, array $result): void
    {
        $stats['checked'] += (int) ($result['checked'] ?? 0);
        $stats['updated'] += (int) ($result['updated'] ?? 0);
        $stats['delta_vnd'] += (int) ($result['delta_vnd'] ?? 0);
        $stats['blocked'] += (int) ($result['blocked'] ?? 0);
        if (($result['ledger_ok'] ?? true) === false) {
            $stats['ledger_ok'] = false;
        }
    }
}

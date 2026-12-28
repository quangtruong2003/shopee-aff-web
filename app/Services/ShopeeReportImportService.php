<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\User;
use App\Support\VietnamBanks;
use Carbon\Carbon;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use League\Csv\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

class ShopeeReportImportService
{
    /**
     * Canonical normalized header aliases from affiliate.shopee.vn (VN + EN).
     *
     * @var array<string, array<int, string>>
     */
    private const HEADER_ALIASES = [
        'order_id' => [
            'order id', 'order sn', 'order_id', 'ordersn',
            'ma don hang', 'id don hang', 'ma don', 'ma don hang shopee',
        ],
        'item_id' => [
            'item id', 'product id', 'item_id', 'itemid',
            'ma san pham', 'id san pham',
        ],
        'model_id' => [
            'model id', 'variation id', 'sku id', 'model_id', 'modelid',
            'ma phan loai', 'id phan loai', 'model name', 'ten phan loai', 'phan loai hang',
        ],
        'item_name' => [
            'item name', 'product name', 'item_name',
            'ten san pham', 'ten mat hang', 'san pham',
        ],
        'shopee_status' => [
            'order status', 'conversion status', 'status',
            'trang thai don hang', 'trang thai chuyen doi', 'tinh trang don hang', 'trang thai don', 'trang thai',
        ],
        'item_status' => [
            'item status', 'product status',
            'trang thai san pham', 'trang thai mat hang',
        ],
        'order_amount_vnd' => [
            'purchase value', 'purchase value vnd', 'total purchase value', 'order amount', 'order amount vnd', 'gmv', 'gmv vnd',
            'gia tri don hang', 'gia tri don hang vnd', 'gia tri mua hang', 'tong gia tri don hang', 'gia tri san pham', 'doanh so',
        ],
        'net_commission_primary' => [
            'net affiliate commission', 'net affiliate commission vnd',
            'total net commission', 'total net commission vnd',
            'net commission', 'net commission vnd',
            'net item commission', 'net item commission vnd',
            'net order commission', 'net order commission vnd',
            'estimated net commission', 'estimated net commission vnd',
            'hoa hong rong', 'hoa hong rong vnd',
            'tong hoa hong rong', 'tong hoa hong rong vnd',
            'hoa hong thuc nhan', 'hoa hong thuc nhan vnd',
            'hoa hong uoc tinh rong', 'hoa hong lien ket rong',
            'hoa hong san pham rong', 'tong hoa hong don hang rong',
        ],
        'net_commission_fallback' => [
            'total commission', 'total commission vnd',
            'estimated commission', 'estimated commission vnd',
            'item commission', 'item commission vnd',
            'affiliate commission', 'affiliate commission vnd',
            'commission', 'commission vnd',
            'tong hoa hong', 'tong hoa hong vnd',
            'hoa hong uoc tinh', 'hoa hong uoc tinh vnd',
            'hoa hong san pham', 'hoa hong san pham vnd',
            'hoa hong lien ket', 'hoa hong lien ket vnd',
            'hoa hong', 'hoa hong vnd',
        ],
        'gross_commission_vnd' => [
            'gross commission', 'gross commission vnd',
            'total gross commission', 'total gross commission vnd',
            'hoa hong goc', 'hoa hong goc vnd',
            'hoa hong truoc phi', 'hoa hong truoc phi mcn',
            'tong hoa hong truoc phi',
        ],
        'mcn_fee_vnd' => [
            'mcn fee', 'mcn fee vnd', 'mcn management fee', 'mcn management fee vnd', 'mcn_fee',
            'phi mcn', 'phi mcn vnd', 'phi quan ly mcn', 'phi quan ly mcn vnd',
        ],
        'quantity' => [
            'qty', 'quantity', 'item quantity',
            'so luong', 'so luong san pham', 'sl',
        ],
        'buyer_type' => [
            'buyer type', 'buyer_type', 'new buyer',
            'loai nguoi mua', 'khach hang moi',
        ],
        'fraud_status' => [
            'fraud status', 'fraud_status',
            'trang thai gian lan', 'gian lan',
        ],
        'invalid_reason' => [
            'invalid reason', 'invalid_reason', 'cancel reason', 'cancellation reason', 'item notes', 'notes', 'note',
            'ly do huy', 'ly do khong hop le', 'ghi chu san pham', 'ghi chu',
        ],
        'affiliate_id' => [
            'affiliate id', 'affiliate_id', 'aff id', 'aff_id',
            'ma affiliate', 'id affiliate',
        ],
        'sub1' => ['sub_id1', 'sub id1', 'sub id 1', 'sub1', 'sub 1', 'ma phu 1'],
        'sub2' => ['sub_id2', 'sub id2', 'sub id 2', 'sub2', 'sub 2', 'ma phu 2'],
        'sub3' => ['sub_id3', 'sub id3', 'sub id 3', 'sub3', 'sub 3', 'ma phu 3'],
        'sub4' => ['sub_id4', 'sub id4', 'sub id 4', 'sub4', 'sub 4', 'ma phu 4'],
        'sub5' => ['sub_id5', 'sub id5', 'sub id 5', 'sub5', 'sub 5', 'ma phu 5'],
        'sub_id' => ['sub_id', 'sub id', 'ma phu'],
        'clicked_at' => [
            'click time', 'clicked_at', 'clicked time',
            'thoi gian click', 'ngay click', 'thoi gian nhap',
        ],
        'ordered_at' => [
            'purchase time', 'order time', 'conversion time', 'created time', 'ordered_at',
            'thoi gian dat hang', 'ngay dat hang', 'thoi gian mua hang', 'thoi gian chuyen doi', 'ngay tao don',
        ],
        'completed_at' => [
            'complete time', 'completed time', 'completed_at', 'order complete time',
            'thoi gian hoan thanh', 'ngay hoan thanh', 'thoi gian hoan tat',
        ],
    ];

    public function __construct(
        private readonly WalletService $walletService,
        private readonly ?OrderMonetizationHookService $orderMonetizationHookService = null,
    ) {}

    /**
     * Parses and simulates importing a Shopee CSV/XLSX report without modifying the database.
     *
     * @return array{
     *     filename: string,
     *     detected_columns: array<string, string>,
     *     total_rows: int,
     *     inserted_rows: int,
     *     updated_rows: int,
     *     cancelled_rows: int,
     *     clawback_rows: int,
     *     skipped_rows: int,
     *     total_delta_vnd: int,
     *     total_net_commission_vnd: int,
     *     total_cashback_vnd: int,
     *     errors: array<int, array{row: int, reason: string}>,
     *     preview_rows: array<int, array<string, mixed>>
     * }
     */
    public function dryRun(string $filePath, ?string $originalFilename = null): array
    {
        $parsed = $this->parseReportFile($filePath, $originalFilename);

        return $this->dryRunParsed($parsed);
    }

    /**
     * Simulates importing already-normalized report rows (from CSV/XLSX or AddLiveTag Conversion API).
     *
     * @param  array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>}  $parsed
     * @return array{
     *     filename: string,
     *     detected_columns: array<string, string>,
     *     total_rows: int,
     *     inserted_rows: int,
     *     updated_rows: int,
     *     cancelled_rows: int,
     *     clawback_rows: int,
     *     skipped_rows: int,
     *     total_delta_vnd: int,
     *     total_net_commission_vnd: int,
     *     total_cashback_vnd: int,
     *     errors: array<int, array{row: int, reason: string}>,
     *     preview_rows: array<int, array<string, mixed>>
     * }
     */
    public function dryRunParsed(array $parsed): array
    {
        $settings = AppSetting::current();

        $insertedRows = 0;
        $updatedRows = 0;
        $cancelledRows = 0;
        $clawbackRows = 0;
        $skippedRows = 0;
        $totalDeltaVnd = 0;
        $totalNetCommissionVnd = 0;
        $totalCashbackVnd = 0;
        $errors = [];
        $previewRows = [];

        /** @var array<string, array{cashback_amount_vnd: int, unlocked_amount_vnd: int, cashback_rate_percent: int, shopee_status: string, shopee_item_status: ?string, payout_status: string, net_commission_vnd: int, gross_commission_vnd: ?int, mcn_fee_vnd: int, invalid_reason: ?string, completed_at: ?Carbon, user_id: ?int, model_id: ?string, unique_item_key: string}> $stateCache */
        $stateCache = [];

        foreach ($parsed['rows'] as $row) {
            $rowError = $this->rowValidationError($row);
            if ($rowError !== null) {
                $skippedRows++;
                if (count($errors) < 50) {
                    $errors[] = ['row' => (int) ($row['line_number'] ?? 0), 'reason' => $rowError];
                }

                continue;
            }

            $extras = $this->normalizeRowExtras($row);
            $key = (string) $row['unique_item_key'];
            $cacheKey = $key;
            $existing = null;

            if (isset($stateCache[$key])) {
                $existing = $stateCache[$key];
            } else {
                $found = $this->findExistingOrderForRow($row, lockForUpdate: false);
                if ($found['ambiguous']) {
                    $skippedRows++;
                    if (count($errors) < 50) {
                        $errors[] = ['row' => (int) ($row['line_number'] ?? 0), 'reason' => 'Không xác định được biến thể cho đơn đã có nhiều phân loại; cần đồng bộ lại kèm Model ID.'];
                    }

                    continue;
                }

                $dbOrder = $found['order'];
                if ($dbOrder !== null) {
                    $dbKey = (string) $dbOrder->unique_item_key;
                    $cached = $stateCache[$dbKey] ?? null;
                    $effectiveModel = $cached !== null
                        ? trim((string) ($cached['model_id'] ?? ''))
                        : trim((string) ($dbOrder->model_id ?? ''));
                    $rowModel = trim((string) ($row['model_id'] ?? ''));
                    if ($rowModel !== '' && $effectiveModel !== '' && $rowModel !== $effectiveModel) {
                        // Another simulated row in this dry-run already claimed the legacy blank-model record.
                        $dbOrder = null;
                    } elseif ($cached !== null) {
                        $cacheKey = $dbKey;
                        $existing = $cached;
                    } else {
                        $cacheKey = $dbKey;
                        $existing = [
                            'cashback_amount_vnd' => (int) $dbOrder->cashback_amount_vnd,
                            'unlocked_amount_vnd' => (int) $dbOrder->unlocked_amount_vnd,
                            'cashback_rate_percent' => (int) $dbOrder->cashback_rate_percent,
                            'shopee_status' => (string) $dbOrder->shopee_status,
                            'shopee_item_status' => $dbOrder->shopee_item_status,
                            'payout_status' => (string) $dbOrder->payout_status,
                            'net_commission_vnd' => (int) $dbOrder->net_commission_vnd,
                            'gross_commission_vnd' => $dbOrder->gross_commission_vnd,
                            'mcn_fee_vnd' => (int) ($dbOrder->mcn_fee_vnd ?? 0),
                            'invalid_reason' => $dbOrder->invalid_reason,
                            'completed_at' => $dbOrder->completed_at,
                            'user_id' => $dbOrder->user_id,
                            'model_id' => $dbOrder->model_id,
                            'unique_item_key' => $dbKey,
                        ];
                    }
                }
            }

            $attribution = $this->resolveAttribution($row, $existing['user_id'] ?? null);
            $user = $existing !== null && $existing['user_id'] === null ? null : $attribution['user'];
            $convertedLink = $attribution['converted_link'];

            $rate = $existing !== null
                ? $existing['cashback_rate_percent']
                : $this->resolveInitialRate($user, $convertedLink, $settings);

            $canonicalStatus = $this->normalizeStatus(
                (string) $row['shopee_status'],
                $extras['shopee_item_status'],
                $extras['fraud_status'],
            );
            $targetCashback = ($user !== null && $canonicalStatus !== 'cancelled')
                ? $this->calculateCashbackVnd($row['net_commission_float'], $rate)
                : 0;

            $totalNetCommissionVnd += $row['net_commission_vnd'];
            $totalCashbackVnd += $targetCashback;

            $action = 'skip';
            $delta = 0;
            $oldCashback = $existing['cashback_amount_vnd'] ?? 0;

            if ($existing === null) {
                $insertedRows++;
                if ($canonicalStatus === 'cancelled') {
                    $cancelledRows++;
                    $action = 'cancel';
                    $nextPayoutStatus = CashbackOrder::PAYOUT_CANCELLED;
                    $nextUnlocked = 0;
                } elseif ($canonicalStatus === 'completed') {
                    $action = 'insert';
                    $delta = $targetCashback;
                    $nextPayoutStatus = ($settings->auto_unlock_completed && $user !== null && $targetCashback > 0)
                        ? CashbackOrder::PAYOUT_UNLOCKED
                        : CashbackOrder::PAYOUT_READY;
                    $nextUnlocked = $nextPayoutStatus === CashbackOrder::PAYOUT_UNLOCKED ? $targetCashback : 0;
                } else {
                    $action = 'insert';
                    $delta = $targetCashback;
                    $nextPayoutStatus = CashbackOrder::PAYOUT_PENDING;
                    $nextUnlocked = 0;
                }

                $stateCache[$cacheKey] = [
                    'cashback_amount_vnd' => $targetCashback,
                    'unlocked_amount_vnd' => $nextUnlocked,
                    'cashback_rate_percent' => $rate,
                    'shopee_status' => $row['shopee_status'],
                    'shopee_item_status' => $extras['shopee_item_status'],
                    'payout_status' => $nextPayoutStatus,
                    'net_commission_vnd' => $row['net_commission_vnd'],
                    'gross_commission_vnd' => $extras['gross_commission_vnd'],
                    'mcn_fee_vnd' => $extras['mcn_fee_vnd'],
                    'invalid_reason' => $extras['invalid_reason'],
                    'completed_at' => $extras['completed_at'],
                    'user_id' => $user?->id,
                    'model_id' => trim((string) ($row['model_id'] ?? '')) !== '' ? trim((string) $row['model_id']) : null,
                    'unique_item_key' => $cacheKey,
                ];
            } else {
                $existingModelId = trim((string) ($existing['model_id'] ?? ''));
                $rowModelId = trim((string) ($row['model_id'] ?? ''));
                $upgradeModel = $rowModelId !== '' && $existingModelId === '';
                $nextModelId = $upgradeModel ? $rowModelId : ($existing['model_id'] ?? null);
                $nextUniqueKey = $upgradeModel ? (string) $row['unique_item_key'] : (string) ($existing['unique_item_key'] ?? $cacheKey);
                $oldUnlocked = $existing['unlocked_amount_vnd'];
                $delta = $targetCashback - $oldCashback;
                $nextItemStatus = $extras['shopee_item_status'] ?? $existing['shopee_item_status'];
                $nextGrossCommission = $extras['gross_commission_vnd'] ?? $existing['gross_commission_vnd'];
                $nextMcnFee = $extras['has_mcn_fee'] ? $extras['mcn_fee_vnd'] : $existing['mcn_fee_vnd'];
                $nextInvalidReason = $extras['invalid_reason'] ?? $existing['invalid_reason'];
                $nextCompletedAt = $extras['completed_at'] ?? $existing['completed_at'];

                if ($oldUnlocked > 0 && $targetCashback < $oldUnlocked) {
                    $updatedRows++;
                    $clawbackRows++;
                    if ($canonicalStatus === 'cancelled') {
                        $cancelledRows++;
                    }
                    $action = 'clawback';
                    $updatedState = [
                        ...$existing,
                        'cashback_amount_vnd' => $targetCashback,
                        'unlocked_amount_vnd' => $targetCashback,
                        'shopee_status' => $row['shopee_status'],
                        'shopee_item_status' => $nextItemStatus,
                        'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
                        'net_commission_vnd' => $row['net_commission_vnd'],
                        'gross_commission_vnd' => $nextGrossCommission,
                        'mcn_fee_vnd' => $nextMcnFee,
                        'invalid_reason' => $nextInvalidReason,
                        'completed_at' => $nextCompletedAt,
                        'model_id' => $nextModelId,
                        'unique_item_key' => $nextUniqueKey,
                    ];
                    $stateCache[$cacheKey] = $updatedState;
                    $stateCache[$nextUniqueKey] = $updatedState;
                } else {
                    $targetPayoutStatus = $this->determineNonClawbackPayoutStatus(
                        $existing['payout_status'],
                        $oldUnlocked,
                        $canonicalStatus,
                        $targetCashback,
                        $user !== null,
                        (bool) $settings->auto_unlock_completed
                    );

                    $completedAtSame = $extras['completed_at'] === null
                        || ($existing['completed_at'] instanceof Carbon && $existing['completed_at']->equalTo($extras['completed_at']));

                    $unchanged = $delta === 0
                        && ! $upgradeModel
                        && $existing['payout_status'] === $targetPayoutStatus
                        && $existing['shopee_status'] === $row['shopee_status']
                        && $existing['shopee_item_status'] === $nextItemStatus
                        && $existing['net_commission_vnd'] === $row['net_commission_vnd']
                        && ($extras['gross_commission_vnd'] === null || $existing['gross_commission_vnd'] === $extras['gross_commission_vnd'])
                        && (! $extras['has_mcn_fee'] || $existing['mcn_fee_vnd'] === $extras['mcn_fee_vnd'])
                        && ($extras['invalid_reason'] === null || $existing['invalid_reason'] === $extras['invalid_reason'])
                        && $completedAtSame;

                    if ($unchanged) {
                        $skippedRows++;
                        $action = 'skip';
                    } else {
                        $updatedRows++;
                        if ($canonicalStatus === 'cancelled' && $existing['payout_status'] !== CashbackOrder::PAYOUT_CANCELLED) {
                            $cancelledRows++;
                            $action = 'cancel';
                        } else {
                            $action = 'update';
                        }

                        $nextUnlocked = $targetPayoutStatus === CashbackOrder::PAYOUT_UNLOCKED
                            ? $targetCashback
                            : $oldUnlocked;

                        $updatedState = [
                            ...$existing,
                            'cashback_amount_vnd' => $targetCashback,
                            'unlocked_amount_vnd' => $nextUnlocked,
                            'shopee_status' => $row['shopee_status'],
                            'shopee_item_status' => $nextItemStatus,
                            'payout_status' => $targetPayoutStatus,
                            'net_commission_vnd' => $row['net_commission_vnd'],
                            'gross_commission_vnd' => $nextGrossCommission,
                            'mcn_fee_vnd' => $nextMcnFee,
                            'invalid_reason' => $nextInvalidReason,
                            'completed_at' => $nextCompletedAt,
                            'model_id' => $nextModelId,
                            'unique_item_key' => $nextUniqueKey,
                        ];
                        $stateCache[$cacheKey] = $updatedState;
                        $stateCache[$nextUniqueKey] = $updatedState;
                    }
                }
            }

            $totalDeltaVnd += $delta;

            if (count($previewRows) < 25) {
                $previewRows[] = [
                    'row' => $row['line_number'],
                    'action' => $attribution['review'] ? 'review' : $action,
                    'order_id' => $row['order_id'],
                    'item_id' => $row['item_id'],
                    'item_name' => $row['item_name'],
                    'user_id' => $user?->id,
                    'attribution_review' => $attribution['review'],
                    'user_label' => $user !== null ? "{$user->name} (u{$user->id})" : ($row['sub1'] ?: 'Khách vãng lai'),
                    'shopee_status' => $row['shopee_status'],
                    'shopee_item_status' => $extras['shopee_item_status'],
                    'canonical_status' => $canonicalStatus,
                    'gross_commission_vnd' => $extras['gross_commission_vnd'],
                    'mcn_fee_vnd' => $extras['mcn_fee_vnd'],
                    'net_commission_vnd' => $row['net_commission_vnd'],
                    'cashback_rate_percent' => $rate,
                    'old_cashback_vnd' => $oldCashback,
                    'new_cashback_vnd' => $targetCashback,
                    'delta_vnd' => $delta,
                ];
            }
        }

        return [
            'filename' => $parsed['filename'],
            'detected_columns' => $parsed['detected_columns'],
            'total_rows' => count($parsed['rows']),
            'inserted_rows' => $insertedRows,
            'updated_rows' => $updatedRows,
            'cancelled_rows' => $cancelledRows,
            'clawback_rows' => $clawbackRows,
            'skipped_rows' => $skippedRows,
            'total_delta_vnd' => $totalDeltaVnd,
            'total_net_commission_vnd' => $totalNetCommissionVnd,
            'total_cashback_vnd' => $totalCashbackVnd,
            'errors' => $errors,
            'preview_rows' => $previewRows,
        ];
    }

    /**
     * Commits a Shopee CSV/XLSX report into the database, applying snapshot rates,
     * delta accounting, post-unlock clawback deductions, auto-unlock if configured,
     * and dispatching queued Telegram notifications.
     */
    public function commit(string $filePath, ?User $admin = null, ?string $originalFilename = null): ImportBatch
    {
        $lock = Cache::lock(AddLiveTagConversionSyncService::LOCK_KEY, AddLiveTagConversionSyncService::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new DomainException('Đang có một tiến trình đồng bộ hoặc nhập báo cáo đơn hàng Shopee khác chạy song song. Vui lòng thử lại sau ít phút.');
        }

        try {
            $parsed = $this->parseReportFile($filePath, $originalFilename);

            return $this->commitParsed($parsed, $admin);
        } finally {
            $lock->release();
        }
    }

    /**
     * Commits already-normalized report rows (from CSV/XLSX or AddLiveTag Conversion API)
     * into the database with double-entry ledger, snapshot rate locking, clawback, and Telegram notifications.
     *
     * Callers from the API sync pipeline must already hold the shared conversion-sync lock.
     *
     * @param  array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>}  $parsed
     */
    public function commitParsed(array $parsed, ?User $admin = null, bool $markReconciled = true): ImportBatch
    {
        $settings = AppSetting::current();

        $batch = ImportBatch::create([
            'filename' => mb_substr($parsed['filename'], 0, 255),
            'uploaded_by' => $admin?->id,
            'total_rows' => count($parsed['rows']),
            'inserted_rows' => 0,
            'updated_rows' => 0,
            'cancelled_rows' => 0,
            'clawback_rows' => 0,
            'skipped_rows' => 0,
            'total_delta_vnd' => 0,
            'summary_json' => [
                'detected_columns' => $parsed['detected_columns'],
            ],
        ]);

        $insertedRows = 0;
        $updatedRows = 0;
        $cancelledRows = 0;
        $clawbackRows = 0;
        $skippedRows = 0;
        $totalDeltaVnd = 0;
        $errors = [];
        $completed = false;
        $failedRows = 0;

        try {
            foreach ($parsed['rows'] as $row) {
                $rowLine = (int) ($row['line_number'] ?? 0);
                $rowError = $this->rowValidationError($row);
                if ($rowError !== null) {
                    $skippedRows++;
                    $failedRows++;
                    if (count($errors) < 50) {
                        $errors[] = ['row' => $rowLine, 'reason' => $rowError];
                    }

                    continue;
                }

                /** @var array{outcome: string, cancelled: bool, clawback: bool, delta_vnd: int, notify: ?array{chat_id: int|string, message: string}, error: ?string}|null $rowResult */
                $rowResult = null;
                $attempt = 0;
                while ($rowResult === null) {
                    try {
                        $rowResult = DB::transaction(fn (): array => $this->commitRow($row, $batch, $settings, $admin));
                    } catch (UniqueConstraintViolationException $exception) {
                        $attempt++;
                        if ($attempt < 2) {
                            continue;
                        }

                        report($exception);
                        $rowResult = $this->skippedRowResult('Xung đột ghi đồng thời với tiến trình khác cho dòng này.');
                    } catch (Throwable $exception) {
                        report($exception);
                        $rowResult = $this->skippedRowResult('Lỗi xử lý dòng dữ liệu, đã bỏ qua để tránh ghi dở dang.');
                    }
                }

                match ($rowResult['outcome']) {
                    'insert' => $insertedRows++,
                    'update' => $updatedRows++,
                    default => $skippedRows++,
                };

                if ($rowResult['error'] !== null) {
                    $failedRows++;
                }

                if ($rowResult['cancelled']) {
                    $cancelledRows++;
                }
                if ($rowResult['clawback']) {
                    $clawbackRows++;
                }
                if ($rowResult['error'] !== null && count($errors) < 50) {
                    $errors[] = ['row' => $rowLine, 'reason' => $rowResult['error']];
                }
                $totalDeltaVnd += $rowResult['delta_vnd'];

                if ($rowResult['notify'] !== null) {
                    SendTelegramMessageJob::dispatch(
                        $rowResult['notify']['chat_id'],
                        $rowResult['notify']['message'],
                    );
                }
            }

            $completed = true;
        } finally {
            $batch->update([
                'inserted_rows' => $insertedRows,
                'updated_rows' => $updatedRows,
                'cancelled_rows' => $cancelledRows,
                'clawback_rows' => $clawbackRows,
                'skipped_rows' => $skippedRows,
                'total_delta_vnd' => $totalDeltaVnd,
                'summary_json' => [
                    'detected_columns' => $parsed['detected_columns'],
                    'errors' => $errors,
                ],
            ]);

            $totalRows = count($parsed['rows']);
            $allRowsFailed = $totalRows > 0 && $failedRows >= $totalRows;

            if ($completed && $markReconciled && ! $allRowsFailed) {
                AppSetting::current()->update([
                    'last_reconciled_at' => now(),
                ]);
            }

            if ($completed) {
                app(AdminAuditLogService::class)->record(
                    action: 'cashback_orders.report_imported',
                    admin: $admin,
                    subject: $batch,
                    newValues: [
                        'filename' => $batch->filename,
                        'total_rows' => (int) $batch->total_rows,
                        'inserted_rows' => $insertedRows,
                        'updated_rows' => $updatedRows,
                        'cancelled_rows' => $cancelledRows,
                        'clawback_rows' => $clawbackRows,
                        'skipped_rows' => $skippedRows,
                        'total_delta_vnd' => $totalDeltaVnd,
                        'error_count' => count($errors),
                    ],
                    reason: 'Nhập báo cáo đối soát Shopee: '.$batch->filename,
                );
            }
        }

        if ($insertedRows > 0 || $clawbackRows > 0 || $errors !== []) {
            app(AdminNotificationService::class)->send(
                'Đã đối soát đơn hàng Shopee',
                "Đợt #{$batch->id} · Mới {$insertedRows} · Cập nhật {$updatedRows} · Thu hồi {$clawbackRows}",
                $clawbackRows > 0 || $errors !== [] ? 'warning' : 'success',
                route('filament.admin.resources.cashback-orders.index'),
            );
        }

        return $batch->fresh();
    }

    /**
     * Applies one parsed report row atomically, including auto-unlock and monetization hooks.
     *
     * @param  array<string, mixed>  $row
     * @return array{outcome: string, cancelled: bool, clawback: bool, delta_vnd: int, notify: ?array{chat_id: int|string, message: string}, error: ?string}
     */
    private function commitRow(array $row, ImportBatch $batch, AppSetting $settings, ?User $admin): array
    {
        $extras = $this->normalizeRowExtras($row);
        $syncedAt = now();
        $found = $this->findExistingOrderForRow($row, lockForUpdate: true);
        if ($found['ambiguous']) {
            return $this->skippedRowResult('Không xác định được biến thể cho đơn đã có nhiều phân loại; cần đồng bộ lại kèm Model ID.');
        }

        $existing = $found['order'];
        $hook = $this->orderMonetizationHookService ?? app(OrderMonetizationHookService::class);

        $attribution = $this->resolveAttribution($row, $existing?->user_id);
        $user = $attribution['user'];
        $convertedLink = $attribution['converted_link'];
        $canonicalStatus = $this->normalizeStatus(
            (string) $row['shopee_status'],
            $extras['shopee_item_status'],
            $extras['fraud_status'],
        );

        // CASE 1: Insert brand new order item
        if ($existing === null) {
            $rate = $this->resolveInitialRate($user, $convertedLink, $settings);
            $targetCashback = ($user !== null && $canonicalStatus !== 'cancelled')
                ? $this->calculateCashbackVnd($row['net_commission_float'], $rate)
                : 0;

            $initialPayoutStatus = match ($canonicalStatus) {
                'cancelled' => CashbackOrder::PAYOUT_CANCELLED,
                'completed' => CashbackOrder::PAYOUT_READY,
                default => CashbackOrder::PAYOUT_PENDING,
            };

            $order = CashbackOrder::create([
                'unique_item_key' => $row['unique_item_key'],
                'user_id' => $user?->id,
                'converted_link_id' => $convertedLink?->id,
                'attribution_review' => $attribution['review'],
                'import_batch_id' => $batch->id,
                'sync_source' => $extras['sync_source'],
                'order_id' => $row['order_id'],
                'item_id' => $row['item_id'] !== '' ? $row['item_id'] : null,
                'model_id' => $row['model_id'] !== '' ? $row['model_id'] : null,
                'item_name' => $row['item_name'] !== '' ? mb_substr($row['item_name'], 0, 500) : null,
                'quantity' => $extras['quantity'],
                'buyer_type' => $extras['buyer_type'],
                'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
                'shopee_item_status' => $extras['shopee_item_status'],
                'payout_status' => $initialPayoutStatus,
                'order_amount_vnd' => $extras['has_order_amount'] ? $extras['order_amount_vnd'] : 0,
                'gross_commission_vnd' => $extras['gross_commission_vnd'],
                'mcn_fee_vnd' => $extras['mcn_fee_vnd'],
                'net_commission_vnd' => $row['net_commission_vnd'],
                'cashback_rate_percent' => $rate,
                'cashback_amount_vnd' => $targetCashback,
                'unlocked_amount_vnd' => 0,
                'has_clawback' => false,
                'invalid_reason' => $extras['invalid_reason'],
                'sub1' => $row['sub1'],
                'sub2' => $row['sub2'],
                'sub3' => $row['sub3'],
                'sub4' => $row['sub4'],
                'sub5' => $row['sub5'],
                'clicked_at' => $extras['clicked_at'],
                'ordered_at' => $extras['ordered_at'],
                'completed_at' => $extras['completed_at'],
                'last_synced_at' => $syncedAt,
                'raw_row_json' => $row['raw_row'] ?? null,
            ]);

            CashbackOrderEvent::record(
                $order,
                $canonicalStatus === 'cancelled'
                    ? CashbackOrderEvent::TYPE_CANCELLED
                    : CashbackOrderEvent::TYPE_SYNCED,
                [
                    'import_batch_id' => $batch->id,
                    'actor_id' => $admin?->id,
                    'source' => $extras['sync_source'] ?? CashbackOrderEvent::SOURCE_CSV,
                    'cashback_delta_vnd' => $targetCashback,
                    'note' => $canonicalStatus === 'cancelled'
                        ? ($order->invalid_reason ?: 'Đơn hàng được ghi nhận ở trạng thái hủy / không hợp lệ')
                        : 'Đơn hàng được ghi nhận từ hệ thống đối soát Shopee',
                    'occurred_at' => $syncedAt,
                ],
            );

            if ($user !== null && $targetCashback > 0) {
                $this->walletService->addPending(
                    $user,
                    $targetCashback,
                    $order,
                    "Hoàn tiền đơn #{$order->order_id} ({$rate}%)",
                    $admin,
                );
            }

            $shouldAutoUnlock = $canonicalStatus === 'completed'
                && (bool) $settings->auto_unlock_completed
                && $user !== null
                && $targetCashback > 0;

            $notify = null;
            if (! $shouldAutoUnlock && $user !== null && $user->telegram_id && $targetCashback > 0) {
                $amtFmt = number_format($targetCashback, 0, ',', '.');
                $orderIdEsc = htmlspecialchars($order->order_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $itemEsc = htmlspecialchars($order->item_name ?: 'Sản phẩm Shopee', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                $notify = [
                    'chat_id' => $user->telegram_id,
                    'message' => "🛍 <b>Đơn Shopee mới đã được ghi nhận!</b>\n\n"
                        ."• Mã đơn: <code>{$orderIdEsc}</code>\n"
                        ."• Sản phẩm: {$itemEsc}\n"
                        ."• Hoàn tiền dự kiến ({$rate}%): <b>+{$amtFmt}đ</b> (Chờ duyệt)\n\n"
                        .'Gõ /don hoặc /vi để theo dõi chi tiết.',
                ];
            }

            if ($shouldAutoUnlock) {
                $this->walletService->unlockOrder(
                    $order,
                    $admin,
                    notifyTelegram: true,
                    runMonetizationHooks: false,
                    unlockSource: CashbackOrderEvent::SOURCE_AUTO_UNLOCK,
                );
            }

            $hook->onOrderSynced($order->fresh() ?? $order, '');

            return [
                'outcome' => 'insert',
                'cancelled' => $canonicalStatus === 'cancelled',
                'clawback' => false,
                'delta_vnd' => $targetCashback,
                'notify' => $notify,
                'error' => null,
            ];
        }

        // CASE 2: Re-import existing order item (snapshot rate is permanently locked!)
        $lockedRate = (int) $existing->cashback_rate_percent;
        $orderUser = $existing->user_id !== null ? User::query()->find($existing->user_id) : null;
        $needsReview = $orderUser === null && ($existing->attribution_review || $attribution['review'] || $user !== null);
        $targetCashback = ($orderUser !== null && $canonicalStatus !== 'cancelled')
            ? $this->calculateCashbackVnd($row['net_commission_float'], $lockedRate)
            : 0;

        $oldCashback = (int) $existing->cashback_amount_vnd;
        $oldUnlocked = (int) $existing->unlocked_amount_vnd;
        $oldPendingPortion = max(0, $oldCashback - $oldUnlocked);
        $delta = $targetCashback - $oldCashback;

        $prevShopeeStatus = (string) $existing->shopee_status;
        $prevItemStatus = $existing->shopee_item_status;
        $previousPayoutStatus = (string) $existing->payout_status;

        $rowModelId = trim((string) ($row['model_id'] ?? ''));
        $existingModelId = trim((string) ($existing->model_id ?? ''));
        $upgradeModel = $rowModelId !== '' && $existingModelId === '';
        $nextModelId = $upgradeModel ? $rowModelId : $existing->model_id;
        $nextUniqueKey = $upgradeModel ? (string) $row['unique_item_key'] : (string) $existing->unique_item_key;
        $nextOrderAmount = $extras['has_order_amount'] ? $extras['order_amount_vnd'] : (int) ($existing->order_amount_vnd ?? 0);

        $nextItemStatus = $extras['shopee_item_status'] ?? $existing->shopee_item_status;
        $nextGrossCommission = $extras['gross_commission_vnd'] ?? $existing->gross_commission_vnd;
        $nextMcnFee = $extras['has_mcn_fee'] ? $extras['mcn_fee_vnd'] : (int) ($existing->mcn_fee_vnd ?? 0);
        $nextQuantity = $extras['has_quantity'] ? $extras['quantity'] : max(1, (int) ($existing->quantity ?? 1));
        $nextBuyerType = $extras['buyer_type'] ?? $existing->buyer_type;
        $nextInvalidReason = $extras['invalid_reason'] ?? $existing->invalid_reason;
        $nextSyncSource = $extras['sync_source'] ?? $existing->sync_source;
        $nextClickedAt = $extras['clicked_at'] ?? $existing->clicked_at;
        $nextCompletedAt = $extras['completed_at'] ?? $existing->completed_at;

        // Sub-case 2A: Post-unlock Clawback (target cashback dropped below already-unlocked amount)
        if ($oldUnlocked > 0 && $targetCashback < $oldUnlocked) {
            $clawbackAmount = $oldUnlocked - $targetCashback;

            if ($orderUser !== null && $oldPendingPortion > 0) {
                $this->walletService->adjustPending(
                    $orderUser,
                    -$oldPendingPortion,
                    $existing,
                    "Điều chỉnh chờ duyệt do clawback đơn #{$existing->order_id}",
                    $admin,
                );
            }

            if ($orderUser !== null && $clawbackAmount > 0) {
                $this->walletService->deductClawback(
                    $orderUser,
                    $clawbackAmount,
                    $existing,
                    "Truy thu (Clawback) đơn #{$existing->order_id} sau khi Shopee điều chỉnh/hủy",
                    $admin,
                );
            }

            $existing->fill([
                'import_batch_id' => $batch->id,
                'unique_item_key' => $nextUniqueKey,
                'model_id' => $nextModelId,
                'sync_source' => $nextSyncSource,
                'quantity' => $nextQuantity,
                'buyer_type' => $nextBuyerType,
                'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
                'shopee_item_status' => $nextItemStatus,
                'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
                'order_amount_vnd' => $nextOrderAmount,
                'gross_commission_vnd' => $nextGrossCommission,
                'mcn_fee_vnd' => $nextMcnFee,
                'net_commission_vnd' => $row['net_commission_vnd'],
                'cashback_amount_vnd' => $targetCashback,
                'unlocked_amount_vnd' => $targetCashback,
                'has_clawback' => true,
                'invalid_reason' => $nextInvalidReason,
                'clicked_at' => $nextClickedAt,
                'completed_at' => $nextCompletedAt,
                'last_synced_at' => $syncedAt,
                'raw_row_json' => $row['raw_row'] ?? $existing->raw_row_json,
            ])->save();

            CashbackOrderEvent::record($existing, CashbackOrderEvent::TYPE_CLAWBACK, [
                'import_batch_id' => $batch->id,
                'actor_id' => $admin?->id,
                'source' => $nextSyncSource ?? CashbackOrderEvent::SOURCE_CSV,
                'from_shopee_status' => $prevShopeeStatus,
                'to_shopee_status' => $existing->shopee_status,
                'from_item_status' => $prevItemStatus,
                'to_item_status' => $existing->shopee_item_status,
                'from_payout_status' => $previousPayoutStatus,
                'to_payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
                'cashback_delta_vnd' => $delta,
                'note' => $existing->invalid_reason ?: 'Shopee điều chỉnh hoặc hủy đơn sau kỳ đối soát, thu hồi phần hoàn tiền chênh lệch',
                'occurred_at' => $syncedAt,
            ]);

            $notify = null;
            if ($orderUser !== null && $orderUser->telegram_id && $clawbackAmount > 0) {
                $cbFmt = number_format($clawbackAmount, 0, ',', '.');
                $orderIdEsc = htmlspecialchars($existing->order_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $notify = [
                    'chat_id' => $orderUser->telegram_id,
                    'message' => "⚠️ <b>Thông báo điều chỉnh (Clawback) đơn hàng</b>\n\n"
                        ."• Mã đơn: <code>{$orderIdEsc}</code>\n"
                        ."• Shopee đã hủy/giảm hoa hồng sau kỳ đối soát.\n"
                        ."• Khấu trừ ví Khả dụng: <b>-{$cbFmt}đ</b>.",
                ];
            }

            $hook->onOrderSynced($existing->fresh() ?? $existing, $previousPayoutStatus);

            return [
                'outcome' => 'update',
                'cancelled' => $canonicalStatus === 'cancelled',
                'clawback' => true,
                'delta_vnd' => $delta,
                'notify' => $notify,
                'error' => null,
            ];
        }

        // Sub-case 2B: Non-clawback update (pending adjust, cancellation before unlock, completion, or post-unlock increase)
        $nextPayoutStatus = $this->determineNonClawbackPayoutStatus(
            $existing->payout_status,
            $oldUnlocked,
            $canonicalStatus,
            $targetCashback,
            $orderUser !== null,
            false // unlock runs via WalletService::unlockOrder below so ledger is always double-entry
        );

        $shouldAutoUnlock = $canonicalStatus === 'completed'
            && (bool) $settings->auto_unlock_completed
            && $orderUser !== null
            && $targetCashback > $oldUnlocked;

        $completedAtSame = $extras['completed_at'] === null
            || ($existing->completed_at !== null && $existing->completed_at->equalTo($extras['completed_at']));

        $unchanged = $delta === 0
            && ! $upgradeModel
            && $existing->payout_status === $nextPayoutStatus
            && $existing->shopee_status === $row['shopee_status']
            && $existing->shopee_item_status === $nextItemStatus
            && (int) $existing->net_commission_vnd === $row['net_commission_vnd']
            && ($extras['gross_commission_vnd'] === null || $existing->gross_commission_vnd === $extras['gross_commission_vnd'])
            && (! $extras['has_mcn_fee'] || (int) $existing->mcn_fee_vnd === $extras['mcn_fee_vnd'])
            && ($extras['invalid_reason'] === null || $existing->invalid_reason === $extras['invalid_reason'])
            && $completedAtSame
            && ! $shouldAutoUnlock
            && (bool) $existing->attribution_review === $needsReview;

        if ($unchanged) {
            CashbackOrder::query()->whereKey($existing->id)->update(['last_synced_at' => $syncedAt]);

            if ($previousPayoutStatus === CashbackOrder::PAYOUT_UNLOCKED) {
                // Heal any previously interrupted boost/referral hook for unlocked orders.
                $hook->onOrderSynced($existing->fresh() ?? $existing, CashbackOrder::PAYOUT_UNLOCKED);
            }

            return $this->skippedRowResult(null);
        }

        if ($orderUser !== null && $delta !== 0) {
            $note = $canonicalStatus === 'cancelled'
                ? "Hủy hoàn tiền chờ duyệt đơn #{$existing->order_id}"
                : "Cập nhật hoa hồng đơn #{$existing->order_id} (chênh lệch)";

            $this->walletService->adjustPending(
                $orderUser,
                $delta,
                $existing,
                $note,
                $admin,
            );
        }

        $wasAlreadyCancelled = $previousPayoutStatus === CashbackOrder::PAYOUT_CANCELLED;

        $existing->fill([
            'import_batch_id' => $batch->id,
            'unique_item_key' => $nextUniqueKey,
            'model_id' => $nextModelId,
            'sync_source' => $nextSyncSource,
            'user_id' => $orderUser?->id,
            'attribution_review' => $needsReview,
            'quantity' => $nextQuantity,
            'buyer_type' => $nextBuyerType,
            'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
            'shopee_item_status' => $nextItemStatus,
            'payout_status' => $nextPayoutStatus,
            'order_amount_vnd' => $nextOrderAmount,
            'gross_commission_vnd' => $nextGrossCommission,
            'mcn_fee_vnd' => $nextMcnFee,
            'net_commission_vnd' => $row['net_commission_vnd'],
            'cashback_amount_vnd' => $targetCashback,
            'invalid_reason' => $nextInvalidReason,
            'clicked_at' => $nextClickedAt,
            'completed_at' => $nextCompletedAt,
            'last_synced_at' => $syncedAt,
            'raw_row_json' => $row['raw_row'] ?? $existing->raw_row_json,
        ])->save();

        $statusChanged = $prevShopeeStatus !== $existing->shopee_status
            || $prevItemStatus !== $existing->shopee_item_status
            || $previousPayoutStatus !== $nextPayoutStatus;

        if ($canonicalStatus === 'cancelled' && ! $wasAlreadyCancelled) {
            $eventType = CashbackOrderEvent::TYPE_CANCELLED;
            $eventNote = $existing->invalid_reason ?: 'Đơn hàng chuyển sang trạng thái hủy / không hợp lệ';
        } elseif ($statusChanged) {
            $eventType = CashbackOrderEvent::TYPE_STATUS_CHANGED;
            $eventNote = 'Trạng thái đơn chuyển từ '
                .CashbackOrder::labelForShopeeStatus($prevShopeeStatus)
                .' sang '
                .CashbackOrder::labelForShopeeStatus($existing->shopee_status);
        } else {
            $eventType = CashbackOrderEvent::TYPE_COMMISSION_CHANGED;
            $eventNote = 'Cập nhật giá trị hoàn tiền theo báo cáo đối soát mới nhất';
        }

        CashbackOrderEvent::record($existing, $eventType, [
            'import_batch_id' => $batch->id,
            'actor_id' => $admin?->id,
            'source' => $nextSyncSource ?? CashbackOrderEvent::SOURCE_CSV,
            'from_shopee_status' => $prevShopeeStatus,
            'to_shopee_status' => $existing->shopee_status,
            'from_item_status' => $prevItemStatus,
            'to_item_status' => $existing->shopee_item_status,
            'from_payout_status' => $previousPayoutStatus,
            'to_payout_status' => $nextPayoutStatus,
            'cashback_delta_vnd' => $delta,
            'note' => $eventNote,
            'occurred_at' => $syncedAt,
        ]);

        if ($shouldAutoUnlock) {
            $this->walletService->unlockOrder(
                $existing,
                $admin,
                notifyTelegram: true,
                runMonetizationHooks: false,
                unlockSource: CashbackOrderEvent::SOURCE_AUTO_UNLOCK,
            );
        }

        $hook->onOrderSynced($existing->fresh() ?? $existing, $previousPayoutStatus);

        return [
            'outcome' => 'update',
            'cancelled' => $canonicalStatus === 'cancelled' && ! $wasAlreadyCancelled,
            'clawback' => false,
            'delta_vnd' => $delta,
            'notify' => null,
            'error' => null,
        ];
    }

    /**
     * @return array{outcome: string, cancelled: bool, clawback: bool, delta_vnd: int, notify: null, error: ?string}
     */
    private function skippedRowResult(?string $error): array
    {
        return [
            'outcome' => 'skip',
            'cancelled' => false,
            'clawback' => false,
            'delta_vnd' => 0,
            'notify' => null,
            'error' => $error,
        ];
    }

    /**
     * Validates required identifiers and Shopee status before a row is allowed to touch data.
     *
     * @param  array<string, mixed>  $row
     */
    private function rowValidationError(array $row): ?string
    {
        if (trim((string) ($row['order_id'] ?? '')) === '') {
            return 'Thiếu Mã đơn hàng (order_id).';
        }

        foreach (['order_id' => 'Mã đơn hàng (order_id)', 'item_id' => 'Mã sản phẩm (item_id)', 'model_id' => 'Mã phân loại (model_id)'] as $field => $label) {
            if (mb_strlen(trim((string) ($row[$field] ?? ''))) > 64) {
                return "{$label} vượt quá 64 ký tự.";
            }
        }

        $rawStatus = trim((string) ($row['shopee_status'] ?? ''));
        if ($rawStatus === '') {
            return 'Thiếu Trạng thái đơn hàng (Order Status).';
        }

        $hasNetCommission = array_key_exists('has_net_commission', $row)
            ? (bool) $row['has_net_commission']
            : (array_key_exists('net_commission_vnd', $row)
                && $row['net_commission_vnd'] !== null
                && ! in_array(trim((string) $row['net_commission_vnd']), ['', '-', '--'], true));

        if (! $hasNetCommission) {
            $itemStatusRaw = $row['shopee_item_status'] ?? $row['item_status'] ?? null;
            $fraudRaw = $row['fraud_status'] ?? null;
            $canonical = $this->normalizeStatus(
                $rawStatus,
                is_string($itemStatusRaw) && trim($itemStatusRaw) !== '' ? trim($itemStatusRaw) : null,
                is_string($fraudRaw) && trim($fraudRaw) !== '' ? trim($fraudRaw) : null,
            );
            if ($canonical !== 'cancelled') {
                return 'Thiếu giá trị Hoa hồng ròng hoặc Tổng hoa hồng (Net/Total Commission) cho đơn chưa hủy.';
            }
        }

        return null;
    }

    /**
     * Formula: floor(max(0, net_commission) * rate / 100) — never overpays by rounding up.
     */
    public function calculateCashbackVnd(float|int $netCommissionVnd, int $ratePercent): int
    {
        if ($netCommissionVnd <= 0 || $ratePercent <= 0) {
            return 0;
        }

        return (int) floor((max(0.0, (float) $netCommissionVnd) * $ratePercent) / 100);
    }

    /**
     * Parses VND/number formats from both Vietnamese (150.000,50 ₫) and English (150,000.50) exports.
     */
    public function parseNumericAmount(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }

        $str = trim((string) ($raw ?? ''));
        if ($str === '' || $str === '-' || $str === '--') {
            return 0.0;
        }

        $negative = false;
        if (str_starts_with($str, '(') && str_ends_with($str, ')')) {
            $negative = true;
            $str = substr($str, 1, -1);
        }
        if (str_contains($str, '-')) {
            $negative = true;
        }

        // Keep only digits, dots, and commas.
        $cleaned = preg_replace('/[^0-9.,]/', '', $str) ?? '';
        if ($cleaned === '') {
            return 0.0;
        }

        $hasDot = str_contains($cleaned, '.');
        $hasComma = str_contains($cleaned, ',');

        if ($hasDot && $hasComma) {
            $lastDot = strrpos($cleaned, '.');
            $lastComma = strrpos($cleaned, ',');
            if ($lastDot > $lastComma) {
                // EN: 150,000.50
                $normalized = str_replace(',', '', $cleaned);
            } else {
                // VN: 150.000,50
                $normalized = str_replace(['.', ','], ['', '.'], $cleaned);
            }
        } elseif ($hasComma) {
            if (substr_count($cleaned, ',') > 1) {
                $normalized = str_replace(',', '', $cleaned);
            } elseif (preg_match('/^[1-9]\d{0,2},\d{3}$/', $cleaned)) {
                $normalized = str_replace(',', '', $cleaned);
            } else {
                $normalized = str_replace(',', '.', $cleaned);
            }
        } elseif ($hasDot) {
            if (substr_count($cleaned, '.') > 1) {
                $normalized = str_replace('.', '', $cleaned);
            } elseif (preg_match('/^[1-9]\d{0,2}\.\d{3}$/', $cleaned)) {
                // Vietnamese VND thousand dot e.g. "15.000" or "250.000" (1-3 leading digits; >= 1.000.000 hits substr_count > 1)
                $normalized = str_replace('.', '', $cleaned);
            } else {
                $normalized = $cleaned;
            }
        } else {
            $normalized = $cleaned;
        }

        $value = (float) $normalized;

        return $negative ? -$value : $value;
    }

    /**
     * Normalizes Shopee VN & EN statuses (plus optional item_status and fraud_status)
     * into canonical payout lifecycle: 'pending' | 'completed' | 'cancelled'.
     */
    public function normalizeStatus(string $orderStatus, ?string $itemStatus = null, ?string $fraudStatus = null): string
    {
        if ($fraudStatus !== null && trim($fraudStatus) !== '') {
            $fraudNorm = $this->normalizeHeader($fraudStatus);
            $safeFraudValues = [
                'unverified', 'verified', 'normal', 'clean', 'none', 'no',
                'non_fraud', 'non fraud', 'not_fraud', 'not fraud', 'no_fraud', 'no fraud',
                'khong gian lan', 'chua gian lan', 'khong co gian lan',
                '0', 'false',
            ];
            if (! in_array($fraudNorm, $safeFraudValues, true)) {
                foreach (['fraud', 'gian lan', 'invalid', 'khong hop le', 'reject', 'tu choi'] as $kw) {
                    if ($this->matchesStatusKeyword($fraudNorm, $kw)) {
                        return 'cancelled';
                    }
                }
            }
        }

        if ($itemStatus !== null && trim($itemStatus) !== '') {
            $itemCanonical = $this->classifySingleStatus($itemStatus);
            if ($itemCanonical === 'cancelled') {
                return 'cancelled';
            }
        }

        return $this->classifySingleStatus($orderStatus);
    }

    private function classifySingleStatus(string $raw): string
    {
        $norm = $this->normalizeHeader($raw);

        // 1. Cancelled / invalid / returned / fraud statuses take highest priority.
        $cancelledKeywords = [
            'cancel', 'da huy', 'huy', 'invalid', 'khong hop le',
            'reject', 'tu choi', 'return', 'tra hang', 'refund',
            'hoan tien', 'failed', 'that bai', 'void', 'fraud', 'gian lan',
        ];
        foreach ($cancelledKeywords as $kw) {
            if ($this->matchesStatusKeyword($norm, $kw)) {
                return 'cancelled';
            }
        }

        // 2. Explicit non-completed / paid-not-completed statuses MUST stay pending
        //    so unpaid/paid/incomplete/unverified orders never unlock funds prematurely.
        $pendingKeywords = [
            'unpaid', 'chua thanh toan', 'cho thanh toan',
            'paid', 'da thanh toan',
            'chua hoan thanh', 'khong hoan thanh', 'incomplete', 'unverified',
            'pending', 'processing', 'dang cho', 'dang xu ly', 'cho xac nhan', 'cho duyet',
        ];
        foreach ($pendingKeywords as $kw) {
            if ($this->matchesStatusKeyword($norm, $kw)) {
                return 'pending';
            }
        }

        // 3. Verified completion keywords.
        $completedKeywords = [
            'complet', 'hoan thanh', 'da hoan thanh', 'validat',
            'verif', 'da xac nhan', 'hop le', 'approved',
        ];
        foreach ($completedKeywords as $kw) {
            if ($this->matchesStatusKeyword($norm, $kw)) {
                return 'completed';
            }
        }

        return 'pending';
    }

    /**
     * Matches a status keyword unless the occurrence is negated ("Chưa hủy", "Không gian lận", "Không hoàn tiền").
     */
    private function matchesStatusKeyword(string $norm, string $keyword): bool
    {
        $offset = 0;
        while (($position = strpos($norm, $keyword, $offset)) !== false) {
            if (! $this->isNegatedOccurrence($norm, $position)) {
                return true;
            }
            $offset = $position + strlen($keyword);
        }

        return false;
    }

    private function isNegatedOccurrence(string $norm, int $position): bool
    {
        return CashbackOrder::isStatusKeywordNegated($norm, $position);
    }

    private function determineNonClawbackPayoutStatus(
        string $currentPayoutStatus,
        int $oldUnlocked,
        string $canonicalStatus,
        int $targetCashback,
        bool $hasUser,
        bool $autoUnlockCompleted,
    ): string {
        if ($canonicalStatus === 'cancelled') {
            return $currentPayoutStatus === CashbackOrder::PAYOUT_CLAWBACK
                ? CashbackOrder::PAYOUT_CLAWBACK
                : CashbackOrder::PAYOUT_CANCELLED;
        }

        if ($canonicalStatus === 'completed') {
            if ($oldUnlocked > 0 && $targetCashback === $oldUnlocked) {
                return $currentPayoutStatus === CashbackOrder::PAYOUT_CLAWBACK
                    ? CashbackOrder::PAYOUT_CLAWBACK
                    : CashbackOrder::PAYOUT_UNLOCKED;
            }

            if ($autoUnlockCompleted && $hasUser && $targetCashback > 0) {
                return CashbackOrder::PAYOUT_UNLOCKED;
            }

            return CashbackOrder::PAYOUT_READY;
        }

        if ($oldUnlocked > 0 && $targetCashback === $oldUnlocked) {
            return $currentPayoutStatus;
        }

        return CashbackOrder::PAYOUT_PENDING;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{user: ?User, converted_link: ?ConvertedLink, review: bool}
     */
    private function resolveAttribution(array $row, ?int $existingUserId = null): array
    {
        if ($existingUserId !== null) {
            return ['user' => User::query()->find($existingUserId), 'converted_link' => null, 'review' => false];
        }

        $sub1 = (string) ($row['sub1'] ?? '');
        $sub4 = (string) ($row['sub4'] ?? '');
        if ($sub1 === '' || $sub1 === 'guest') {
            $guestLink = $sub4 !== '' && preg_match('/^c([0-9]+)$/D', $sub4, $matches)
                ? ConvertedLink::query()->find((int) $matches[1])
                : null;

            return ['user' => null, 'converted_link' => null, 'review' => $sub4 !== '' && ($guestLink === null || $guestLink->user_id !== null)];
        }

        $user = preg_match('/^a[a-f0-9]{32}$/D', $sub1)
            ? User::query()->where('attribution_code', $sub1)->first()
            : null;
        if ($user === null) {
            // Sequential legacy IDs are not proof of ownership. Keep the order for review.
            return ['user' => null, 'converted_link' => null, 'review' => true];
        }

        if ($sub4 === '') {
            // General campaign links have only the opaque member code.
            return ['user' => $user, 'converted_link' => null, 'review' => false];
        }

        $link = preg_match('/^l[a-f0-9]{32}$/D', $sub4)
            ? ConvertedLink::query()->where('attribution_code', $sub4)->first()
            : null;
        if ($link === null || $link->user_id !== $user->id) {
            return ['user' => null, 'converted_link' => null, 'review' => true];
        }
        $stored = ShopeeAffiliateService::parseSubIds($link->sub_id);
        if ($stored['sub1'] !== $sub1 || $stored['sub4'] !== $sub4
            || (! empty($row['affiliate_id']) && (string) $row['affiliate_id'] !== $link->affiliate_id)) {
            return ['user' => null, 'converted_link' => null, 'review' => true];
        }

        return ['user' => $user, 'converted_link' => $link, 'review' => false];
    }

    public function approveAttributionReview(CashbackOrder $order, User $member, User $admin, string $reason): CashbackOrder
    {
        $reason = trim($reason);
        if (! $admin->fresh()?->is_admin || mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new DomainException('Cần quản trị viên và lý do đối soát từ 10 đến 500 ký tự.');
        }

        return DB::transaction(function () use ($order, $member, $admin, $reason): CashbackOrder {
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $member = User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            if (! $locked->attribution_review || $locked->user_id !== null || $locked->cashback_amount_vnd !== 0 || $locked->unlocked_amount_vnd !== 0) {
                throw new DomainException('Đơn hàng không còn đủ điều kiện đối soát.');
            }
            $status = $this->normalizeStatus($locked->shopee_status, $locked->shopee_item_status);
            if ($status === 'cancelled' || $locked->payout_status === CashbackOrder::PAYOUT_CANCELLED) {
                throw new DomainException('Không ghi tiền hoàn cho đơn đã hủy.');
            }
            $previousPayoutStatus = (string) $locked->payout_status;
            $nextPayoutStatus = $status === 'completed' ? CashbackOrder::PAYOUT_READY : CashbackOrder::PAYOUT_PENDING;
            $rate = $member->effectiveCashbackRate();
            $amount = $this->calculateCashbackVnd($locked->net_commission_vnd, $rate);
            $locked->update([
                'user_id' => $member->id,
                'cashback_rate_percent' => $rate,
                'cashback_amount_vnd' => $amount,
                'payout_status' => $nextPayoutStatus,
                'attribution_review' => false,
                'attribution_reviewed_by' => $admin->id,
                'attribution_reviewed_at' => now(),
                'attribution_review_note' => $reason,
            ]);
            if ($amount > 0) {
                $this->walletService->addPending($member, $amount, $locked, 'Đối soát attribution: '.$reason, $admin);
            }

            CashbackOrderEvent::record($locked, CashbackOrderEvent::TYPE_ATTRIBUTION_APPROVED, [
                'actor_id' => $admin->id,
                'source' => CashbackOrderEvent::SOURCE_ATTRIBUTION_REVIEW,
                'from_shopee_status' => $locked->shopee_status,
                'to_shopee_status' => $locked->shopee_status,
                'from_item_status' => $locked->shopee_item_status,
                'to_item_status' => $locked->shopee_item_status,
                'from_payout_status' => $previousPayoutStatus,
                'to_payout_status' => $nextPayoutStatus,
                'cashback_amount_vnd' => $amount,
                'cashback_delta_vnd' => $amount,
                'note' => 'Quản trị viên đã xác nhận đối soát đơn hàng cho tài khoản',
            ]);

            app(AdminAuditLogService::class)->record(
                action: 'cashback_orders.attribution_approved',
                admin: $admin,
                subject: $locked,
                oldValues: [
                    'user_id' => null,
                    'payout_status' => $previousPayoutStatus,
                    'cashback_amount_vnd' => 0,
                    'attribution_review' => true,
                    'net_commission_vnd' => (int) $locked->net_commission_vnd,
                ],
                newValues: [
                    'user_id' => $member->id,
                    'payout_status' => $nextPayoutStatus,
                    'cashback_amount_vnd' => $amount,
                    'cashback_rate_percent' => $rate,
                    'attribution_review' => false,
                    'attribution_reviewed_by' => $admin->id,
                    'attribution_reviewed_at' => $locked->attribution_reviewed_at?->toIso8601String(),
                ],
                reason: $reason,
            );

            $fresh = $locked->fresh() ?? $locked;
            ($this->orderMonetizationHookService ?? app(OrderMonetizationHookService::class))
                ->onOrderSynced($fresh, '');

            return $fresh;
        });
    }

    private function resolveInitialRate(?User $user, ?ConvertedLink $convertedLink, AppSetting $settings): int
    {
        if ($user === null) {
            return 0;
        }

        if ($convertedLink !== null && $convertedLink->cashback_rate_snapshot !== null) {
            return (int) $convertedLink->cashback_rate_snapshot;
        }

        if ($user->custom_cashback_rate !== null) {
            return (int) $user->custom_cashback_rate;
        }

        return (int) $settings->default_cashback_rate;
    }

    /**
     * Reads either CSV or XLSX into normalized row arrays with deterministic unique_item_key.
     *
     * @return array{
     *     filename: string,
     *     detected_columns: array<string, string>,
     *     rows: array<int, array<string, mixed>>
     * }
     */
    private function parseReportFile(string $filePath, ?string $originalFilename = null): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new DomainException('Không thể đọc file báo cáo Shopee đã tải lên.');
        }

        $displayName = $originalFilename !== null && trim($originalFilename) !== ''
            ? basename($originalFilename)
            : basename($filePath);

        $isXlsx = $this->isXlsxFile($filePath, $displayName);
        $syncSource = $isXlsx ? CashbackOrderEvent::SOURCE_XLSX : CashbackOrderEvent::SOURCE_CSV;
        $rawRows = $isXlsx
            ? $this->readXlsxRows($filePath)
            : $this->readCsvRows($filePath);

        if ($rawRows === []) {
            throw new DomainException('File báo cáo trống, không có dữ liệu.');
        }

        $headerInfo = $this->locateAndMapHeaders($rawRows);
        if ($headerInfo === null) {
            throw new DomainException('Không tìm thấy cột Mã đơn hàng (Order ID / Mã đơn hàng) trong file báo cáo Shopee.');
        }

        $headerRowIndex = $headerInfo['row_index'];
        $columnIndexes = $headerInfo['indexes'];
        $detectedColumns = $headerInfo['labels'];
        $rawHeaders = $headerInfo['raw_headers'];
        $netIsFallback = (bool) ($headerInfo['net_commission_is_fallback'] ?? false);

        if (! isset($columnIndexes['shopee_status'])) {
            throw new DomainException('Thiếu cột Trạng thái đơn hàng (Order Status) trong file báo cáo Shopee.');
        }
        if (! isset($columnIndexes['net_commission_vnd'])) {
            throw new DomainException('Thiếu cột Hoa hồng ròng hoặc Tổng hoa hồng (Net Commission / Total Commission) trong file báo cáo Shopee.');
        }

        $hasQuantityColumn = isset($columnIndexes['quantity']);
        $hasOrderAmountColumn = isset($columnIndexes['order_amount_vnd']);

        $parsedRows = [];
        $seenBaseKeys = [];

        for ($i = $headerRowIndex + 1; $i < count($rawRows); $i++) {
            $cells = $rawRows[$i];
            if ($this->isRowBlank($cells)) {
                continue;
            }

            $getCell = static function (string $field) use ($cells, $columnIndexes): mixed {
                if (! isset($columnIndexes[$field])) {
                    return null;
                }

                return $cells[$columnIndexes[$field]] ?? null;
            };

            $orderId = trim((string) ($getCell('order_id') ?? ''));
            $itemId = trim((string) ($getCell('item_id') ?? ''));
            $modelId = trim((string) ($getCell('model_id') ?? ''));
            $itemName = trim((string) ($getCell('item_name') ?? ''));
            $shopeeStatus = trim((string) ($getCell('shopee_status') ?? ''));
            $itemStatus = $getCell('item_status') !== null ? trim((string) $getCell('item_status')) : null;

            $orderAmountRaw = $getCell('order_amount_vnd');
            $hasOrderAmount = $hasOrderAmountColumn
                && $orderAmountRaw !== null
                && trim((string) $orderAmountRaw) !== ''
                && trim((string) $orderAmountRaw) !== '-';
            $orderAmountFloat = $hasOrderAmount ? $this->parseNumericAmount($orderAmountRaw) : 0.0;

            $mcnFeeRaw = $getCell('mcn_fee_vnd');
            $hasMcnFee = $mcnFeeRaw !== null && trim((string) $mcnFeeRaw) !== '' && trim((string) $mcnFeeRaw) !== '-';
            $mcnFeeVnd = $hasMcnFee ? (int) round(abs($this->parseNumericAmount($mcnFeeRaw))) : 0;

            $grossRaw = $getCell('gross_commission_vnd');
            $grossCommissionVnd = ($grossRaw !== null && trim((string) $grossRaw) !== '' && trim((string) $grossRaw) !== '-')
                ? (int) floor(max(0.0, $this->parseNumericAmount($grossRaw)))
                : null;

            $netCommissionRawCell = $getCell('net_commission_vnd');
            $hasNetCommission = $netCommissionRawCell !== null
                && ! in_array(trim((string) $netCommissionRawCell), ['', '-', '--'], true);
            $commissionRawFloat = $this->parseNumericAmount($netCommissionRawCell);
            if ($netIsFallback) {
                // Fallback "Total Commission" is gross: subtract MCN fee before computing cashback.
                $grossCommissionVnd ??= (int) floor(max(0.0, $commissionRawFloat));
                $netCommissionFloat = $hasMcnFee ? max(0.0, $commissionRawFloat - $mcnFeeVnd) : $commissionRawFloat;
            } else {
                $netCommissionFloat = $commissionRawFloat;
                if ($grossCommissionVnd === null && $mcnFeeVnd > 0) {
                    $grossCommissionVnd = max(0, (int) floor(max(0.0, $netCommissionFloat))) + $mcnFeeVnd;
                }
            }
            $netCommissionVnd = (int) floor($netCommissionFloat);

            $qtyRaw = $getCell('quantity');
            $hasQuantity = $hasQuantityColumn
                && $qtyRaw !== null
                && is_numeric(trim((string) $qtyRaw))
                && (int) $qtyRaw > 0;
            $quantity = $hasQuantity ? (int) $qtyRaw : null;

            $buyerTypeRaw = trim((string) ($getCell('buyer_type') ?? ''));
            $buyerType = $buyerTypeRaw !== '' && $buyerTypeRaw !== '-' ? mb_substr($buyerTypeRaw, 0, 32) : null;

            $fraudStatusRaw = trim((string) ($getCell('fraud_status') ?? ''));
            $fraudStatus = $fraudStatusRaw !== '' && $fraudStatusRaw !== '-' ? mb_substr($fraudStatusRaw, 0, 64) : null;

            $invalidReasonRaw = trim((string) ($getCell('invalid_reason') ?? ''));
            $invalidReason = $invalidReasonRaw !== '' && $invalidReasonRaw !== '-' ? mb_substr($invalidReasonRaw, 0, 255) : null;

            $affiliateIdRaw = trim((string) ($getCell('affiliate_id') ?? ''));
            $affiliateId = $affiliateIdRaw !== '' && $affiliateIdRaw !== '-' ? mb_substr($affiliateIdRaw, 0, 32) : null;

            $sub1 = $this->cleanSubValue($getCell('sub1'));
            $sub2 = $this->cleanSubValue($getCell('sub2'));
            $sub3 = $this->cleanSubValue($getCell('sub3'));
            $sub4 = $this->cleanSubValue($getCell('sub4'));
            $sub5 = $this->cleanSubValue($getCell('sub5'));

            if ($sub1 === null && $sub2 === null && $sub3 === null && $sub4 === null && $sub5 === null) {
                $combinedSub = $getCell('sub_id');
                if ($combinedSub !== null && trim((string) $combinedSub) !== '') {
                    $split = ShopeeAffiliateService::parseSubIds((string) $combinedSub);
                    $sub1 = $split['sub1'];
                    $sub2 = $split['sub2'];
                    $sub3 = $split['sub3'];
                    $sub4 = $split['sub4'];
                    $sub5 = $split['sub5'];
                }
            }

            $clickedAt = $this->parseDateValue($getCell('clicked_at'));
            $orderedAt = $this->parseDateValue($getCell('ordered_at'));
            $completedAt = $this->parseDateValue($getCell('completed_at'));

            $uniqueKey = '';
            if ($orderId !== '') {
                $baseKey = sprintf(
                    '%s:%s:%s',
                    $orderId,
                    $itemId !== '' ? $itemId : 'noitem',
                    $modelId !== '' ? $modelId : 'nomodel'
                );
                $seenBaseKeys[$baseKey] = ($seenBaseKeys[$baseKey] ?? 0) + 1;
                $occurrence = $seenBaseKeys[$baseKey];
                $uniqueKey = $occurrence === 1 ? $baseKey : "{$baseKey}#{$occurrence}";

                if (strlen($uniqueKey) > 191) {
                    $uniqueKey = substr($uniqueKey, 0, 148).':'.sha1($uniqueKey);
                }
            }

            $rawAssoc = [];
            foreach ($rawHeaders as $colIdx => $colName) {
                $label = $colName !== '' ? $colName : "col_{$colIdx}";
                $val = $cells[$colIdx] ?? null;
                $rawAssoc[$label] = $val instanceof DateTimeInterface ? $val->format('Y-m-d H:i:s') : $val;
            }

            $parsedRows[] = [
                'line_number' => $i + 1,
                'unique_item_key' => $uniqueKey,
                'order_id' => $orderId,
                'item_id' => $itemId,
                'model_id' => $modelId,
                'item_name' => $itemName,
                'quantity' => $quantity,
                'buyer_type' => $buyerType,
                'shopee_status' => $shopeeStatus,
                'item_status' => $itemStatus !== null && $itemStatus !== '' ? $itemStatus : null,
                'shopee_item_status' => $itemStatus !== null && $itemStatus !== '' ? $itemStatus : null,
                'fraud_status' => $fraudStatus,
                'invalid_reason' => $invalidReason,
                'affiliate_id' => $affiliateId,
                'order_amount_vnd' => $hasOrderAmount ? (int) round($orderAmountFloat) : null,
                'gross_commission_vnd' => $grossCommissionVnd,
                'mcn_fee_vnd' => $hasMcnFee ? $mcnFeeVnd : null,
                'has_net_commission' => $hasNetCommission,
                'net_commission_float' => $netCommissionFloat,
                'net_commission_vnd' => $netCommissionVnd,
                'sub1' => $sub1,
                'sub2' => $sub2,
                'sub3' => $sub3,
                'sub4' => $sub4,
                'sub5' => $sub5,
                'clicked_at' => $clickedAt,
                'ordered_at' => $orderedAt,
                'completed_at' => $completedAt,
                'sync_source' => $syncSource,
                'raw_row' => $rawAssoc,
            ];
        }

        return [
            'filename' => $displayName,
            'detected_columns' => $detectedColumns,
            'rows' => $parsedRows,
        ];
    }

    private function isXlsxFile(string $filePath, string $displayName): bool
    {
        $ext = strtolower(pathinfo($displayName, PATHINFO_EXTENSION));
        if ($ext === 'xlsx') {
            return true;
        }
        if ($ext === 'csv' || $ext === 'txt') {
            return false;
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);

        return $magic === "PK\x03\x04";
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readCsvRows(string $filePath): array
    {
        $delimiter = $this->detectCsvDelimiter($filePath);
        $csv = CsvReader::from($filePath, 'r');
        $csv->setDelimiter($delimiter);

        $rows = [];
        foreach ($csv->getRecords() as $index => $record) {
            $values = array_values($record);
            if ($index === 0 && isset($values[0]) && is_string($values[0])) {
                $values[0] = preg_replace('/^\xEF\xBB\xBF/', '', $values[0]) ?? $values[0];
            }
            $rows[] = $values;
        }

        return $rows;
    }

    private function detectCsvDelimiter(string $filePath): string
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return ',';
        }

        $sample = '';
        for ($i = 0; $i < 5 && ! feof($handle); $i++) {
            $line = fgets($handle);
            if ($line !== false && trim($line) !== '') {
                $sample = $line;

                break;
            }
        }
        fclose($handle);

        $candidates = [',', ';', "\t"];
        $best = ',';
        $bestCount = -1;

        foreach ($candidates as $delim) {
            $count = substr_count($sample, $delim);
            if ($count > $bestCount) {
                $bestCount = $count;
                $best = $delim;
            }
        }

        return $best;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readXlsxRows(string $filePath): array
    {
        $reader = new XlsxReader;
        $rows = [];

        try {
            $reader->open($filePath);

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }

                if ($rows !== []) {
                    break;
                }
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    /**
     * Scans up to first 10 rows to find the Shopee header row and maps VN/EN columns.
     *
     * @param  array<int, array<int, mixed>>  $rawRows
     * @return array{row_index: int, indexes: array<string, int>, labels: array<string, string>, raw_headers: array<int, string>, net_commission_is_fallback: bool}|null
     */
    private function locateAndMapHeaders(array $rawRows): ?array
    {
        $scanLimit = min(10, count($rawRows));

        for ($r = 0; $r < $scanLimit; $r++) {
            $cells = $rawRows[$r];
            $indexes = [];
            $labels = [];
            $rawHeaders = [];
            $netPrimaryIdx = null;
            $netPrimaryLabel = null;
            $netFallbackIdx = null;
            $netFallbackLabel = null;

            foreach ($cells as $colIdx => $cellValue) {
                $rawLabel = trim((string) ($cellValue instanceof DateTimeInterface ? $cellValue->format('Y-m-d') : ($cellValue ?? '')));
                $rawLabel = preg_replace('/^\xEF\xBB\xBF/', '', $rawLabel) ?? $rawLabel;
                $rawHeaders[$colIdx] = $rawLabel;
                $norm = $this->normalizeHeader($rawLabel);

                if ($norm === '') {
                    continue;
                }

                foreach (self::HEADER_ALIASES as $field => $aliases) {
                    if (! in_array($norm, $aliases, true)) {
                        continue;
                    }

                    if ($field === 'net_commission_primary') {
                        if ($netPrimaryIdx === null) {
                            $netPrimaryIdx = $colIdx;
                            $netPrimaryLabel = $rawLabel;
                        }
                    } elseif ($field === 'net_commission_fallback') {
                        if ($netFallbackIdx === null) {
                            $netFallbackIdx = $colIdx;
                            $netFallbackLabel = $rawLabel;
                        }
                    } elseif (! isset($indexes[$field])) {
                        $indexes[$field] = $colIdx;
                        $labels[$field] = $rawLabel;
                    }
                }
            }

            if ($netPrimaryIdx !== null) {
                $indexes['net_commission_vnd'] = $netPrimaryIdx;
                $labels['net_commission_vnd'] = (string) $netPrimaryLabel;

                // Preserve fallback "Total Commission" column as gross_commission_vnd when both exist.
                if ($netFallbackIdx !== null && ! isset($indexes['gross_commission_vnd'])) {
                    $indexes['gross_commission_vnd'] = $netFallbackIdx;
                    $labels['gross_commission_vnd'] = (string) $netFallbackLabel;
                }
            } elseif ($netFallbackIdx !== null) {
                $indexes['net_commission_vnd'] = $netFallbackIdx;
                $labels['net_commission_vnd'] = (string) $netFallbackLabel;
            }

            if (isset($indexes['order_id'])) {
                return [
                    'row_index' => $r,
                    'indexes' => $indexes,
                    'labels' => $labels,
                    'raw_headers' => $rawHeaders,
                    'net_commission_is_fallback' => $netPrimaryIdx === null && $netFallbackIdx !== null,
                ];
            }
        }

        return null;
    }

    private function normalizeHeader(string $header): string
    {
        $stripped = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
        $ascii = VietnamBanks::stripVietnameseDiacritics($stripped);
        $lower = strtolower($ascii);
        $clean = preg_replace('/[^a-z0-9_]+/', ' ', $lower) ?? '';

        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }

    /**
     * @param  array<int, mixed>  $cells
     */
    private function isRowBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell instanceof DateTimeInterface) {
                return false;
            }
            if (trim((string) ($cell ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    private function cleanSubValue(mixed $raw): ?string
    {
        $val = trim((string) ($raw ?? ''));
        if ($val === '' || $val === '-' || $val === '--') {
            return null;
        }

        return mb_substr($val, 0, 64);
    }

    private function parseDateValue(mixed $raw): ?Carbon
    {
        if ($raw instanceof DateTimeInterface) {
            return Carbon::instance($raw);
        }

        $str = trim((string) ($raw ?? ''));
        if ($str === '' || $str === '-') {
            return null;
        }

        try {
            return Carbon::parse($str);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Locates an existing CashbackOrder matching a row. Cross-source dedupe only matches an
     * unambiguous order_id+item_id+model_id key; a legacy blank-model record may be upgraded
     * once when a single variant arrives, while a blank-model row against multiple variants is ambiguous.
     *
     * @param  array<string, mixed>  $row
     * @return array{order: ?CashbackOrder, ambiguous: bool}
     */
    private function findExistingOrderForRow(array $row, bool $lockForUpdate): array
    {
        $query = CashbackOrder::query()->where('unique_item_key', (string) ($row['unique_item_key'] ?? ''));
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $existing = $query->first();

        if ($existing !== null) {
            return ['order' => $existing, 'ambiguous' => false];
        }

        $orderId = trim((string) ($row['order_id'] ?? ''));
        $itemId = trim((string) ($row['item_id'] ?? ''));
        if ($orderId === '' || $itemId === '') {
            return ['order' => null, 'ambiguous' => false];
        }

        $matchQuery = CashbackOrder::query()
            ->where('order_id', $orderId)
            ->where('item_id', $itemId);
        if ($lockForUpdate) {
            $matchQuery->lockForUpdate();
        }
        $matches = $matchQuery->get();

        if ($matches->isEmpty()) {
            return ['order' => null, 'ambiguous' => false];
        }

        $rowModel = trim((string) ($row['model_id'] ?? ''));
        if ($rowModel === '') {
            if ($matches->count() === 1) {
                return ['order' => $matches->first(), 'ambiguous' => false];
            }

            return ['order' => null, 'ambiguous' => true];
        }

        $exactModel = $matches->first(
            static fn (CashbackOrder $match): bool => trim((string) ($match->model_id ?? '')) === $rowModel
        );
        if ($exactModel !== null) {
            return ['order' => $exactModel, 'ambiguous' => false];
        }

        if ($matches->count() === 1 && trim((string) ($matches->first()->model_id ?? '')) === '') {
            return ['order' => $matches->first(), 'ambiguous' => false];
        }

        return ['order' => null, 'ambiguous' => false];
    }

    /**
     * Safely defaults optional/new parsed-row keys for backward compatibility with legacy callers and tests.
     *
     * @param  array<string, mixed>  $row
     * @return array{
     *   shopee_item_status: ?string,
     *   fraud_status: ?string,
     *   gross_commission_vnd: ?int,
     *   mcn_fee_vnd: int,
     *   has_mcn_fee: bool,
     *   quantity: int,
     *   has_quantity: bool,
     *   order_amount_vnd: int,
     *   has_order_amount: bool,
     *   buyer_type: ?string,
     *   invalid_reason: ?string,
     *   sync_source: ?string,
     *   clicked_at: ?Carbon,
     *   ordered_at: ?Carbon,
     *   completed_at: ?Carbon
     * }
     */
    private function normalizeRowExtras(array $row): array
    {
        $rawItemStatus = $row['shopee_item_status'] ?? $row['item_status'] ?? null;
        $itemStatus = is_string($rawItemStatus) && trim($rawItemStatus) !== ''
            ? mb_substr(trim($rawItemStatus), 0, 64)
            : null;

        $rawFraud = $row['fraud_status'] ?? null;
        $fraudStatus = is_string($rawFraud) && trim($rawFraud) !== ''
            ? mb_substr(trim($rawFraud), 0, 64)
            : null;

        $grossVnd = array_key_exists('gross_commission_vnd', $row) && is_numeric($row['gross_commission_vnd'])
            ? max(0, (int) $row['gross_commission_vnd'])
            : null;

        $hasMcnFee = array_key_exists('mcn_fee_vnd', $row) && is_numeric($row['mcn_fee_vnd']);
        $mcnFeeVnd = $hasMcnFee ? max(0, (int) $row['mcn_fee_vnd']) : 0;

        $hasQuantity = array_key_exists('quantity', $row) && is_numeric($row['quantity']) && (int) $row['quantity'] > 0;
        $quantity = $hasQuantity ? (int) $row['quantity'] : 1;

        $hasOrderAmount = array_key_exists('order_amount_vnd', $row)
            && $row['order_amount_vnd'] !== null
            && is_numeric($row['order_amount_vnd']);
        $orderAmountVnd = $hasOrderAmount ? max(0, (int) round((float) $row['order_amount_vnd'])) : 0;

        $rawBuyerType = $row['buyer_type'] ?? null;
        $buyerType = is_string($rawBuyerType) && trim($rawBuyerType) !== ''
            ? mb_substr(trim($rawBuyerType), 0, 32)
            : null;

        $rawInvalidReason = $row['invalid_reason'] ?? null;
        $invalidReason = is_string($rawInvalidReason) && trim($rawInvalidReason) !== ''
            ? mb_substr(trim($rawInvalidReason), 0, 255)
            : null;

        $rawSyncSource = $row['sync_source'] ?? null;
        $syncSource = is_string($rawSyncSource) && trim($rawSyncSource) !== ''
            ? mb_substr(trim($rawSyncSource), 0, 32)
            : null;

        return [
            'shopee_item_status' => $itemStatus,
            'fraud_status' => $fraudStatus,
            'gross_commission_vnd' => $grossVnd,
            'mcn_fee_vnd' => $mcnFeeVnd,
            'has_mcn_fee' => $hasMcnFee,
            'quantity' => $quantity,
            'has_quantity' => $hasQuantity,
            'order_amount_vnd' => $orderAmountVnd,
            'has_order_amount' => $hasOrderAmount,
            'buyer_type' => $buyerType,
            'invalid_reason' => $invalidReason,
            'sync_source' => $syncSource,
            'clicked_at' => $this->parseDateValue($row['clicked_at'] ?? null),
            'ordered_at' => $this->parseDateValue($row['ordered_at'] ?? null),
            'completed_at' => $this->parseDateValue($row['completed_at'] ?? null),
        ];
    }
}

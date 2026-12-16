<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\User;
use App\Support\VietnamBanks;
use Carbon\Carbon;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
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
        'sub1' => ['sub_id1', 'sub id1', 'sub id 1', 'sub1', 'sub 1', 'ma phu 1'],
        'sub2' => ['sub_id2', 'sub id2', 'sub id 2', 'sub2', 'sub 2', 'ma phu 2'],
        'sub3' => ['sub_id3', 'sub id3', 'sub id 3', 'sub3', 'sub 3', 'ma phu 3'],
        'sub4' => ['sub_id4', 'sub id4', 'sub id 4', 'sub4', 'sub 4', 'ma phu 4'],
        'sub5' => ['sub_id5', 'sub id5', 'sub id 5', 'sub5', 'sub 5', 'ma phu 5'],
        'sub_id' => ['sub_id', 'sub id', 'ma phu'],
        'ordered_at' => [
            'purchase time', 'order time', 'conversion time', 'created time', 'ordered_at',
            'thoi gian dat hang', 'ngay dat hang', 'thoi gian mua hang', 'thoi gian chuyen doi', 'ngay tao don',
        ],
    ];

    public function __construct(
        private readonly WalletService $walletService,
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

        /** @var array<string, array{cashback_amount_vnd: int, unlocked_amount_vnd: int, cashback_rate_percent: int, shopee_status: string, payout_status: string, net_commission_vnd: int, user_id: ?int}> $stateCache */
        $stateCache = [];

        foreach ($parsed['rows'] as $row) {
            if ($row['order_id'] === '') {
                $skippedRows++;
                if (count($errors) < 50) {
                    $errors[] = ['row' => $row['line_number'], 'reason' => 'Thiếu Mã đơn hàng (order_id).'];
                }

                continue;
            }

            $key = $row['unique_item_key'];
            $existing = null;

            if (isset($stateCache[$key])) {
                $existing = $stateCache[$key];
            } else {
                $dbOrder = CashbackOrder::query()->where('unique_item_key', $key)->first();
                if ($dbOrder !== null) {
                    $existing = [
                        'cashback_amount_vnd' => (int) $dbOrder->cashback_amount_vnd,
                        'unlocked_amount_vnd' => (int) $dbOrder->unlocked_amount_vnd,
                        'cashback_rate_percent' => (int) $dbOrder->cashback_rate_percent,
                        'shopee_status' => (string) $dbOrder->shopee_status,
                        'payout_status' => (string) $dbOrder->payout_status,
                        'net_commission_vnd' => (int) $dbOrder->net_commission_vnd,
                        'user_id' => $dbOrder->user_id,
                    ];
                }
            }

            $attribution = $this->resolveAttribution($row, $existing['user_id'] ?? null);
            $user = $existing !== null && $existing['user_id'] === null ? null : $attribution['user'];
            $convertedLink = $attribution['converted_link'];

            $rate = $existing !== null
                ? $existing['cashback_rate_percent']
                : $this->resolveInitialRate($user, $convertedLink, $settings);

            $canonicalStatus = $this->normalizeStatus($row['shopee_status'], $row['item_status']);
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

                $stateCache[$key] = [
                    'cashback_amount_vnd' => $targetCashback,
                    'unlocked_amount_vnd' => $nextUnlocked,
                    'cashback_rate_percent' => $rate,
                    'shopee_status' => $row['shopee_status'],
                    'payout_status' => $nextPayoutStatus,
                    'net_commission_vnd' => $row['net_commission_vnd'],
                    'user_id' => $user?->id,
                ];
            } else {
                $oldUnlocked = $existing['unlocked_amount_vnd'];
                $delta = $targetCashback - $oldCashback;

                if ($oldUnlocked > 0 && $targetCashback < $oldUnlocked) {
                    $updatedRows++;
                    $clawbackRows++;
                    if ($canonicalStatus === 'cancelled') {
                        $cancelledRows++;
                    }
                    $action = 'clawback';
                    $stateCache[$key] = [
                        ...$existing,
                        'cashback_amount_vnd' => $targetCashback,
                        'unlocked_amount_vnd' => $targetCashback,
                        'shopee_status' => $row['shopee_status'],
                        'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
                        'net_commission_vnd' => $row['net_commission_vnd'],
                    ];
                } else {
                    $targetPayoutStatus = $this->determineNonClawbackPayoutStatus(
                        $existing['payout_status'],
                        $oldUnlocked,
                        $canonicalStatus,
                        $targetCashback,
                        $user !== null,
                        (bool) $settings->auto_unlock_completed
                    );

                    $unchanged = $delta === 0
                        && $existing['payout_status'] === $targetPayoutStatus
                        && $existing['shopee_status'] === $row['shopee_status']
                        && $existing['net_commission_vnd'] === $row['net_commission_vnd'];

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

                        $stateCache[$key] = [
                            ...$existing,
                            'cashback_amount_vnd' => $targetCashback,
                            'unlocked_amount_vnd' => $nextUnlocked,
                            'shopee_status' => $row['shopee_status'],
                            'payout_status' => $targetPayoutStatus,
                            'net_commission_vnd' => $row['net_commission_vnd'],
                        ];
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
                    'canonical_status' => $canonicalStatus,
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
        $parsed = $this->parseReportFile($filePath, $originalFilename);

        return $this->commitParsed($parsed, $admin);
    }

    /**
     * Commits already-normalized report rows (from CSV/XLSX or AddLiveTag Conversion API)
     * into the database with double-entry ledger, snapshot rate locking, clawback, and Telegram notifications.
     *
     * @param  array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>}  $parsed
     */
    public function commitParsed(array $parsed, ?User $admin = null): ImportBatch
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

        foreach ($parsed['rows'] as $row) {
            if ($row['order_id'] === '') {
                $skippedRows++;
                if (count($errors) < 50) {
                    $errors[] = ['row' => $row['line_number'], 'reason' => 'Thiếu Mã đơn hàng (order_id).'];
                }

                continue;
            }

            /** @var array{outcome: string, cancelled: bool, clawback: bool, delta_vnd: int, notify: ?array{chat_id: int|string, message: string}, auto_unlock_order_id: ?int} $rowResult */
            $rowResult = null;
            for ($rowAttempt = 0; $rowAttempt < 2; $rowAttempt++) {
                try {
                    $rowResult = DB::transaction(function () use ($row, $batch, $settings, $admin): array {
                        // Acquire parent User row lock(s) before CashbackOrder to keep a consistent lock hierarchy.
                        $this->preLockCandidateUser($row);

                        $existing = CashbackOrder::query()
                            ->where('unique_item_key', $row['unique_item_key'])
                            ->lockForUpdate()
                            ->first();

                        if ($existing === null && $row['order_id'] !== '' && $row['item_id'] !== '') {
                            // Cross-source dedupe: CSV keys carry model_id, AddLiveTag API keys use "nomodel".
                            // Same order+item from the other source must update, never double-credit —
                            // but only when one side lacks a model; distinct models are real variants.
                            $matches = CashbackOrder::query()
                                ->where('order_id', $row['order_id'])
                                ->where('item_id', $row['item_id'])
                                ->lockForUpdate()
                                ->get();
                            if ($matches->count() === 1) {
                                $match = $matches->first();
                                $matchModel = trim((string) ($match->model_id ?? ''));
                                $rowModel = trim((string) ($row['model_id'] ?? ''));
                                if ($matchModel === '' || $rowModel === '' || $matchModel === $rowModel) {
                                    $existing = $match;
                                }
                            }
                        }

                        $attribution = $this->resolveAttribution($row, $existing?->user_id, true);
                        $user = $attribution['user'];
                        $convertedLink = $attribution['converted_link'];
                        $canonicalStatus = $this->normalizeStatus($row['shopee_status'], $row['item_status']);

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
                                'order_id' => $row['order_id'],
                                'item_id' => $row['item_id'] !== '' ? $row['item_id'] : null,
                                'model_id' => $row['model_id'] !== '' ? $row['model_id'] : null,
                                'item_name' => $row['item_name'] !== '' ? mb_substr($row['item_name'], 0, 500) : null,
                                'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
                                'payout_status' => $initialPayoutStatus,
                                'order_amount_vnd' => $row['order_amount_vnd'],
                                'net_commission_vnd' => $row['net_commission_vnd'],
                                'cashback_rate_percent' => $rate,
                                'cashback_amount_vnd' => $targetCashback,
                                'unlocked_amount_vnd' => 0,
                                'has_clawback' => false,
                                'sub1' => $row['sub1'],
                                'sub2' => $row['sub2'],
                                'sub3' => $row['sub3'],
                                'sub4' => $row['sub4'],
                                'sub5' => $row['sub5'],
                                'ordered_at' => $row['ordered_at'],
                                'raw_row_json' => $row['raw_row'],
                            ]);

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
                            if (! $shouldAutoUnlock && $user !== null && $targetCashback > 0 && MemberNotificationOutbox::configured()) {
                                app(MemberNotificationOutbox::class)->emit($user, 'order', (string) $order->id, ['code' => $order->order_id, 'amount' => $targetCashback]);
                            } elseif (! $shouldAutoUnlock && $user !== null && $user->telegram_id && $targetCashback > 0 && TelegramRuntime::enabled('order_notifications_enabled') && app(MemberNotificationOutbox::class)->preferences($user)['orders']) {
                                $amtFmt = number_format($targetCashback, 0, ',', '.');
                                $orderIdEsc = htmlspecialchars($order->order_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                                $itemEsc = htmlspecialchars($order->item_name ?: 'Sản phẩm Shopee', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                                $notify = [
                                    'chat_id' => $user->telegram_id,
                                    'message' => "🛍 <b>Đơn Shopee mới đã được ghi nhận!</b>\n\n"
                                        ."• Mã đơn: <code>{$orderIdEsc}</code>\n"
                                        ."• Sản phẩm: {$itemEsc}\n"
                                        ."• Hoàn tiền dự kiến: <b>+{$amtFmt}đ</b> (Chờ duyệt)\n\n"
                                        .'Gõ /don hoặc /vi để theo dõi chi tiết.',
                                ];
                            }

                            return [
                                'outcome' => 'insert',
                                'cancelled' => $canonicalStatus === 'cancelled',
                                'clawback' => false,
                                'delta_vnd' => $targetCashback,
                                'notify' => $notify,
                                'auto_unlock_order_id' => $shouldAutoUnlock ? $order->id : null,
                            ];
                        }

                        // CASE 2: Re-import existing order item (snapshot rate is permanently locked!)
                        $lockedRate = (int) $existing->cashback_rate_percent;
                        $orderUser = $existing->user_id !== null ? $user : null;
                        $needsReview = $orderUser === null && ($existing->attribution_review || $attribution['review'] || $user !== null);
                        $targetCashback = ($orderUser !== null && $canonicalStatus !== 'cancelled')
                            ? $this->calculateCashbackVnd($row['net_commission_float'], $lockedRate)
                            : 0;

                        $oldCashback = (int) $existing->cashback_amount_vnd;
                        $oldUnlocked = (int) $existing->unlocked_amount_vnd;
                        $oldPendingPortion = max(0, $oldCashback - $oldUnlocked);
                        $delta = $targetCashback - $oldCashback;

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
                                'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
                                'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
                                'order_amount_vnd' => $row['order_amount_vnd'],
                                'net_commission_vnd' => $row['net_commission_vnd'],
                                'cashback_amount_vnd' => $targetCashback,
                                'unlocked_amount_vnd' => $targetCashback,
                                'has_clawback' => true,
                                'raw_row_json' => $row['raw_row'],
                            ])->save();

                            $notify = null;

                            return [
                                'outcome' => 'update',
                                'cancelled' => $canonicalStatus === 'cancelled',
                                'clawback' => true,
                                'delta_vnd' => $delta,
                                'notify' => $notify,
                                'auto_unlock_order_id' => null,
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

                        $unchanged = $delta === 0
                            && $existing->payout_status === $nextPayoutStatus
                            && $existing->shopee_status === $row['shopee_status']
                            && (int) $existing->net_commission_vnd === $row['net_commission_vnd']
                            && ! $shouldAutoUnlock
                            && (bool) $existing->attribution_review === $needsReview;

                        if ($unchanged) {
                            return [
                                'outcome' => 'skip',
                                'cancelled' => false,
                                'clawback' => false,
                                'delta_vnd' => 0,
                                'notify' => null,
                                'auto_unlock_order_id' => null,
                            ];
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

                        $wasAlreadyCancelled = $existing->payout_status === CashbackOrder::PAYOUT_CANCELLED;

                        $existing->fill([
                            'import_batch_id' => $batch->id,
                            'user_id' => $orderUser?->id,
                            'attribution_review' => $needsReview,
                            'shopee_status' => mb_substr($row['shopee_status'], 0, 64),
                            'payout_status' => $nextPayoutStatus,
                            'order_amount_vnd' => $row['order_amount_vnd'],
                            'net_commission_vnd' => $row['net_commission_vnd'],
                            'cashback_amount_vnd' => $targetCashback,
                            'raw_row_json' => $row['raw_row'],
                        ])->save();

                        return [
                            'outcome' => 'update',
                            'cancelled' => $canonicalStatus === 'cancelled' && ! $wasAlreadyCancelled,
                            'clawback' => false,
                            'delta_vnd' => $delta,
                            'notify' => null,
                            'auto_unlock_order_id' => $shouldAutoUnlock ? $existing->id : null,
                        ];
                    }, 3);
                    break;
                } catch (UniqueConstraintViolationException $exception) {
                    if ($rowAttempt === 1 || ! CashbackOrder::query()->where('unique_item_key', $row['unique_item_key'])->exists()) {
                        throw $exception;
                    }
                }
            }

            match ($rowResult['outcome']) {
                'insert' => $insertedRows++,
                'update' => $updatedRows++,
                default => $skippedRows++,
            };

            if ($rowResult['cancelled']) {
                $cancelledRows++;
            }
            if ($rowResult['clawback']) {
                $clawbackRows++;
            }
            $totalDeltaVnd += $rowResult['delta_vnd'];

            if ($rowResult['auto_unlock_order_id'] !== null) {
                $orderToUnlock = CashbackOrder::query()->find($rowResult['auto_unlock_order_id']);
                if ($orderToUnlock !== null) {
                    $this->walletService->unlockOrder($orderToUnlock, $admin, notifyTelegram: true);
                }
            }

            if ($rowResult['notify'] !== null) {
                SendTelegramMessageJob::dispatch(
                    $rowResult['notify']['chat_id'],
                    $rowResult['notify']['message'],
                );
            }
        }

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

        AppSetting::current()->update([
            'last_reconciled_at' => now(),
        ]);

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
     * Normalizes Shopee VN & EN statuses into canonical: 'pending' | 'completed' | 'cancelled'.
     */
    public function normalizeStatus(string $orderStatus, ?string $itemStatus = null): string
    {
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

        $cancelledKeywords = [
            'cancel', 'da huy', 'huy', 'invalid', 'khong hop le',
            'reject', 'tu choi', 'return', 'tra hang', 'refund',
            'hoan tien', 'failed', 'that bai', 'void',
        ];
        foreach ($cancelledKeywords as $kw) {
            if ($norm === $kw || str_contains($norm, $kw)) {
                return 'cancelled';
            }
        }

        $completedKeywords = [
            'complet', 'hoan thanh', 'da hoan thanh', 'validat',
            'verif', 'da xac nhan', 'hop le', 'approved', 'paid', 'da thanh toan',
        ];
        foreach ($completedKeywords as $kw) {
            if ($norm === $kw || str_contains($norm, $kw)) {
                return 'completed';
            }
        }

        return 'pending';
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
    private function resolveAttribution(array $row, ?int $existingUserId = null, bool $lock = false): array
    {
        if ($existingUserId !== null) {
            $owner = User::query()->find($existingUserId);

            return ['user' => $owner ? CanonicalAccount::resolve($owner, $lock) : null, 'converted_link' => null, 'review' => false];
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

        $user = CanonicalAccount::resolve($user, $lock);
        if ($sub4 === '') {
            // General campaign links have only the opaque member code.
            return ['user' => $user, 'converted_link' => null, 'review' => false];
        }

        $link = preg_match('/^l[a-f0-9]{32}$/D', $sub4)
            ? ($lock ? ConvertedLink::query()->lockForUpdate() : ConvertedLink::query())->where('attribution_code', $sub4)->first()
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
            $member = User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($member);
            $locked = CashbackOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->attribution_review || $locked->user_id !== null || $locked->cashback_amount_vnd !== 0 || $locked->unlocked_amount_vnd !== 0) {
                throw new DomainException('Đơn hàng không còn đủ điều kiện đối soát.');
            }
            $status = $this->normalizeStatus($locked->shopee_status);
            if ($status === 'cancelled' || $locked->payout_status === CashbackOrder::PAYOUT_CANCELLED) {
                throw new DomainException('Không ghi tiền hoàn cho đơn đã hủy.');
            }
            $rate = $member->effectiveCashbackRate();
            $amount = $this->calculateCashbackVnd($locked->net_commission_vnd, $rate);
            $locked->update([
                'user_id' => $member->id,
                'cashback_rate_percent' => $rate,
                'cashback_amount_vnd' => $amount,
                'payout_status' => $status === 'completed' ? CashbackOrder::PAYOUT_READY : CashbackOrder::PAYOUT_PENDING,
                'attribution_review' => false,
                'attribution_reviewed_by' => $admin->id,
                'attribution_reviewed_at' => now(),
                'attribution_review_note' => $reason,
            ]);
            if ($amount > 0) {
                $this->walletService->addPending($member, $amount, $locked, 'Đối soát attribution: '.$reason, $admin);
            }

            return $locked;
        }, 3);
    }

    /**
     * Pre-locks the expected owning user (and canonical target if merged) before acquiring CashbackOrder locks.
     *
     * @param  array<string, mixed>  $row
     */
    private function preLockCandidateUser(array $row): void
    {
        $existingUserId = CashbackOrder::query()
            ->where('unique_item_key', $row['unique_item_key'])
            ->value('user_id');

        if ($existingUserId === null && $row['order_id'] !== '' && $row['item_id'] !== '') {
            $matches = CashbackOrder::query()
                ->where('order_id', $row['order_id'])
                ->where('item_id', $row['item_id'])
                ->get(['user_id', 'model_id']);
            if ($matches->count() === 1) {
                $match = $matches->first();
                $matchModel = trim((string) ($match->model_id ?? ''));
                $rowModel = trim((string) ($row['model_id'] ?? ''));
                if ($matchModel === '' || $rowModel === '' || $matchModel === $rowModel) {
                    $existingUserId = $match->user_id;
                }
            }
        }

        $candidate = null;
        if ($existingUserId !== null) {
            $candidate = User::query()->find($existingUserId);
        } else {
            $sub1 = (string) ($row['sub1'] ?? '');
            if (preg_match('/^a[a-f0-9]{32}$/D', $sub1)) {
                $candidate = User::query()->where('attribution_code', $sub1)->first();
            }
        }

        if ($candidate !== null) {
            CanonicalAccount::resolve($candidate, true);
        }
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

        $rawRows = $this->isXlsxFile($filePath, $displayName)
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
            $shopeeStatus = trim((string) ($getCell('shopee_status') ?? 'Pending'));
            $itemStatus = $getCell('item_status') !== null ? trim((string) $getCell('item_status')) : null;

            $orderAmountFloat = $this->parseNumericAmount($getCell('order_amount_vnd'));
            $netCommissionFloat = $this->parseNumericAmount($getCell('net_commission_vnd'));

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

            $orderedAt = $this->parseDateValue($getCell('ordered_at'));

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
                'shopee_status' => $shopeeStatus !== '' ? $shopeeStatus : 'Pending',
                'item_status' => $itemStatus !== '' ? $itemStatus : null,
                'order_amount_vnd' => (int) round($orderAmountFloat),
                'net_commission_float' => $netCommissionFloat,
                'net_commission_vnd' => (int) floor($netCommissionFloat),
                'sub1' => $sub1,
                'sub2' => $sub2,
                'sub3' => $sub3,
                'sub4' => $sub4,
                'sub5' => $sub5,
                'ordered_at' => $orderedAt,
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
     * @return array{row_index: int, indexes: array<string, int>, labels: array<string, string>, raw_headers: array<int, string>}|null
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
}

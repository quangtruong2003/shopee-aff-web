<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\AdminNotificationService;
use App\Services\ShopeeBrowserConversionClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

class SyncAddLiveTagConversionsCommand extends Command
{
    protected $signature = 'addlivetag:sync-conversions
        {--days= : Số ngày gần nhất cần đồng bộ (bỏ qua nếu truyền --from; mặc định lấy từ Cài đặt hệ thống)}
        {--from= : Ngày bắt đầu YYYY-MM-DD (giờ VN)}
        {--to= : Ngày kết thúc YYYY-MM-DD (giờ VN)}
        {--status= : Lọc trạng thái (unpaid|pending|paid|completed|cancelled|invalid)}
        {--account-id= : Lọc theo account_id của AddLiveTag (khoảng lịch sử bị thu hẹp)}
        {--provider= : Nguồn đồng bộ (auto|lg_worker|addlivetag|shopee_open_api)}
        {--all : Đồng bộ toàn bộ lịch sử đơn hàng (tối đa 365 ngày)}
        {--deep : Dùng cửa sổ đối soát sâu (reconcile_days) từ Cài đặt hệ thống}
        {--scheduled : Chạy theo lịch tự động (tôn trọng công tắc bật/tắt và cấu hình API; lần đầu tự quét toàn bộ lịch sử)}
        {--dry-run : Chỉ xem trước đối soát, không ghi vào cơ sở dữ liệu}';

    /**
     * @var array<int, string>
     */
    protected $aliases = ['shopee:sync-orders'];

    protected $description = 'Đồng bộ đơn hàng affiliate Shopee từ LG Worker, AddLiveTag API hoặc Shopee Open API vào hệ thống hoàn tiền';

    public function handle(AddLiveTagConversionSyncService $syncService): int
    {
        $settings = AppSetting::current(fresh: true);
        $providerOpt = trim((string) ($this->option('provider') ?? ''));

        if ($this->option('scheduled') && ! $settings->shouldRunScheduledOrderSync()) {
            $this->info('Tự động đồng bộ đơn hàng Shopee đang tắt hoặc chưa cấu hình API. Bỏ qua lượt chạy.');

            return self::SUCCESS;
        }

        $allTime = (bool) $this->option('all')
            || ($this->option('scheduled') && ! $settings->hasCompletedInitialOrderSync());

        $rawDays = $this->option('days');
        if ($allTime && ($rawDays === null || trim((string) $rawDays) === '') && trim((string) ($this->option('from') ?? '')) === '') {
            $days = ShopeeBrowserConversionClient::FULL_HISTORY_DAYS;
        } elseif ($rawDays !== null && trim((string) $rawDays) !== '') {
            $days = max(1, min(365, (int) $rawDays));
        } elseif ($this->option('deep')) {
            $days = $settings->effectiveShopeeOrderSyncReconcileDays();
        } else {
            $days = $settings->effectiveShopeeOrderSyncLookbackDays();
        }

        $from = trim((string) ($this->option('from') ?: now('Asia/Ho_Chi_Minh')->subDays($days)->format('Y-m-d')));
        $to = trim((string) ($this->option('to') ?: now('Asia/Ho_Chi_Minh')->format('Y-m-d')));
        $status = trim((string) ($this->option('status') ?? ''));
        $accountId = trim((string) ($this->option('account-id') ?? ''));

        $filters = [
            'from' => $from,
            'to' => $to,
            ...($allTime ? ['all_time' => true] : []),
            ...($status !== '' ? ['status' => $status] : []),
            ...($accountId !== '' ? ['account_id' => $accountId] : []),
            ...($providerOpt !== '' ? ['provider' => $providerOpt] : []),
        ];

        if ($this->option('dry-run')) {
            $res = $syncService->dryRun($filters, $settings);
            if (! $res['ok'] || ! is_array($res['preview'])) {
                $this->error($res['error'] ?? 'Đồng bộ thử thất bại.');

                return self::FAILURE;
            }

            $p = $res['preview'];
            $this->info("Dry-run {$res['provider']} ({$from} → {$to}): Tổng {$p['total_rows']} dòng · Mới {$p['inserted_rows']} · Cập nhật {$p['updated_rows']} · Hủy {$p['cancelled_rows']} · Clawback {$p['clawback_rows']} · Delta ".number_format((int) $p['total_delta_vnd'], 0, ',', '.').'đ');

            return self::SUCCESS;
        }

        try {
            $res = $syncService->commit($filters, null, $settings);
        } catch (\Throwable $e) {
            report($e);
            $this->error('Đồng bộ đơn hàng thất bại: '.$e->getMessage());
            app(AdminNotificationService::class)->send(
                'Đồng bộ đơn hàng Shopee chưa thành công',
                'Tiến trình đồng bộ đơn hàng gặp lỗi ngoài dự kiến. Kiểm tra nhật ký hệ thống.',
                'warning',
                Route::has('filament.admin.pages.import-shopee-report') ? route('filament.admin.pages.import-shopee-report') : null,
                deduplicationKey: 'scheduled-failed:addlivetag:sync-conversions',
            );

            return self::FAILURE;
        }

        if (! $res['ok'] && ($res['error_code'] ?? null) === 'locked') {
            $this->info('Đang có tiến trình đồng bộ đơn hàng Shopee khác chạy song song. Bỏ qua lượt chạy này.');

            return self::SUCCESS;
        }

        if ($res['ok'] && ! empty($res['empty'])) {
            $this->info("Đồng bộ thành công ({$res['provider']}, {$from} → {$to}): Không có đơn hàng mới trong khoảng thời gian này.");

            return self::SUCCESS;
        }

        if (! $res['ok'] || $res['batch'] === null) {
            $errorCode = (string) ($res['error_code'] ?? 'api_error');
            $errorMsg = (string) ($res['error'] ?? 'Đồng bộ đơn hàng thất bại.');
            $this->error("[{$errorCode}] {$errorMsg}");

            $url = Route::has('filament.admin.pages.import-shopee-report')
                ? route('filament.admin.pages.import-shopee-report')
                : null;

            app(AdminNotificationService::class)->send(
                'Đồng bộ đơn hàng Shopee chưa thành công',
                "[{$res['provider']} · {$errorCode}] {$errorMsg}",
                'warning',
                $url,
                deduplicationKey: 'scheduled-failed:addlivetag:sync-conversions',
            );

            return self::FAILURE;
        }

        $batch = $res['batch'];
        $this->info("Đã đồng bộ Đợt #{$batch->id} ({$res['provider']}, {$from} → {$to}): Tổng {$batch->total_rows} · Mới {$batch->inserted_rows} · Cập nhật {$batch->updated_rows} · Hủy {$batch->cancelled_rows} · Clawback {$batch->clawback_rows} · Biến động ".number_format((int) $batch->total_delta_vnd, 0, ',', '.').'đ');

        return self::SUCCESS;
    }
}

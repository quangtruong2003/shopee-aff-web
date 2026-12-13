<?php

namespace App\Console\Commands;

use App\Services\AddLiveTagConversionSyncService;
use App\Services\AdminNotificationService;
use Illuminate\Console\Command;

class SyncAddLiveTagConversionsCommand extends Command
{
    protected $signature = 'addlivetag:sync-conversions
        {--days=7 : Số ngày gần nhất cần đồng bộ (bỏ qua nếu truyền --from)}
        {--from= : Ngày bắt đầu YYYY-MM-DD (giờ VN)}
        {--to= : Ngày kết thúc YYYY-MM-DD (giờ VN)}
        {--status= : Lọc trạng thái (pending|paid|completed|cancelled|unpaid)}
        {--dry-run : Chỉ xem trước đối soát, không ghi vào cơ sở dữ liệu}';

    protected $description = 'Đồng bộ đơn hàng affiliate Shopee từ AddLiveTag Conversion API vào hệ thống hoàn tiền';

    public function handle(AddLiveTagConversionSyncService $syncService): int
    {
        $days = max(1, min(90, (int) $this->option('days')));
        $from = trim((string) ($this->option('from') ?: now('Asia/Ho_Chi_Minh')->subDays($days)->format('Y-m-d')));
        $to = trim((string) ($this->option('to') ?: now('Asia/Ho_Chi_Minh')->format('Y-m-d')));
        $status = trim((string) ($this->option('status') ?? ''));

        $filters = [
            'from' => $from,
            'to' => $to,
            ...($status !== '' ? ['status' => $status] : []),
        ];

        if ($this->option('dry-run')) {
            $res = $syncService->dryRun($filters);
            if (! $res['ok'] || ! is_array($res['preview'])) {
                $this->error($res['error'] ?? 'Đồng bộ thử thất bại.');

                return self::FAILURE;
            }

            $p = $res['preview'];
            $this->info("Dry-run AddLiveTag ({$from} → {$to}): Tổng {$p['total_rows']} dòng · Mới {$p['inserted_rows']} · Cập nhật {$p['updated_rows']} · Hủy {$p['cancelled_rows']} · Clawback {$p['clawback_rows']} · Delta ".number_format((int) $p['total_delta_vnd'], 0, ',', '.').'đ');

            return self::SUCCESS;
        }

        $res = $syncService->commit($filters);
        if (! $res['ok'] || $res['batch'] === null) {
            $this->error($res['error'] ?? 'Đồng bộ đơn hàng thất bại.');
            app(AdminNotificationService::class)->send(
                'Đồng bộ đơn hàng Shopee chưa thành công',
                'Kiểm tra kết nối, cấu hình API và nhật ký đồng bộ.',
                'warning',
                deduplicationKey: 'shopee-conversion-sync',
            );

            return self::FAILURE;
        }

        $batch = $res['batch'];
        $this->info("Đã đồng bộ Đợt #{$batch->id} ({$from} → {$to}): Tổng {$batch->total_rows} · Mới {$batch->inserted_rows} · Cập nhật {$batch->updated_rows} · Hủy {$batch->cancelled_rows} · Clawback {$batch->clawback_rows} · Biến động ".number_format((int) $batch->total_delta_vnd, 0, ',', '.').'đ');

        return self::SUCCESS;
    }
}

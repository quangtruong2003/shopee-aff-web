<?php

namespace App\Console\Commands;

use App\Services\HistoricalOrderReconciliationService;
use Illuminate\Console\Command;

class ReconcileHistoricalOrdersCommand extends Command
{
    protected $signature = 'orders:reconcile-historical
        {--dry-run : Chỉ chạy kiểm tra không ghi tiền}
        {--max-days= : Giới hạn số ngày lịch sử cần quét (30-730)}
        {--batch-size= : Số dòng xử lý mỗi lô (10-500)}
        {--no-network : Chỉ xử lý dữ liệu gốc đã lưu, không gọi nguồn ngoài}';

    protected $description = 'Đối soát lịch sử đơn hàng, bổ sung hoa hồng Xtra và tự mở ví cho đơn đủ điều kiện';

    public function handle(HistoricalOrderReconciliationService $service): int
    {
        $maxDays = $this->option('max-days');
        $batchSize = $this->option('batch-size');

        $result = $service->run(
            dryRun: (bool) $this->option('dry-run'),
            maxDays: is_numeric($maxDays) ? (int) $maxDays : null,
            batchSize: is_numeric($batchSize) ? (int) $batchSize : null,
            includeNetwork: ! (bool) $this->option('no-network'),
        );

        if (! empty($result['skipped'])) {
            $this->info($result['skipped'] === 'locked'
                ? 'Đang có tiến trình đồng bộ/đối soát khác chạy; bỏ qua lượt này.'
                : 'Đối soát lịch sử đang tắt; bỏ qua.');

            return self::SUCCESS;
        }

        if (! ($result['ok'] ?? false)) {
            $this->error('[historical_reconcile] '.($result['error'] ?? 'Đối soát lịch sử thất bại.'));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Đối soát lịch sử %s: lô %d · kiểm tra %d · cập nhật %d · biến động %sđ · bỏ qua an toàn %d · ảnh bổ sung %d',
            $result['status'] ?? 'completed',
            (int) ($result['processed_batches'] ?? 0),
            (int) ($result['checked'] ?? 0),
            (int) ($result['updated'] ?? 0),
            number_format((int) ($result['delta_vnd'] ?? 0), 0, ',', '.'),
            (int) ($result['blocked'] ?? 0),
            (int) ($result['image_backfilled'] ?? 0),
        ));

        return self::SUCCESS;
    }
}

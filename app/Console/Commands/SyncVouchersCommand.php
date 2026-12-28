<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\VoucherSyncService;
use Illuminate\Console\Command;

class SyncVouchersCommand extends Command
{
    protected $signature = 'vouchers:sync';

    protected $description = 'Đồng bộ kho voucher Shopee từ các nguồn đã cấu hình';

    public function handle(VoucherSyncService $service): int
    {
        $results = $service->sync();
        if ($results === []) {
            $this->warn('Chưa cấu hình nguồn voucher.');

            return self::SUCCESS;
        }
        $failedSources = [];
        foreach ($results as $source => $result) {
            if ($result['ok']) {
                $this->info($source.': '.$result['count'].' voucher/ưu đãi.');
            } else {
                $reason = isset($result['reason']) ? ' ['.$result['reason'].']' : '';
                $this->error($source.$reason.': '.$result['error']);
                $failedSources[] = $source.$reason;
            }
        }

        if ($failedSources !== []) {
            app(AdminNotificationService::class)->send(
                'Đồng bộ voucher chưa thành công',
                'Không thể cập nhật nguồn: '.implode(', ', $failedSources).'. Kiểm tra cấu hình và nhật ký đồng bộ.',
                'warning',
                deduplicationKey: 'scheduled-failed:vouchers:sync',
            );
        }

        return $failedSources !== [] ? self::FAILURE : self::SUCCESS;
    }
}

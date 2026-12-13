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
        $failed = false;
        foreach ($results as $source => $result) {
            if ($result['ok']) {
                $this->info($source.': '.$result['count'].' voucher/ưu đãi.');
            } else {
                $this->error($source.': '.$result['error']);
                $failed = true;
            }
        }

        if ($failed) {
            app(AdminNotificationService::class)->send(
                'Đồng bộ voucher chưa thành công',
                'Có nguồn voucher không thể cập nhật. Kiểm tra cấu hình và nhật ký đồng bộ.',
                'warning',
                deduplicationKey: 'voucher-sync',
            );
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

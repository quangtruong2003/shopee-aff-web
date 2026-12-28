<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\VipService;
use Illuminate\Console\Command;
use Throwable;

class ExpireStaleVipSubscriptionsCommand extends Command
{
    protected $signature = 'vip:expire-stale';

    protected $description = 'Chuyển trạng thái hết hạn cho gói VIP quá hạn và đơn VietQR chờ thanh toán quá 24 giờ';

    public function handle(VipService $vipService): int
    {
        try {
            $expired = $vipService->expireStaleSubscriptions();
        } catch (Throwable $e) {
            report($e);
            $this->error('Chuyển hết hạn VIP thất bại: '.$e->getMessage());
            app(AdminNotificationService::class)->send(
                'Hết hạn gói VIP thất bại',
                'Tác vụ vip:expire-stale gặp lỗi. Kiểm tra nhật ký hệ thống.',
                'warning',
                deduplicationKey: 'scheduled-failed:vip:expire-stale',
            );

            return self::FAILURE;
        }

        $this->info("Đã chuyển hết hạn {$expired} bản ghi VIP quá hạn.");

        return self::SUCCESS;
    }
}

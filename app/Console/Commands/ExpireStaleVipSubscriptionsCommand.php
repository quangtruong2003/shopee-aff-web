<?php

namespace App\Console\Commands;

use App\Services\VipService;
use Illuminate\Console\Command;

class ExpireStaleVipSubscriptionsCommand extends Command
{
    protected $signature = 'vip:expire-stale';

    protected $description = 'Chuyển trạng thái hết hạn cho gói VIP quá hạn và đơn VietQR chờ thanh toán quá 24 giờ';

    public function handle(VipService $vipService): int
    {
        $expired = $vipService->expireStaleSubscriptions();
        $this->info("Đã chuyển hết hạn {$expired} bản ghi VIP quá hạn.");

        return self::SUCCESS;
    }
}

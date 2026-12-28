<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\PromoFlashService;
use Illuminate\Console\Command;
use Throwable;

class ExpireBoostTicketsCommand extends Command
{
    protected $signature = 'boost:expire-tickets';

    protected $description = 'Hết hạn vé tăng hoàn tiền quá hạn và hoàn ngân sách khuyến mãi chưa sử dụng';

    public function handle(PromoFlashService $promoFlashService): int
    {
        try {
            $result = $promoFlashService->expireAndRefundBoostTickets();
        } catch (Throwable $e) {
            report($e);
            $this->error('Hết hạn/hoàn ngân sách vé boost thất bại: '.$e->getMessage());
            app(AdminNotificationService::class)->send(
                'Hết hạn vé boost thất bại',
                'Tác vụ boost:expire-tickets gặp lỗi. Kiểm tra nhật ký hệ thống.',
                'warning',
                deduplicationKey: 'scheduled-failed:boost:expire-tickets',
            );

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Đã hết hạn %d vé, hoàn ngân sách %d vé (%sđ).',
            (int) $result['expired'],
            (int) $result['refunded_tickets'],
            number_format((int) $result['refunded_vnd'], 0, ',', '.'),
        ));

        return self::SUCCESS;
    }
}

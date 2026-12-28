<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\ReferralService;
use Illuminate\Console\Command;
use Throwable;

class ReleaseMaturedReferralCommissionsCommand extends Command
{
    protected $signature = 'referrals:release-matured';

    protected $description = 'Mở khóa các khoản hoa hồng giới thiệu đã hết thời gian tạm giữ sang ví khả dụng';

    public function handle(ReferralService $referralService): int
    {
        try {
            $released = $referralService->releaseMaturedCommissions();
        } catch (Throwable $e) {
            report($e);
            $this->error('Mở khóa hoa hồng giới thiệu thất bại: '.$e->getMessage());
            app(AdminNotificationService::class)->send(
                'Mở khóa hoa hồng giới thiệu thất bại',
                'Tác vụ referrals:release-matured gặp lỗi. Kiểm tra nhật ký hệ thống.',
                'warning',
                deduplicationKey: 'scheduled-failed:referrals:release-matured',
            );

            return self::FAILURE;
        }

        $this->info("Đã mở khóa {$released} khoản hoa hồng giới thiệu sang ví khả dụng.");

        return self::SUCCESS;
    }
}

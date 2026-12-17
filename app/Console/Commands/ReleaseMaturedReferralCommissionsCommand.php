<?php

namespace App\Console\Commands;

use App\Services\ReferralService;
use Illuminate\Console\Command;

class ReleaseMaturedReferralCommissionsCommand extends Command
{
    protected $signature = 'referrals:release-matured';

    protected $description = 'Mở khóa các khoản hoa hồng giới thiệu đã hết thời gian tạm giữ sang ví khả dụng';

    public function handle(ReferralService $referralService): int
    {
        $released = $referralService->releaseMaturedCommissions();
        $this->info("Đã mở khóa {$released} khoản hoa hồng giới thiệu sang ví khả dụng.");

        return self::SUCCESS;
    }
}

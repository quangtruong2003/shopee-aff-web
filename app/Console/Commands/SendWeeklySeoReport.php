<?php

namespace App\Console\Commands;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\GoogleSeoReporting;
use App\Services\SeoHealthMonitor;
use App\Services\SeoManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendWeeklySeoReport extends Command
{
    protected $signature = 'seo:weekly-report {--send : Queue delivery to linked admin Telegram accounts}';

    protected $description = 'Preview or queue a weekly SEO status digest for administrators';

    public function handle(SeoManager $seo, SeoHealthMonitor $monitor, GoogleSeoReporting $google): int
    {
        $health = $monitor->report();
        $gsc = $google->report('gsc');
        $ga4 = $google->report('ga4');
        $groups = $seo->sitemapGroups();
        $urls = array_sum(array_map('count', $groups));
        $message = "<b>Báo cáo SEO tuần</b>\n"
            ."URL trong sitemap: {$urls} (không phải số URL đã index)\n"
            .'Kiểm toán: '.($health ? $health['issues'].' URL có phát hiện / '.count($health['checks']).' URL kiểm tra; '.e($health['checked_at']) : 'chưa có kết quả')."\n"
            .'GSC: '.($gsc['data'] ? $gsc['data']['totals']['clicks'].' click, '.$gsc['data']['totals']['impressions'].' impression ('.e($gsc['data']['from']).' – '.e($gsc['data']['to']).')' : 'chưa đồng bộ')."\n"
            .'GA4 organic: '.(isset($ga4['data']['sessions']) ? $ga4['data']['sessions'].' phiên ('.e($ga4['data']['from']).' – '.e($ga4['data']['to']).')' : 'chưa có dữ liệu')."\n"
            .'GSC/GA4 lỗi đồng bộ: '.(($gsc['status'] === 'error' || $ga4['status'] === 'error') ? 'có' : 'không ghi nhận')."\n"
            .'Xem SEO Center trong Admin.';

        $this->line(strip_tags($message));
        if (! $this->option('send')) {
            return self::SUCCESS;
        }
        if (AppSetting::current()->effectiveTelegramBotToken() === '') {
            $this->warn('Chưa cấu hình Telegram bot.');

            return self::SUCCESS;
        }
        $week = now('Asia/Ho_Chi_Minh')->format('o-W');
        User::query()->where('is_admin', true)->whereNotNull('telegram_id')
            ->select(['id', 'telegram_id'])->chunkById(100, function ($admins) use ($week, $message): void {
                foreach ($admins as $admin) {
                    $key = 'seo.weekly-report.'.$week.'.'.$admin->id;
                    if (Cache::add($key, true, now()->addDays(14))) {
                        SendTelegramMessageJob::dispatch($admin->telegram_id, $message);
                    }
                }
            });

        return self::SUCCESS;
    }
}

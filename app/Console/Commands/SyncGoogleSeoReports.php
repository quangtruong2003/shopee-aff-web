<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\GoogleSeoReporting;
use Illuminate\Console\Command;

class SyncGoogleSeoReports extends Command
{
    protected $signature = 'seo:sync-google-reports';

    protected $description = 'Fetch read-only Search Console and GA4 aggregate SEO reports';

    public function handle(GoogleSeoReporting $reporting): int
    {
        $failed = false;
        $failedSources = [];
        foreach (['gsc', 'ga4'] as $source) {
            if (! $reporting->configured($source)) {
                $this->warn(strtoupper($source).': chưa cấu hình quyền đọc báo cáo.');

                continue;
            }
            if (! $reporting->sync($source)) {
                $this->error(strtoupper($source).': đồng bộ không thành công.');
                $failed = true;
                $failedSources[] = strtoupper($source);
            } else {
                $this->info(strtoupper($source).': đã đồng bộ báo cáo.');
            }
        }

        if ($failed) {
            app(AdminNotificationService::class)->send(
                'Đồng bộ báo cáo Google thất bại',
                'Không đồng bộ được nguồn: '.implode(', ', $failedSources).'. Kiểm tra quyền đọc Search Console/GA4.',
                'warning',
                deduplicationKey: 'scheduled-failed:seo:sync-google-reports',
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

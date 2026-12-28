<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\SeoHealthMonitor;
use Illuminate\Console\Command;

class AuditSeoHealth extends Command
{
    protected $signature = 'seo:audit-health';

    protected $description = 'Audit public sitemap and a bounded sample of canonical pages';

    public function handle(SeoHealthMonitor $monitor): int
    {
        $report = $monitor->audit();
        $this->table(['URL', 'HTTP', 'ms', 'Issues'], array_map(fn (array $row): array => [$row['url'], $row['status'] ?? '—', $row['ms'], implode(', ', $row['issues'])], $report['checks']));
        $this->info(count($report['checks']).' URL checked; '.$report['issues'].' with findings.');

        if ($report['issues'] > 0) {
            app(AdminNotificationService::class)->send(
                'Kiểm toán SEO có phát hiện cần xử lý',
                count($report['checks']).' URL đã kiểm tra, '.$report['issues'].' URL có phát hiện. Xem chi tiết trong SEO Center.',
                'warning',
                deduplicationKey: 'scheduled-failed:seo:audit-health',
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

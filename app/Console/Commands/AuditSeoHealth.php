<?php

namespace App\Console\Commands;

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

        return $report['issues'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

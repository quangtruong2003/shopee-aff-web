<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CachePruneExpiredCommand extends Command
{
    protected $signature = 'cache:prune-expired
        {--chunk=5000 : Maximum expired rows deleted per batch}
        {--max-chunks=20 : Maximum batches per invocation}';

    protected $description = 'Safely prune expired rows from the database cache store in bounded chunks without clearing live keys';

    public function handle(): int
    {
        $storeName = (string) config('cache.default', 'database');
        $storeConfig = config('cache.stores.'.$storeName);

        if (! is_array($storeConfig) || ($storeConfig['driver'] ?? null) !== 'database') {
            $this->info("Cache store '{$storeName}' is not database-backed; skipping expired-row prune.");

            return self::SUCCESS;
        }

        $connectionName = $storeConfig['connection'] ?? config('database.default');
        $table = (string) ($storeConfig['table'] ?? 'cache');

        if (! Schema::connection($connectionName)->hasTable($table)) {
            $this->warn("Cache table '{$table}' does not exist; skipping.");

            return self::SUCCESS;
        }

        $chunk = max(100, min(50000, (int) $this->option('chunk')));
        $maxChunks = max(1, min(200, (int) $this->option('max-chunks')));
        $now = time();
        $totalDeleted = 0;

        for ($i = 0; $i < $maxChunks; $i++) {
            $deleted = DB::connection($connectionName)
                ->table($table)
                ->where('expiration', '<=', $now)
                ->limit($chunk)
                ->delete();

            $totalDeleted += $deleted;
            if ($deleted < $chunk) {
                break;
            }
        }

        $this->info("Pruned {$totalDeleted} expired cache rows from '{$table}'.");

        return self::SUCCESS;
    }
}

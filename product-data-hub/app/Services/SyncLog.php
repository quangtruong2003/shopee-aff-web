<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SyncLog
{
    public static function record(string $source, int $started, string $status, int $updated = 0, ?string $error = null): void
    {
        DB::table('sync_logs')->insert([
            'source' => $source,
            'status' => $status,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'records_updated' => $updated,
            'error' => $error,
            'created_at' => now(),
        ]);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('affiliate_accounts') && Schema::hasColumn('affiliate_accounts', 'default_sub3')) {
            DB::table('affiliate_accounts')
                ->whereRaw('LOWER(default_sub3) = ?', ['web'])
                ->update(['default_sub3' => null]);
        }

        if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'extra_settings')) {
            $row = DB::table('app_settings')->where('id', 1)->first(['extra_settings']);
            $decoded = $row !== null && is_string($row->extra_settings) && trim($row->extra_settings) !== ''
                ? json_decode($row->extra_settings, true)
                : [];
            $extra = is_array($decoded) ? $decoded : [];

            if (isset($extra['default_sub3_source']) && strtolower(trim((string) $extra['default_sub3_source'])) === 'web') {
                $extra['default_sub3_source'] = null;
                DB::table('app_settings')
                    ->where('id', 1)
                    ->update(['extra_settings' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
        }

        try {
            Cache::forget('app_settings.current.v5');
        } catch (Throwable) {
            // Cache backend may be unavailable during offline migration runs.
        }
    }

    public function down(): void
    {
        // Intentional no-op: 'web' is retired as a sub3 tracking channel.
    }
};

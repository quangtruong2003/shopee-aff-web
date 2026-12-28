<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vip_subscriptions')) {
            return;
        }

        if (! Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot')) {
            Schema::table('vip_subscriptions', function (Blueprint $table): void {
                $table->unsignedSmallInteger('duration_days_snapshot')->nullable()->after('monthly_boost_cap_vnd_snapshot');
            });
        }

        DB::table('vip_subscriptions')
            ->whereNull('duration_days_snapshot')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $planIds = $rows->pluck('vip_plan_id')->filter()->unique()->all();
                $durations = DB::table('vip_plans')->whereIn('id', $planIds)->pluck('duration_days', 'id');
                foreach ($rows as $row) {
                    $duration = (int) ($durations[$row->vip_plan_id] ?? 0);
                    if ($duration > 0) {
                        DB::table('vip_subscriptions')->where('id', $row->id)->update(['duration_days_snapshot' => $duration]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('vip_subscriptions') && Schema::hasColumn('vip_subscriptions', 'duration_days_snapshot')) {
            Schema::table('vip_subscriptions', function (Blueprint $table): void {
                $table->dropColumn('duration_days_snapshot');
            });
        }
    }
};

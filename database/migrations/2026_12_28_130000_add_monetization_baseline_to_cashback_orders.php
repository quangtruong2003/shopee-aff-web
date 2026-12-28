<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashback_orders')) {
            return;
        }

        Schema::table('cashback_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('cashback_orders', 'monetization_net_baseline_vnd')) {
                $table->bigInteger('monetization_net_baseline_vnd')->nullable();
            }
            if (! Schema::hasColumn('cashback_orders', 'monetization_processed_at')) {
                $table->timestamp('monetization_processed_at')->nullable();
            }
            if (! Schema::hasColumn('cashback_orders', 'boost_breakdown_json')) {
                $table->json('boost_breakdown_json')->nullable();
            }
        });

        // Existing unlocked orders already went through monetization evaluation (including boost = 0
        // because a monthly cap was exhausted). Mark them processed so a later month rollover never
        // retroactively pays a boost that was never owed at unlock time.
        DB::table('cashback_orders')
            ->where('payout_status', 'unlocked')
            ->whereNull('monetization_processed_at')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                DB::table('cashback_orders')
                    ->whereIn('id', $rows->pluck('id')->all())
                    ->update([
                        'monetization_net_baseline_vnd' => DB::raw('net_commission_vnd'),
                        'monetization_processed_at' => DB::raw('COALESCE(unlocked_at, updated_at, created_at, CURRENT_TIMESTAMP)'),
                    ]);
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cashback_orders')) {
            return;
        }

        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'monetization_net_baseline_vnd',
                'monetization_processed_at',
                'boost_breakdown_json',
            ]);
        });
    }
};

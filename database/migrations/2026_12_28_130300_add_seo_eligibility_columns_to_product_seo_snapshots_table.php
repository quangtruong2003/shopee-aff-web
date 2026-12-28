<?php

use App\Models\ProductSeoSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_seo_snapshots', 'seo_eligible')
            || ! Schema::hasColumn('product_seo_snapshots', 'seo_quality_score')) {
            Schema::table('product_seo_snapshots', function (Blueprint $table): void {
                if (! Schema::hasColumn('product_seo_snapshots', 'seo_eligible')) {
                    $table->boolean('seo_eligible')->default(false)->after('observed_at');
                }
                if (! Schema::hasColumn('product_seo_snapshots', 'seo_quality_score')) {
                    $table->unsignedTinyInteger('seo_quality_score')->default(0)->after('seo_eligible');
                }

                $table->index(['seo_eligible', 'observed_at'], 'product_seo_snapshots_eligible_observed_index');
                $table->index('seo_quality_score', 'product_seo_snapshots_quality_score_index');
            });
        }

        DB::table('product_seo_snapshots')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $points = $row->price_points;
                if (is_string($points)) {
                    $points = json_decode($points, true);
                }
                $points = is_array($points) ? $points : [];

                $snapshot = new ProductSeoSnapshot;
                $snapshot->forceFill([
                    'id' => $row->id,
                    'item_id' => $row->item_id,
                    'shop_id' => $row->shop_id,
                    'name' => $row->name,
                    'price_points' => $points,
                    'observed_at' => $row->observed_at,
                ]);
                $snapshot->refreshSeoColumns();

                DB::table('product_seo_snapshots')->where('id', $row->id)->update([
                    'seo_eligible' => $snapshot->seo_eligible,
                    'seo_quality_score' => $snapshot->seo_quality_score,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_seo_snapshots', function (Blueprint $table): void {
            $table->dropIndex('product_seo_snapshots_eligible_observed_index');
            $table->dropIndex('product_seo_snapshots_quality_score_index');
            $table->dropColumn(['seo_eligible', 'seo_quality_score']);
        });
    }
};

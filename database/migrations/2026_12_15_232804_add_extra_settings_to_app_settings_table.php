<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('app_settings', 'extra_settings')) {
            Schema::table('app_settings', function (Blueprint $table): void {
                $table->json('extra_settings')->nullable()->after('addlivetag_last_conversion_sync_at');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('app_settings', 'extra_settings')) {
            Schema::table('app_settings', function (Blueprint $table): void {
                $table->dropColumn('extra_settings');
            });
        }
    }
};

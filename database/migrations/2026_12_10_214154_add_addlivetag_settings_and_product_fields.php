<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            if (Schema::hasColumn('app_settings', 'telegram_preview')) {
                $table->dropColumn('telegram_preview');
            }

            $table->decimal('shopee_data_api_base_rate', 5, 2)->nullable()->after('shopee_data_api_key');
            $table->unsignedInteger('shopee_data_api_cap_vnd')->nullable()->after('shopee_data_api_base_rate');
            $table->boolean('shopee_shortlink_enabled')->default(false)->after('shopee_data_api_cap_vnd');
            $table->string('shopee_shortlink_aff_id', 32)->nullable()->after('shopee_shortlink_enabled');
            $table->timestamp('addlivetag_last_conversion_sync_at')->nullable()->after('last_reconciled_at');
        });

        Schema::table('converted_links', function (Blueprint $table): void {
            $table->string('category_name', 160)->nullable()->after('shop_name');
            $table->boolean('is_xtra')->default(false)->after('estimated_commission_rate');
        });
    }

    public function down(): void
    {
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->dropColumn(['category_name', 'is_xtra']);
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'shopee_data_api_base_rate',
                'shopee_data_api_cap_vnd',
                'shopee_shortlink_enabled',
                'shopee_shortlink_aff_id',
                'addlivetag_last_conversion_sync_at',
            ]);
        });
    }
};

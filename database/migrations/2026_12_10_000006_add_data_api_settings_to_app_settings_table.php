<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->string('shopee_data_api_url', 500)->nullable()->after('shopee_open_api_secret');
            $table->text('shopee_data_api_key')->nullable()->after('shopee_data_api_url');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'shopee_data_api_url',
                'shopee_data_api_key',
            ]);
        });
    }
};

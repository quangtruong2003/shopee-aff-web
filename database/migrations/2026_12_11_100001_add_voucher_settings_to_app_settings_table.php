<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->text('accesstrade_api_token')->nullable();
            $table->string('accesstrade_shopee_merchant', 100)->nullable();
            $table->boolean('addlivetag_vouchers_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn(['accesstrade_api_token', 'accesstrade_shopee_merchant', 'addlivetag_vouchers_enabled']);
        });
    }
};

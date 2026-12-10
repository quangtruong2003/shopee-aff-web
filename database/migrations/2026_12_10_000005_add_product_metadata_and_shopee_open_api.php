<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->string('shopee_open_api_app_id', 64)->nullable()->after('google_redirect_uri');
            $table->text('shopee_open_api_secret')->nullable()->after('shopee_open_api_app_id');
        });

        Schema::table('converted_links', function (Blueprint $table) {
            $table->string('product_name', 500)->nullable()->after('item_id');
            $table->string('product_image', 500)->nullable()->after('product_name');
            $table->unsignedBigInteger('product_price_vnd')->nullable()->after('product_image');
            $table->decimal('product_rating', 3, 2)->nullable()->after('product_price_vnd');
            $table->unsignedInteger('product_sales')->nullable()->after('product_rating');
            $table->string('shop_name', 255)->nullable()->after('product_sales');
            $table->decimal('estimated_commission_rate', 5, 2)->nullable()->after('shop_name');
        });
    }

    public function down(): void
    {
        Schema::table('converted_links', function (Blueprint $table) {
            $table->dropColumn([
                'product_name',
                'product_image',
                'product_price_vnd',
                'product_rating',
                'product_sales',
                'shop_name',
                'estimated_commission_rate',
            ]);
        });

        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'shopee_open_api_app_id',
                'shopee_open_api_secret',
            ]);
        });
    }
};

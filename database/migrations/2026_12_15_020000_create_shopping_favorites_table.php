<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('country', 8);
            $table->string('shop_id', 24);
            $table->string('item_id', 24);
            $table->foreignId('converted_link_id')->constrained()->cascadeOnDelete();
            $table->boolean('price_alert_enabled')->default(false);
            $table->unsignedBigInteger('last_price_vnd')->nullable();
            $table->dateTime('price_checked_at')->nullable();
            $table->timestamps();
            $table->index(['price_alert_enabled', 'price_checked_at'], 'shopping_favorites_alert_due');
            $table->unique(['user_id', 'country', 'shop_id', 'item_id'], 'shopping_favorites_product_unique');
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('shopping_favorites') && DB::table('shopping_favorites')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting shopping favorites.');
        }

        Schema::dropIfExists('shopping_favorites');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_seo_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->string('item_id', 20)->unique();
            $table->string('shop_id', 20);
            $table->string('slug', 120);
            $table->string('name', 255);
            $table->json('price_points');
            $table->timestamp('observed_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_seo_snapshots');
    }
};

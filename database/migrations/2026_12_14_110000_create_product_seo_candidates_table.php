<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_seo_candidates', function (Blueprint $table): void {
            $table->id();
            $table->string('item_id', 20);
            $table->string('shop_id', 20);
            $table->timestamp('last_seen_at')->useCurrent()->index();
            $table->timestamp('next_attempt_at')->useCurrent()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['item_id', 'shop_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_seo_candidates');
    }
};

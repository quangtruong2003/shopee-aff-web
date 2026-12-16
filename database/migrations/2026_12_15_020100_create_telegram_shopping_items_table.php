<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_shopping_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_id');
            $table->uuid('batch_id');
            $table->unsignedTinyInteger('position');
            $table->unsignedTinyInteger('total');
            $table->text('input')->nullable();
            $table->string('status', 16)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at')->index();
            $table->timestamps();
            $table->unique(['batch_id', 'position']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('telegram_shopping_items') && DB::table('telegram_shopping_items')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting shopping queue records.');
        }

        Schema::dropIfExists('telegram_shopping_items');
    }
};

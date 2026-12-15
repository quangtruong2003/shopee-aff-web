<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_mini_app_launches', function (Blueprint $table): void {
            $table->string('launch_hash', 64)->primary();
            $table->timestamp('expires_at')->index();
        });

        Schema::create('telegram_mini_app_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_id');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('telegram_updates', function (Blueprint $table): void {
            $table->id();
            $table->string('bot_key', 64);
            $table->unsignedBigInteger('update_id');
            $table->longText('payload')->nullable();
            $table->string('status', 20)->default('queued');
            $table->timestamps();
            $table->unique(['bot_key', 'update_id']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('telegram_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('telegram_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('screen', 32)->default('home');
            $table->unsignedBigInteger('terms_document_id')->nullable();
            $table->string('version', 16);
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['telegram_conversations', 'telegram_updates', 'telegram_mini_app_sessions', 'telegram_mini_app_launches'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Restore verified backup instead of deleting Telegram runtime records.');
            }
        }

        Schema::dropIfExists('telegram_conversations');
        Schema::dropIfExists('telegram_updates');
        Schema::dropIfExists('telegram_mini_app_sessions');
        Schema::dropIfExists('telegram_mini_app_launches');
    }
};

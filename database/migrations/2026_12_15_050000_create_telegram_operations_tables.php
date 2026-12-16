<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_notification_preferences', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            $table->boolean('orders')->default(true);
            $table->boolean('wallet')->default(true);
            $table->boolean('email_fallback')->default(false);
            $table->boolean('telegram_blocked')->default(false);
            $table->timestamps();
        });
        Schema::create('member_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('event_key', 64)->unique();
            $table->string('kind', 32);
            $table->text('body');
            $table->unsignedBigInteger('context_id')->nullable();
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->string('status', 24)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at');
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['user_id', 'id']);
        });
        Schema::create('member_notification_templates', function (Blueprint $table): void {
            $table->string('kind', 32)->primary();
            $table->string('body', 500);
            $table->timestamps();
        });
        Schema::create('telegram_runtime_flags', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->boolean('paused')->default(false);
            $table->timestamps();
        });
        Schema::create('telegram_operations_audit', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 64);
            $table->string('subject', 100);
            $table->string('reason', 500);
            $table->dateTime('created_at');
        });
        Schema::create('member_support_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('status', 24)->default('received');
            $table->text('details');
            $table->text('reply')->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        if (DB::table('member_notifications')->exists() || DB::table('member_support_requests')->exists() || DB::table('telegram_operations_audit')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting operational records.');
        }
        foreach (['member_support_requests', 'telegram_operations_audit', 'telegram_runtime_flags', 'member_notification_templates', 'member_notifications', 'member_notification_preferences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

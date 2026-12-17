<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('missions', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 48)->unique();
            $table->string('title', 140);
            $table->string('description', 500)->nullable();
            $table->string('mission_type', 32);
            $table->unsignedInteger('target_count')->default(1);
            $table->unsignedBigInteger('min_net_commission_vnd')->default(0);
            $table->string('reward_type', 32);
            $table->unsignedBigInteger('reward_value');
            $table->unsignedSmallInteger('boost_ticket_ttl_hours')->default(24);
            $table->string('period', 16)->default('once');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('mission_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mission_id')->constrained('missions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('period_key', 16);
            $table->string('idempotency_key', 120)->unique();
            $table->string('reward_type', 32);
            $table->unsignedBigInteger('reward_value');
            $table->string('status', 24)->default('claimed');
            $table->timestamp('claimed_at')->useCurrent();

            $table->unique(['mission_id', 'user_id', 'period_key']);
        });

        Schema::create('user_checkins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('checkin_date');
            $table->unsignedTinyInteger('streak_day');
            $table->unsignedBigInteger('reward_vnd')->default(0);
            $table->boolean('boost_ticket_awarded')->default(false);
            $table->string('source', 16)->default('web');
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'checkin_date']);
        });

        Schema::create('user_boost_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source', 32);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedTinyInteger('boost_percent');
            $table->unsignedBigInteger('max_bonus_vnd')->default(50000);
            $table->string('status', 24)->default('active');
            $table->timestamp('expires_at')->useCurrent()->index();
            $table->unsignedBigInteger('used_on_order_id')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
        });

        Schema::create('budget_buckets', function (Blueprint $table): void {
            $table->id();
            $table->string('bucket_key', 64);
            $table->string('period_key', 16);
            $table->unsignedBigInteger('spent_vnd')->default(0);
            $table->unsignedBigInteger('cap_vnd')->default(0);
            $table->timestamps();

            $table->unique(['bucket_key', 'period_key']);
        });

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80)->index();
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('old_values_json')->nullable();
            $table->json('new_values_json')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        Schema::dropIfExists('budget_buckets');
        Schema::dropIfExists('user_boost_tickets');
        Schema::dropIfExists('user_checkins');
        Schema::dropIfExists('mission_claims');
        Schema::dropIfExists('missions');
    }
};

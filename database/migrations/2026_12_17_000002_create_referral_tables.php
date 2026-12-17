<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_clicks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->string('referral_code', 16)->index();
            $table->string('landing_path', 255)->default('/');
            $table->string('ip_hash', 64)->nullable()->index();
            $table->string('ua_hash', 64)->nullable();
            $table->string('device_hash', 64)->nullable()->index();
            $table->string('referer_host', 120)->nullable();
            $table->string('utm_source', 64)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['referrer_id', 'created_at']);
        });

        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('referral_click_id')->nullable()->constrained('referral_clicks')->nullOnDelete();
            $table->string('referral_code_used', 16);
            $table->string('source', 24)->default('web');
            $table->string('status', 24)->default('registered');
            $table->string('fraud_status', 24)->default('clean');
            $table->unsignedSmallInteger('fraud_score')->default(0);
            $table->json('risk_flags_json')->nullable();
            $table->string('signup_ip_hash', 64)->nullable()->index();
            $table->string('signup_device_hash', 64)->nullable()->index();
            $table->timestamp('qualified_at')->nullable();
            $table->timestamp('activation_bonus_paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['referrer_id', 'status']);
            $table->index(['fraud_status', 'created_at']);
        });

        Schema::create('referral_commissions', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 120)->unique();
            $table->foreignId('referral_id')->constrained('referrals')->cascadeOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('tier_key', 24)->default('bronze');
            $table->unsignedTinyInteger('rate_percent')->default(0);
            $table->bigInteger('base_amount_vnd')->default(0);
            $table->bigInteger('raw_commission_vnd')->default(0);
            $table->bigInteger('commission_vnd')->default(0);
            $table->boolean('margin_guardrail_applied')->default(false);
            $table->string('status', 24)->default('pending');
            $table->timestamp('hold_until')->nullable()->index();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->uuid('operation_id')->nullable();
            $table->timestamps();

            $table->index(['referrer_id', 'status']);
            $table->index(['status', 'hold_until']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_commissions');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_clicks');
    }
};

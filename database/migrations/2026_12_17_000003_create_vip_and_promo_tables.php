<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vip_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 100);
            $table->string('tagline', 180)->nullable();
            $table->string('badge_text', 40)->nullable();
            $table->unsignedSmallInteger('duration_days');
            $table->unsignedBigInteger('price_vnd');
            $table->unsignedBigInteger('original_price_vnd')->nullable();
            $table->unsignedTinyInteger('cashback_boost_percent');
            $table->unsignedBigInteger('monthly_boost_cap_vnd');
            $table->unsignedBigInteger('first_withdrawal_min_vnd')->nullable();
            $table->boolean('zero_withdrawal_fee')->default(true);
            $table->boolean('priority_withdrawal')->default(false);
            $table->boolean('is_popular')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('perks_json')->nullable();
            $table->timestamps();
        });

        Schema::create('vip_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('vip_plan_id')->constrained('vip_plans')->restrictOnDelete();
            $table->string('idempotency_key', 100)->unique();
            $table->string('payment_method', 24);
            $table->string('status', 24)->default('pending_payment');
            $table->unsignedBigInteger('price_vnd');
            $table->unsignedBigInteger('discount_vnd')->default(0);
            $table->unsignedBigInteger('paid_amount_vnd');
            $table->unsignedBigInteger('promo_code_id')->nullable();
            $table->string('transfer_code', 64)->nullable()->unique();
            $table->unsignedTinyInteger('cashback_boost_percent_snapshot');
            $table->unsignedBigInteger('monthly_boost_cap_vnd_snapshot');
            $table->unsignedBigInteger('boost_used_this_month_vnd')->default(0);
            $table->string('boost_month_key', 7)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable()->index();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('admin_note', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'ends_at']);
        });

        Schema::create('promo_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('reward_type', 32);
            $table->unsignedBigInteger('reward_value');
            $table->unsignedBigInteger('max_discount_vnd')->nullable();
            $table->unsignedBigInteger('min_commission_vnd')->default(0);
            $table->unsignedSmallInteger('ticket_ttl_hours')->default(48);
            $table->unsignedInteger('max_total_uses')->nullable();
            $table->unsignedSmallInteger('max_uses_per_user')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->unsignedBigInteger('budget_cap_vnd')->nullable();
            $table->unsignedBigInteger('budget_spent_vnd')->default(0);
            $table->boolean('first_order_only')->default(false);
            $table->boolean('vip_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('promo_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promo_code_id')->constrained('promo_codes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('idempotency_key', 100)->unique();
            $table->string('reward_type', 32);
            $table->unsignedBigInteger('reward_amount_vnd')->default(0);
            $table->string('reference_type', 120)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('status', 24)->default('applied');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['promo_code_id', 'user_id']);
        });

        Schema::create('flash_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('title', 140);
            $table->string('subtitle', 255)->nullable();
            $table->string('badge_text', 40)->nullable();
            $table->unsignedTinyInteger('boost_percent');
            $table->unsignedBigInteger('max_bonus_per_order_vnd')->default(50000);
            $table->unsignedBigInteger('min_order_amount_vnd')->default(0);
            $table->unsignedInteger('max_claims')->nullable();
            $table->unsignedInteger('claimed_count')->default(0);
            $table->unsignedBigInteger('budget_cap_vnd')->nullable();
            $table->unsignedBigInteger('budget_spent_vnd')->default(0);
            $table->string('target_category', 80)->nullable();
            $table->string('cta_url', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->useCurrent()->index();
            $table->timestamp('ends_at')->useCurrent()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flash_campaigns');
        Schema::dropIfExists('promo_redemptions');
        Schema::dropIfExists('promo_codes');
        Schema::dropIfExists('vip_subscriptions');
        Schema::dropIfExists('vip_plans');
    }
};

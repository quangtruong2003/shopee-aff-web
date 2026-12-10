<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('country', 2)->default('vn');
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->unsignedBigInteger('item_id');
            $table->string('product_name', 500);
            $table->string('image_url', 500)->nullable();
            $table->unsignedBigInteger('price_vnd')->nullable();
            $table->decimal('rating', 3, 2)->nullable();
            $table->unsignedInteger('sales')->nullable();
            $table->string('shop_name', 255)->nullable();
            $table->decimal('commission_rate', 5, 2)->nullable();
            $table->unsignedBigInteger('commission_vnd')->nullable();
            $table->enum('source', ['open_api', 'extension_sync', 'csv_import', 'slug', 'manual']);
            $table->timestamp('last_synced_at');
            $table->timestamps();
            $table->unique(['country', 'item_id']);
            $table->index('item_id');
        });

        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('key_prefix', 20);
            $table->char('key_hash', 64)->unique();
            $table->json('scopes');
            $table->unsignedInteger('rate_limit_per_minute')->default(60);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('total_requests')->default(0);
            $table->timestamps();
        });

        Schema::create('sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 24);
            $table->string('status', 24);
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('records_updated')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('created_at')->index();
        });

        Schema::create('hub_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('open_api_app_id')->nullable();
            $table->text('open_api_secret')->nullable();
            $table->unsignedInteger('cache_ttl_hours')->default(12);
            $table->timestamps();
        });
        DB::table('hub_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('hub_usage_daily', function (Blueprint $table): void {
            $table->foreignId('api_key_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('requests');
            $table->unsignedBigInteger('lookups');
            $table->unsignedBigInteger('cache_hits');
            $table->primary(['api_key_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_usage_daily');
        Schema::dropIfExists('hub_settings');
        Schema::dropIfExists('sync_logs');
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('products');
    }
};

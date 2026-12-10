<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('affiliate_id', 32)->unique();
            $table->string('default_sub1', 64)->nullable();
            $table->string('default_sub2', 64)->nullable();
            $table->string('default_sub3', 64)->nullable()->default('web');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('converted_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('affiliate_account_id')->nullable()->constrained('affiliate_accounts')->nullOnDelete();
            $table->string('affiliate_id', 32)->index();
            $table->char('country', 2)->default('vn')->index();
            $table->string('shop_id', 32)->index();
            $table->string('item_id', 32)->index();
            $table->text('raw_input');
            $table->string('clean_landing_url', 255);
            $table->text('affiliate_link');
            $table->string('sub_id', 255)->nullable()->index();
            $table->boolean('was_short_link')->default(false);
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('converted_links');
        Schema::dropIfExists('affiliate_accounts');
    }
};

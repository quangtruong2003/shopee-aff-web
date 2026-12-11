<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_analytics_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('client_id')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('seo_conversion_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 64)->unique();
            $table->string('event_name', 40);
            $table->foreignUuid('consent_id')->nullable()->constrained('seo_analytics_consents')->nullOnDelete();
            $table->unsignedBigInteger('link_id')->nullable();
            $table->timestamp('occurred_at');
            $table->string('state', 20)->default('pending');
            $table->timestamps();
            $table->index(['state', 'occurred_at']);
            $table->index(['link_id', 'event_name']);
            $table->index(['event_name', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_conversion_events');
        Schema::dropIfExists('seo_analytics_consents');
    }
};

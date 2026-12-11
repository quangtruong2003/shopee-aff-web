<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_analytics_consents', function (Blueprint $table): void {
            $table->text('session_id')->nullable();
            $table->timestamp('session_observed_at')->nullable();
        });
        Schema::table('seo_conversion_events', function (Blueprint $table): void {
            $table->text('session_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seo_conversion_events', function (Blueprint $table): void {
            $table->dropColumn('session_id');
        });
        Schema::table('seo_analytics_consents', function (Blueprint $table): void {
            $table->dropColumn(['session_id', 'session_observed_at']);
        });
    }
};

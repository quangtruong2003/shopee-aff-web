<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->boolean('email_step_up_enabled')->default(true);
            $table->boolean('google_step_up_enabled')->default(false);
            $table->boolean('telegram_step_up_enabled')->default(false);
            $table->boolean('admin_operational_reauth_required')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'email_step_up_enabled',
                'google_step_up_enabled',
                'telegram_step_up_enabled',
                'admin_operational_reauth_required',
            ]);
        });
    }
};

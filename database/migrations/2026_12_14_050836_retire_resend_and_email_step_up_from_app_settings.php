<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('app_settings')
            ->where('google_step_up_enabled', false)
            ->where('telegram_step_up_enabled', false)
            ->update([
                'google_step_up_enabled' => true,
                'telegram_step_up_enabled' => true,
            ]);

        Schema::table('app_settings', function (Blueprint $table) {
            $table->boolean('google_step_up_enabled')->default(true)->change();
            $table->boolean('telegram_step_up_enabled')->default(true)->change();
            $table->dropColumn(['resend_api_keys', 'email_step_up_enabled']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->text('resend_api_keys')->nullable();
            $table->boolean('email_step_up_enabled')->default(false);
            $table->boolean('google_step_up_enabled')->default(false)->change();
            $table->boolean('telegram_step_up_enabled')->default(false)->change();
        });
    }
};

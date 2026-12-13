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
            $table->boolean('profile_reauth_required')->default(false);
            $table->unsignedInteger('bank_cooldown_hours')->default(0);
            $table->boolean('withdrawal_otp_required')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn(['profile_reauth_required', 'bank_cooldown_hours', 'withdrawal_otp_required']);
        });
    }
};

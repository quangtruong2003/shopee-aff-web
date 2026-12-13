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
        Schema::table('withdrawal_otp_challenges', function (Blueprint $table) {
            $table->string('channel', 16)->default('email')->after('user_id');
            $table->timestamp('email_verified_at')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Telegram rows store NULL email_verified_at; backfill so NOT NULL restore cannot fail.
        DB::table('withdrawal_otp_challenges')->whereNull('email_verified_at')->update(['email_verified_at' => DB::raw('CURRENT_TIMESTAMP')]);
        Schema::table('withdrawal_otp_challenges', function (Blueprint $table) {
            $table->dropColumn('channel');
            $table->timestamp('email_verified_at')->nullable(false)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mini_app_security_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 20);
            $table->uuid('challenge');
            $table->char('session_hash', 64);
            $table->char('binding_hash', 64);
            $table->char('otp_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'purpose']);
        });
        Schema::table('withdrawal_otp_challenges', function (Blueprint $table): void {
            $table->dateTime('delivered_at')->nullable();
        });
    }

    public function down(): void
    {
        if ((Schema::hasTable('mini_app_security_codes') && DB::table('mini_app_security_codes')->exists())
            || (Schema::hasTable('withdrawal_otp_challenges') && Schema::hasColumn('withdrawal_otp_challenges', 'delivered_at') && DB::table('withdrawal_otp_challenges')->whereNotNull('delivered_at')->exists())) {
            throw new RuntimeException('Restore verified backup instead of deleting security verification records.');
        }

        Schema::table('withdrawal_otp_challenges', fn (Blueprint $table) => $table->dropColumn('delivered_at'));
        Schema::dropIfExists('mini_app_security_codes');
    }
};

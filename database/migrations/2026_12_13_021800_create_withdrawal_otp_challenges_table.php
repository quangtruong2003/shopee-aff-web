<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawal_otp_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('session_hash', 64);
            $table->char('identity_fingerprint', 64);
            $table->uuid('idempotency_key');
            $table->unsignedBigInteger('amount_vnd');
            $table->unsignedBigInteger('fee_vnd');
            $table->unsignedBigInteger('net_amount_vnd');
            $table->string('bank_code', 32);
            $table->char('payout_hash', 64);
            $table->char('email_hash', 64);
            $table->timestamp('email_verified_at')->useCurrent();
            $table->char('otp_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawal_otp_challenges');
    }
};

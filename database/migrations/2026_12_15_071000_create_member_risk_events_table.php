<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_risk_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('tier', 16)->index();
            $table->string('signal_code', 64)->index();
            $table->json('context_json')->nullable();
            $table->string('status', 24)->default('open')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->dateTime('created_at')->index();

            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['status', 'tier', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('member_risk_events') && DB::table('member_risk_events')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting member risk audit records.');
        }

        Schema::dropIfExists('member_risk_events');
    }
};

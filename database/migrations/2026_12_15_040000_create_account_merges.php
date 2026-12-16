<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('merged_into_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('account_merge_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('target_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('source_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->char('web_session_hash', 64);
            $table->char('mini_session_hash', 64)->nullable();
            $table->unsignedBigInteger('mini_session_id')->nullable();
            $table->char('target_identity', 64);
            $table->char('preview_hash', 64)->nullable();
            $table->json('preview')->nullable();
            $table->string('status', 24)->index();
            $table->dateTime('expires_at');
            $table->dateTime('source_confirmed_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['target_user_id', 'status']);
        });
        Schema::create('attribution_aliases', function (Blueprint $table): void {
            $table->foreignId('source_user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->foreignId('canonical_user_id')->constrained('users')->restrictOnDelete();
            $table->string('attribution_code', 64)->unique();
            $table->uuid('merge_request_id')->unique();
            $table->foreign('merge_request_id')->references('id')->on('account_merge_requests')->restrictOnDelete();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('attribution_aliases')->exists()) {
            throw new RuntimeException('Completed account merges require a verified backup restore, not destructive migration rollback.');
        }
        Schema::dropIfExists('attribution_aliases');
        Schema::dropIfExists('account_merge_requests');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('merged_into_user_id');
        });
    }
};

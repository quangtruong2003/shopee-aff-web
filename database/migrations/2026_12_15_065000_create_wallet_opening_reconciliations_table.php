<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_opening_reconciliations')) {
            Schema::create('wallet_opening_reconciliations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->string('balance_bucket', 16);
                $table->bigInteger('opening_balance_vnd');
                $table->foreignId('anchor_transaction_id')->constrained('wallet_transactions')->restrictOnDelete();
                $table->string('classification', 32);
                $table->string('disposition', 32);
                $table->foreignId('reversing_transaction_id')->nullable()->constrained('wallet_transactions')->restrictOnDelete();
                $table->uuid('operation_id')->unique();
                $table->string('reason', 500);
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('actor_label', 120);
                $table->dateTime('approved_at');
                $table->json('evidence_json');
                $table->dateTime('created_at');

                $table->unique(['user_id', 'balance_bucket'], 'wallet_opening_reconciliations_user_bucket_unique');
                $table->unique('anchor_transaction_id', 'wallet_opening_reconciliations_anchor_tx_unique');
                $table->unique('reversing_transaction_id', 'wallet_opening_reconciliations_reversing_tx_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('wallet_opening_reconciliations') && DB::table('wallet_opening_reconciliations')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting reconciliation records.');
        }

        Schema::dropIfExists('wallet_opening_reconciliations');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->string('shopee_item_status', 64)->nullable()->after('shopee_status');
            $table->bigInteger('gross_commission_vnd')->nullable()->after('order_amount_vnd');
            $table->bigInteger('mcn_fee_vnd')->default(0)->after('gross_commission_vnd');
            $table->unsignedInteger('quantity')->default(1)->after('item_name');
            $table->string('buyer_type', 32)->nullable()->after('quantity');
            $table->string('invalid_reason', 255)->nullable()->after('has_clawback');
            $table->string('sync_source', 32)->nullable()->index()->after('import_batch_id');
            $table->timestamp('clicked_at')->nullable()->after('sub5');
            $table->timestamp('completed_at')->nullable()->after('ordered_at');
            $table->timestamp('last_synced_at')->nullable()->after('unlocked_at');
        });

        Schema::table('converted_links', function (Blueprint $table): void {
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('cashback_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cashback_order_id')->constrained('cashback_orders')->cascadeOnDelete();
            $table->foreignId('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 32)->index();
            $table->string('source', 32)->nullable();
            $table->string('from_shopee_status', 64)->nullable();
            $table->string('to_shopee_status', 64)->nullable();
            $table->string('from_item_status', 64)->nullable();
            $table->string('to_item_status', 64)->nullable();
            $table->string('from_payout_status', 32)->nullable();
            $table->string('to_payout_status', 32)->nullable();
            $table->bigInteger('gross_commission_vnd')->nullable();
            $table->bigInteger('mcn_fee_vnd')->nullable();
            $table->bigInteger('net_commission_vnd')->nullable();
            $table->bigInteger('cashback_amount_vnd')->default(0);
            $table->bigInteger('cashback_delta_vnd')->default(0);
            $table->bigInteger('unlocked_amount_vnd')->default(0);
            $table->bigInteger('boost_amount_vnd')->default(0);
            $table->string('note', 500)->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['cashback_order_id', 'occurred_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashback_order_events');

        Schema::table('converted_links', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'created_at']);
        });

        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->dropIndex(['sync_source']);
            $table->dropColumn([
                'shopee_item_status',
                'gross_commission_vnd',
                'mcn_fee_vnd',
                'quantity',
                'buyer_type',
                'invalid_reason',
                'sync_source',
                'clicked_at',
                'completed_at',
                'last_synced_at',
            ]);
        });
    }
};

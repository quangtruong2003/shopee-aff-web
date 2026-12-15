<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, array<string, list<string>>> */
    private const COMPOSITE_INDEXES = [
        'wallet_transactions' => [
            'wt_user_bucket_id_idx' => ['user_id', 'balance_bucket', 'id'],
        ],
        'cashback_orders' => [
            'co_user_order_id_idx' => ['user_id', 'order_id', 'id'],
            'co_order_item_idx' => ['order_id', 'item_id'],
        ],
        'member_notifications' => [
            'mn_status_claimed_idx' => ['status', 'claimed_at'],
        ],
        'shopping_favorites' => [
            'sf_alert_country_checked_id_idx' => ['price_alert_enabled', 'country', 'price_checked_at', 'id'],
        ],
        'converted_links' => [
            'cl_user_source_id_idx' => ['user_id', 'source', 'id'],
        ],
        'telegram_shopping_items' => [
            'tsi_user_status_idx' => ['user_id', 'status'],
            'tsi_status_updated_idx' => ['status', 'updated_at'],
        ],
        'telegram_updates' => [
            'tu_status_created_idx' => ['status', 'created_at'],
        ],
    ];

    /** @var array<string, array{name: string, columns: list<string>}> */
    private const FK_FALLBACK_INDEXES = [
        'converted_links' => [
            'name' => 'converted_links_user_id_foreign',
            'columns' => ['user_id'],
        ],
        'telegram_shopping_items' => [
            'name' => 'telegram_shopping_items_user_id_foreign',
            'columns' => ['user_id'],
        ],
    ];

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

        foreach (self::COMPOSITE_INDEXES as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $indexes): void {
                foreach ($indexes as $indexName => $columns) {
                    if (! Schema::hasIndex($tableName, $indexName)) {
                        $table->index($columns, $indexName);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('wallet_opening_reconciliations') && DB::table('wallet_opening_reconciliations')->exists()) {
            throw new RuntimeException('Restore verified backup instead of deleting reconciliation records.');
        }

        foreach (self::COMPOSITE_INDEXES as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (isset(self::FK_FALLBACK_INDEXES[$tableName])) {
                $fallback = self::FK_FALLBACK_INDEXES[$tableName];
                if (! Schema::hasIndex($tableName, $fallback['name']) && ! Schema::hasIndex($tableName, $fallback['columns'])) {
                    Schema::table($tableName, function (Blueprint $table) use ($fallback): void {
                        $table->index($fallback['columns'], $fallback['name']);
                    });
                }
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $indexes): void {
                foreach (array_keys($indexes) as $indexName) {
                    if (Schema::hasIndex($tableName, $indexName)) {
                        $table->dropIndex($indexName);
                    }
                }
            });
        }

        Schema::dropIfExists('wallet_opening_reconciliations');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
    }
};

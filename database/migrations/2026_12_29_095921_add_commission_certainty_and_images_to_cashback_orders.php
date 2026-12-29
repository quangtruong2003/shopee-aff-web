<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashback_orders')) {
            Schema::table('cashback_orders', function (Blueprint $table): void {
                if (! Schema::hasColumn('cashback_orders', 'shop_id')) {
                    $table->string('shop_id', 32)->nullable()->after('order_id');
                }
                if (! Schema::hasColumn('cashback_orders', 'item_image_url')) {
                    $table->string('item_image_url', 500)->nullable()->after('item_name');
                }
                if (! Schema::hasColumn('cashback_orders', 'item_image_source')) {
                    $table->string('item_image_source', 32)->nullable()->after('item_image_url');
                }
                if (! Schema::hasColumn('cashback_orders', 'shopee_commission_vnd')) {
                    $table->unsignedBigInteger('shopee_commission_vnd')->nullable()->after('gross_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_orders', 'xtra_commission_vnd')) {
                    $table->unsignedBigInteger('xtra_commission_vnd')->nullable()->after('shopee_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_orders', 'commission_certainty')) {
                    $table->string('commission_certainty', 24)->default('unconfirmed')->after('net_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_orders', 'commission_certainty_reason')) {
                    $table->string('commission_certainty_reason', 64)->nullable()->after('commission_certainty');
                }
                if (! Schema::hasColumn('cashback_orders', 'commission_source')) {
                    $table->string('commission_source', 32)->nullable()->after('commission_certainty_reason');
                }
                if (! Schema::hasColumn('cashback_orders', 'commission_confirmed_at')) {
                    $table->timestamp('commission_confirmed_at')->nullable()->after('completed_at');
                }
                if (! Schema::hasColumn('cashback_orders', 'last_reconciled_checked_at')) {
                    $table->timestamp('last_reconciled_checked_at')->nullable()->after('last_synced_at');
                }
            });

            Schema::table('cashback_orders', function (Blueprint $table): void {
                if (! Schema::hasIndex('cashback_orders', 'cb_orders_user_order_idx')) {
                    $table->index(['user_id', 'order_id'], 'cb_orders_user_order_idx');
                }
                if (! Schema::hasIndex('cashback_orders', 'cb_orders_reconcile_idx')) {
                    $table->index(
                        ['payout_status', 'commission_certainty', 'last_reconciled_checked_at'],
                        'cb_orders_reconcile_idx',
                    );
                }
                if (! Schema::hasIndex('cashback_orders', 'cb_orders_shop_item_idx')) {
                    $table->index(['shop_id', 'item_id'], 'cb_orders_shop_item_idx');
                }
            });

            // Safe non-mutating backfill (zero wallet transactions):
            // 1. Already unlocked or clawed-back rows are marked confirmed (still scanned when xtra_commission_vnd IS NULL).
            DB::table('cashback_orders')
                ->whereIn('payout_status', ['unlocked', 'clawback'])
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    DB::table('cashback_orders')
                        ->whereIn('id', $rows->pluck('id')->all())
                        ->update([
                            'commission_certainty' => 'confirmed',
                            'commission_confirmed_at' => DB::raw('COALESCE(commission_confirmed_at, unlocked_at, completed_at, last_synced_at, updated_at, CURRENT_TIMESTAMP)'),
                        ]);
                });

            // 2. Legacy 'ready' rows stay unconfirmed until raw/source verification passes.
            DB::table('cashback_orders')
                ->where('payout_status', 'ready')
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    DB::table('cashback_orders')
                        ->whereIn('id', $rows->pluck('id')->all())
                        ->update([
                            'commission_certainty' => 'unconfirmed',
                            'commission_certainty_reason' => 'legacy_pending_verification',
                        ]);
                });

            // 3. Pending rows represent estimated commissions before order completion.
            DB::table('cashback_orders')
                ->where('payout_status', 'pending')
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    DB::table('cashback_orders')
                        ->whereIn('id', $rows->pluck('id')->all())
                        ->update([
                            'commission_certainty' => 'estimated',
                        ]);
                });

            // 4. Cancelled rows are finalized.
            DB::table('cashback_orders')
                ->where('payout_status', 'cancelled')
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    DB::table('cashback_orders')
                        ->whereIn('id', $rows->pluck('id')->all())
                        ->update([
                            'commission_certainty' => 'confirmed',
                        ]);
                });
        }

        if (Schema::hasTable('cashback_order_events')) {
            Schema::table('cashback_order_events', function (Blueprint $table): void {
                if (! Schema::hasColumn('cashback_order_events', 'shopee_commission_vnd')) {
                    $table->unsignedBigInteger('shopee_commission_vnd')->nullable()->after('gross_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_order_events', 'xtra_commission_vnd')) {
                    $table->unsignedBigInteger('xtra_commission_vnd')->nullable()->after('shopee_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_order_events', 'commission_certainty')) {
                    $table->string('commission_certainty', 24)->nullable()->after('net_commission_vnd');
                }
                if (! Schema::hasColumn('cashback_order_events', 'reason_code')) {
                    $table->string('reason_code', 64)->nullable()->after('commission_certainty');
                }
            });
        }

        if (Schema::hasTable('product_seo_snapshots')) {
            Schema::table('product_seo_snapshots', function (Blueprint $table): void {
                if (! Schema::hasColumn('product_seo_snapshots', 'image_url')) {
                    $table->string('image_url', 500)->nullable()->after('name');
                }
            });
        }

        if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'auto_unlock_completed')) {
            DB::table('app_settings')
                ->where('auto_unlock_completed', false)
                ->update([
                    'auto_unlock_completed' => true,
                    'updated_at' => now(),
                ]);

            try {
                Cache::forget('app_settings.current.v5');
            } catch (Throwable) {
                // Cache store may be unavailable during offline migrations.
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_seo_snapshots') && Schema::hasColumn('product_seo_snapshots', 'image_url')) {
            Schema::table('product_seo_snapshots', function (Blueprint $table): void {
                $table->dropColumn('image_url');
            });
        }

        if (Schema::hasTable('cashback_order_events')) {
            Schema::table('cashback_order_events', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    ['shopee_commission_vnd', 'xtra_commission_vnd', 'commission_certainty', 'reason_code'],
                    static fn (string $column): bool => Schema::hasColumn('cashback_order_events', $column),
                ));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('cashback_orders')) {
            Schema::table('cashback_orders', function (Blueprint $table): void {
                foreach (['cb_orders_user_order_idx', 'cb_orders_reconcile_idx', 'cb_orders_shop_item_idx'] as $index) {
                    if (Schema::hasIndex('cashback_orders', $index)) {
                        $table->dropIndex($index);
                    }
                }
            });

            Schema::table('cashback_orders', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    [
                        'shop_id',
                        'item_image_url',
                        'item_image_source',
                        'shopee_commission_vnd',
                        'xtra_commission_vnd',
                        'commission_certainty',
                        'commission_certainty_reason',
                        'commission_source',
                        'commission_confirmed_at',
                        'last_reconciled_checked_at',
                    ],
                    static fn (string $column): bool => Schema::hasColumn('cashback_orders', $column),
                ));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('brand_name', 120)->default('Shopee Cashback');
            $table->string('brand_slogan', 255)->nullable()->default('Hoàn tiền Shopee minh bạch — rút tiền nhanh về ngân hàng');
            $table->string('support_url', 500)->nullable();
            $table->string('telegram_bot_username', 100)->nullable();
            $table->unsignedTinyInteger('default_cashback_rate')->default(70);
            $table->boolean('auto_unlock_completed')->default(false);
            $table->unsignedBigInteger('first_withdrawal_min_vnd')->default(50000);
            $table->unsignedBigInteger('subsequent_withdrawal_min_vnd')->default(10000);
            $table->unsignedBigInteger('withdrawal_fee_vnd')->default(0);
            $table->string('bank_transfer_prefix', 32)->default('HOANTIEN');
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();

            $table->string('google_id', 191)->nullable()->unique()->after('password');
            $table->bigInteger('telegram_id')->nullable()->unique()->after('google_id');
            $table->string('telegram_username', 64)->nullable()->after('telegram_id');
            $table->bigInteger('pending_balance')->default(0)->after('is_admin');
            $table->bigInteger('available_balance')->default(0)->after('pending_balance');
            $table->unsignedTinyInteger('custom_cashback_rate')->nullable()->after('available_balance');
            $table->boolean('withdrawal_locked')->default(false)->after('custom_cashback_rate');
            $table->string('bank_code', 32)->nullable()->after('withdrawal_locked');
            $table->string('bank_account_number', 32)->nullable()->after('bank_code');
            $table->string('bank_account_name', 120)->nullable()->after('bank_account_number');
        });

        Schema::table('converted_links', function (Blueprint $table) {
            $table->string('source', 16)->default('web')->index()->after('sub_id');
            $table->unsignedTinyInteger('cashback_rate_snapshot')->nullable()->after('source');
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('filename', 255);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('inserted_rows')->default(0);
            $table->unsignedInteger('updated_rows')->default(0);
            $table->unsignedInteger('cancelled_rows')->default(0);
            $table->unsignedInteger('clawback_rows')->default(0);
            $table->unsignedInteger('skipped_rows')->default(0);
            $table->bigInteger('total_delta_vnd')->default(0);
            $table->json('summary_json')->nullable();
            $table->timestamps();
        });

        Schema::create('cashback_orders', function (Blueprint $table) {
            $table->id();
            $table->string('unique_item_key', 191)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('converted_link_id')->nullable()->constrained('converted_links')->nullOnDelete();
            $table->foreignId('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->string('order_id', 64)->index();
            $table->string('item_id', 64)->nullable()->index();
            $table->string('model_id', 64)->nullable();
            $table->string('item_name', 500)->nullable();
            $table->string('shopee_status', 64)->index();
            $table->string('payout_status', 32)->default('pending')->index();
            $table->bigInteger('order_amount_vnd')->default(0);
            $table->bigInteger('net_commission_vnd')->default(0);
            $table->unsignedTinyInteger('cashback_rate_percent')->default(0);
            $table->bigInteger('cashback_amount_vnd')->default(0);
            $table->bigInteger('unlocked_amount_vnd')->default(0);
            $table->boolean('has_clawback')->default(false)->index();
            $table->string('sub1', 64)->nullable()->index();
            $table->string('sub2', 64)->nullable();
            $table->string('sub3', 64)->nullable();
            $table->string('sub4', 64)->nullable()->index();
            $table->string('sub5', 64)->nullable();
            $table->timestamp('ordered_at')->nullable()->index();
            $table->timestamp('unlocked_at')->nullable();
            $table->json('raw_row_json')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'payout_status']);
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40)->index();
            $table->string('balance_bucket', 16)->index();
            $table->bigInteger('amount_vnd');
            $table->bigInteger('balance_before');
            $table->bigInteger('balance_after');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_vnd');
            $table->unsignedBigInteger('fee_vnd')->default(0);
            $table->unsignedBigInteger('net_amount_vnd');
            $table->string('bank_code', 32);
            $table->string('bank_account_number', 32);
            $table->string('bank_account_name', 120);
            $table->string('transfer_code', 64)->unique();
            $table->string('status', 24)->default('pending')->index();
            $table->string('admin_note', 500)->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('telegram_link_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 32)->index();
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_link_tokens');
        Schema::dropIfExists('withdrawals');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('cashback_orders');
        Schema::dropIfExists('import_batches');

        Schema::table('converted_links', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'cashback_rate_snapshot']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_id']);
            $table->dropUnique(['telegram_id']);
            $table->dropColumn([
                'google_id',
                'telegram_id',
                'telegram_username',
                'pending_balance',
                'available_balance',
                'custom_cashback_rate',
                'withdrawal_locked',
                'bank_code',
                'bank_account_number',
                'bank_account_name',
            ]);
            $table->string('email')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();
        });

        Schema::dropIfExists('app_settings');
    }
};

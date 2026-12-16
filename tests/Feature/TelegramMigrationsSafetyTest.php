<?php

namespace Tests\Feature;

use App\Models\ConvertedLink;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class TelegramMigrationsSafetyTest extends TestCase
{
    /** @var list<string> */
    private const MIGRATIONS = [
        '2026_12_15_010000_create_telegram_first_tables.php',
        '2026_12_15_020000_create_shopping_favorites_table.php',
        '2026_12_15_020100_create_telegram_shopping_items_table.php',
        '2026_12_15_030000_create_mini_app_security_codes_table.php',
        '2026_12_15_040000_create_account_merges.php',
        '2026_12_15_050000_create_telegram_operations_tables.php',
        '2026_12_15_060000_create_gmail_smtp_settings_table.php',
        '2026_12_15_065000_create_wallet_opening_reconciliations_table.php',
        '2026_12_15_070000_create_wallet_opening_reconciliations_table.php',
        '2026_12_15_071000_create_member_risk_events_table.php',
    ];

    /** @var list<string> */
    private const TELEGRAM_TABLES = [
        'member_risk_events',
        'wallet_opening_reconciliations',
        'gmail_smtp_settings',
        'member_support_requests',
        'member_notification_preferences',
        'member_notifications',
        'attribution_aliases',
        'account_merge_requests',
        'mini_app_security_codes',
        'telegram_shopping_items',
        'shopping_favorites',
        'telegram_callback_tokens',
        'telegram_identities',
        'telegram_sessions',
        'telegram_mini_app_launches',
        'telegram_updates',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('users')) {
            Artisan::call('migrate', ['--force' => true]);
        }
        Http::preventStrayRequests();
    }

    public function test_data_guards_refuse_destructive_down_when_rows_exist(): void
    {
        $source = User::factory()->acceptedTerms()->create();
        $target = User::factory()->acceptedTerms()->create();
        $link = null;
        $tx = null;

        try {

            // 010000: telegram_mini_app_launches
            DB::table('telegram_mini_app_launches')->insert([
                'launch_hash' => hash('sha256', 'guard-launch'),
                'expires_at' => now()->addMinutes(5),
            ]);
            $this->assertDownThrows('2026_12_15_010000_create_telegram_first_tables.php');
            $this->assertTrue(Schema::hasTable('telegram_mini_app_launches'));
            DB::table('telegram_mini_app_launches')->delete();

            // 020000: shopping_favorites
            $link = ConvertedLink::create([
                'user_id' => $source->id,
                'raw_input' => 'https://shopee.vn/product/10/20',
                'clean_landing_url' => 'https://shopee.vn/product/10/20',
                'affiliate_link' => 'https://s.shopee.vn/an_redir?x=1',
                'affiliate_id' => '17300001111',
                'sub_id' => 'sub-guard',
                'attribution_code' => 'l'.bin2hex(random_bytes(16)),
                'country' => 'vn',
                'shop_id' => '10',
                'item_id' => '20',
                'source' => 'tg',
            ]);
            DB::table('shopping_favorites')->insert([
                'user_id' => $source->id,
                'country' => 'vn',
                'shop_id' => '10',
                'item_id' => '20',
                'converted_link_id' => $link->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_020000_create_shopping_favorites_table.php');
            $this->assertTrue(Schema::hasTable('shopping_favorites'));
            DB::table('shopping_favorites')->delete();

            // 020100: telegram_shopping_items
            DB::table('telegram_shopping_items')->insert([
                'user_id' => $source->id,
                'telegram_id' => 111222333,
                'batch_id' => (string) Str::uuid(),
                'position' => 1,
                'total' => 1,
                'status' => 'queued',
                'expires_at' => now()->addHour(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_020100_create_telegram_shopping_items_table.php');
            $this->assertTrue(Schema::hasTable('telegram_shopping_items'));
            DB::table('telegram_shopping_items')->delete();

            // 030000: mini_app_security_codes
            DB::table('mini_app_security_codes')->insert([
                'user_id' => $source->id,
                'purpose' => 'email',
                'challenge' => (string) Str::uuid(),
                'session_hash' => hash('sha256', 'sess'),
                'binding_hash' => hash('sha256', 'bind'),
                'otp_hash' => hash('sha256', 'otp'),
                'expires_at' => now()->addMinutes(5),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_030000_create_mini_app_security_codes_table.php');
            $this->assertTrue(Schema::hasTable('mini_app_security_codes'));
            DB::table('mini_app_security_codes')->delete();

            // 040000: attribution_aliases
            $mergeId = (string) Str::uuid();
            DB::table('account_merge_requests')->insert([
                'id' => $mergeId,
                'target_user_id' => $target->id,
                'source_user_id' => $source->id,
                'token_hash' => hash('sha256', 'merge-guard'),
                'web_session_hash' => hash('sha256', 'web'),
                'target_identity' => hash('sha256', 'id'),
                'status' => 'completed',
                'expires_at' => now()->addMinutes(10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('attribution_aliases')->insert([
                'source_user_id' => $source->id,
                'canonical_user_id' => $target->id,
                'attribution_code' => $source->attribution_code,
                'merge_request_id' => $mergeId,
                'created_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_040000_create_account_merges.php');
            $this->assertTrue(Schema::hasTable('attribution_aliases'));
            DB::table('attribution_aliases')->delete();
            DB::table('account_merge_requests')->delete();

            // 050000: member_notifications
            DB::table('member_notifications')->insert([
                'user_id' => $source->id,
                'event_key' => hash('sha256', 'guard-notify'),
                'kind' => 'bank_changed',
                'body' => 'Guard',
                'status' => 'queued',
                'next_attempt_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_050000_create_telegram_operations_tables.php');
            $this->assertTrue(Schema::hasTable('member_notifications'));
            DB::table('member_notifications')->delete();

            // 060000: gmail_smtp_settings
            DB::table('gmail_smtp_settings')->insert([
                'id' => 1,
                'email' => 'guard@example.test',
                'encrypted_password' => Crypt::encryptString(str_repeat('z', 16)),
                'accepted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_060000_create_gmail_smtp_settings_table.php');
            $this->assertTrue(Schema::hasTable('gmail_smtp_settings'));
            DB::table('gmail_smtp_settings')->delete();

            // 065000: wallet_opening_reconciliations
            $tx = WalletTransaction::create([
                'user_id' => $source->id,
                'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
                'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 1000,
                'balance_before' => 0,
                'balance_after' => 1000,
            ]);
            DB::table('wallet_opening_reconciliations')->insert([
                'user_id' => $source->id,
                'balance_bucket' => 'available',
                'opening_balance_vnd' => 0,
                'anchor_transaction_id' => $tx->id,
                'classification' => 'verified_opening_liability',
                'disposition' => 'retain_liability',
                'operation_id' => (string) Str::uuid(),
                'reason' => 'Guard test record',
                'actor_label' => 'test',
                'approved_at' => now(),
                'evidence_json' => json_encode(['guard' => true], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_065000_create_wallet_opening_reconciliations_table.php');
            $this->assertTrue(Schema::hasTable('wallet_opening_reconciliations'));
            DB::table('wallet_opening_reconciliations')->delete();

            // 071000: member_risk_events
            DB::table('member_risk_events')->insert([
                'user_id' => $source->id,
                'tier' => 'medium',
                'signal_code' => 'repeated_otp_failures',
                'status' => 'open',
                'created_at' => now(),
            ]);
            $this->assertDownThrows('2026_12_15_071000_create_member_risk_events_table.php');
            $this->assertTrue(Schema::hasTable('member_risk_events'));
            DB::table('member_risk_events')->delete();
        } finally {
            $this->purgeTelegramTables();
            if ($tx !== null) {
                DB::table('wallet_transactions')->where('id', $tx->id)->delete();
            }
            if ($link !== null) {
                DB::table('converted_links')->where('id', $link->id)->delete();
            }
            DB::table('users')->whereIn('id', [$source->id, $target->id])->delete();
        }
    }

    public function test_empty_migrations_round_trip_down_and_up_cleanly(): void
    {
        $this->purgeTelegramTables();

        $attempted = [];
        try {
            foreach (array_reverse(self::MIGRATIONS) as $file) {
                $attempted[] = $file;
                $migration = require database_path('migrations/'.$file);
                $migration->down();
            }

            $this->assertFalse(Schema::hasTable('member_risk_events'));
            $this->assertFalse(Schema::hasTable('wallet_opening_reconciliations'));
            $this->assertFalse(Schema::hasTable('gmail_smtp_settings'));
            $this->assertFalse(Schema::hasTable('member_notifications'));
            $this->assertFalse(Schema::hasTable('attribution_aliases'));
            $this->assertFalse(Schema::hasTable('mini_app_security_codes'));
            $this->assertFalse(Schema::hasTable('telegram_shopping_items'));
            $this->assertFalse(Schema::hasTable('shopping_favorites'));
            $this->assertFalse(Schema::hasTable('telegram_updates'));
        } finally {
            foreach (array_reverse($attempted) as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
        }

        $this->assertTrue(Schema::hasTable('telegram_updates'));
        $this->assertTrue(Schema::hasTable('shopping_favorites'));
        $this->assertTrue(Schema::hasTable('telegram_shopping_items'));
        $this->assertTrue(Schema::hasTable('mini_app_security_codes'));
        $this->assertTrue(Schema::hasTable('attribution_aliases'));
        $this->assertTrue(Schema::hasTable('member_notifications'));
        $this->assertTrue(Schema::hasTable('gmail_smtp_settings'));
        $this->assertTrue(Schema::hasTable('wallet_opening_reconciliations'));
        $this->assertTrue(Schema::hasTable('member_risk_events'));
        $this->assertTrue(Schema::hasIndex('wallet_transactions', 'wt_user_bucket_id_idx'));
        $this->assertTrue(Schema::hasIndex('cashback_orders', 'co_user_order_id_idx'));
    }

    private function purgeTelegramTables(): void
    {
        foreach (self::TELEGRAM_TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function assertDownThrows(string $file): void
    {
        $migration = require database_path('migrations/'.$file);
        try {
            $migration->down();
            $this->fail("Expected {$file} down() to refuse destructive rollback with live rows.");
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }
}

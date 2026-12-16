<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AccountMergeService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountMergeConcurrencyTest extends TestCase
{
    private static function isDisposableMariaDb(): bool
    {
        $database = (string) DB::connection()->getDatabaseName();

        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            && $database !== 'shopee_aff_web'
            && (bool) preg_match('/^[a-z0-9_]+_test(?:_tmp)?$/i', $database);
    }

    public function test_merge_races_with_duplicate_confirm_import_and_withdrawal(): void
    {
        if (env('RUN_T05_RACE_TESTS') !== '1' || ! self::isDisposableMariaDb()) {
            $this->markTestSkipped('Requires opt-in disposable MariaDB fixture.');
        }
        Artisan::call('migrate', ['--force' => true]);
        config(['cache.default' => 'array', 'queue.default' => 'sync', 'services.telegram.account_merge_enabled' => true]);
        AppSetting::current(true)->update(['default_cashback_rate' => 70, 'first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000, 'auto_unlock_completed' => false, 'bank_cooldown_hours' => 0]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $createdUserIds = [];
        try {
            foreach (['merge', 'report', 'withdrawal'] as $competitor) {
                $source = User::factory()->acceptedTerms()->create(['telegram_id' => random_int(700000000, 799999999), 'email' => null, 'email_verified_at' => null, 'password' => null]);
                $target = User::factory()->acceptedTerms()->create(['bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE']);
                $createdUserIds[] = $source->id;
                $createdUserIds[] = $target->id;
                app(WalletService::class)->recordLedgerEntry($source, 'admin_adjust', 'available', 60000);
                app(WalletService::class)->recordLedgerEntry($target, 'admin_adjust', 'available', 100000);
                $session = hash('sha256', 'fixture-web-'.$target->id);
                $miniSession = hash('sha256', 'fixture-mini-'.$source->id);
                $miniId = DB::table('telegram_mini_app_sessions')->insertGetId(['user_id' => $source->id, 'telegram_id' => $source->telegram_id, 'token_hash' => hash('sha256', Str::random(64)), 'expires_at' => now()->addMinutes(30), 'created_at' => now()]);
                $service = app(AccountMergeService::class);
                $start = $service->start($target, $session);
                $service->claim($source, $start['code'], $miniSession, $miniId);
                $service->sourceConfirm($source, $start['id'], $miniSession, $miniId);
                $merge = ['action' => 'merge', 'target' => $target->id, 'id' => $start['id'], 'session' => $session];
                $path = null;
                $other = $merge;
                if ($competitor === 'report') {
                    $path = tempnam(sys_get_temp_dir(), 'merge-race-');
                    $file = fopen($path, 'wb');
                    fputcsv($file, ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Affiliate Commission', 'Sub_id1', 'Purchase Time'], ',', '"', '');
                    fputcsv($file, ['RACE-'.$source->id, '200', 'Fixture', 'Pending', 100000, 10000, $source->attribution_code, '2026-12-14 10:00:00'], ',', '"', '');
                    fclose($file);
                    $other = ['action' => 'report', 'path' => $path];
                } elseif ($competitor === 'withdrawal') {
                    $other = ['action' => 'withdrawal', 'target' => $target->id, 'confirmation' => ['key' => (string) Str::uuid(), 'expires' => now()->addMinutes(5)->timestamp, 'balance' => 100000, 'fee' => 1000, 'minimum' => 50000]];
                }
                try {
                    $results = $this->race([$merge, $other]);
                } finally {
                    if ($path !== null) {
                        unlink($path);
                    }
                }
                $source->refresh();
                $target->refresh();
                $merged = $source->merged_into_user_id !== null;
                $this->assertSame($merged ? 1 : 0, DB::table('attribution_aliases')->where('source_user_id', $source->id)->count());
                $this->assertSame(0, (int) WalletTransaction::query()->whereIn('user_id', [$source->id, $target->id])->where('type', 'account_merge')->sum('amount_vnd'));
                $held = Withdrawal::query()->whereIn('user_id', [$source->id, $target->id])->where('status', 'pending')->sum('amount_vnd');
                $this->assertSame(160000, $source->available_balance + $target->available_balance + (int) $held);
                if ($competitor === 'merge') {
                    $this->assertSame(['completed', 'completed'], array_column($results, 'status'));
                    $this->assertTrue($merged);
                    $this->assertSame(160000, $target->available_balance);
                } elseif ($competitor === 'report') {
                    $this->assertSame('imported', $results[1]['status']);
                    $this->assertSame(7000, $source->pending_balance + $target->pending_balance);
                    $this->assertSame($merged ? $target->id : $source->id, CashbackOrder::query()->where('order_id', 'RACE-'.$source->id)->value('user_id'));
                } else {
                    $this->assertNotSame($merged, (int) $held === 60000);
                }
            }
        } finally {
            if ($createdUserIds !== []) {
                DB::table('attribution_aliases')->whereIn('source_user_id', $createdUserIds)->orWhereIn('canonical_user_id', $createdUserIds)->delete();
                DB::table('account_merge_requests')->whereIn('target_user_id', $createdUserIds)->orWhereIn('source_user_id', $createdUserIds)->delete();
                DB::table('member_notifications')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('member_notification_preferences')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('wallet_transactions')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('withdrawals')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('cashback_orders')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('telegram_mini_app_sessions')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('legal_acceptances')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('users')->whereIn('id', $createdUserIds)->update(['merged_into_user_id' => null]);
                DB::table('users')->whereIn('id', $createdUserIds)->delete();
            }
        }
    }

    private function race(array $actions): array
    {
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'merge-race-'.Str::uuid();
        $processes = [];
        $db = config('database.connections.'.config('database.default'));
        try {
            foreach ($actions as $action) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/account-merge-worker.php')], base_path(), [
                    'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
                    'DB_CONNECTION' => config('database.default'), 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
                    'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'DB_URL' => '',
                    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
                ], json_encode([...$action, 'barrier' => $barrier], JSON_THROW_ON_ERROR), 30);
                $process->start();
                $processes[] = $process;
            }
            foreach ($processes as $process) {
                $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'READY')), 'Worker did not reach barrier.');
            }
            touch($barrier);
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), 'Merge race worker failed: '.mb_substr($process->getErrorOutput(), 0, 500));
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, 32, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }
            if (is_file($barrier)) {
                unlink($barrier);
            }
        }
    }
}

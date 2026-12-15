<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\SecurityEmailDelivery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TelegramPayoutConcurrencyTest extends TestCase
{
    private static function isDisposableMariaDb(): bool
    {
        $database = (string) DB::connection()->getDatabaseName();

        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            && $database !== 'shopee_aff_web'
            && (bool) preg_match('/^[a-z0-9_]+_test(?:_tmp)?$/i', $database);
    }

    public function test_concurrent_requests_with_same_and_different_keys(): void
    {
        if (env('RUN_T04_RACE_TESTS') !== '1' || ! self::isDisposableMariaDb()) {
            $this->markTestSkipped('Requires opt-in isolated MariaDB fixture.');
        }

        Artisan::call('migrate', ['--force' => true]);
        config(['services.telegram.mini_app_enabled' => true, 'services.telegram.financial_writes_enabled' => true, 'services.telegram.bot_token' => '123456:race-fixture', 'cache.default' => 'array', 'queue.default' => 'sync']);
        AppSetting::current(true)->update(['first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000, 'bank_cooldown_hours' => 0]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $createdUserIds = [];
        try {
            foreach ([true, false] as $sameKey) {
                $code = '';
                $this->mock(SecurityEmailDelivery::class, function ($mock) use (&$code): void {
                    $mock->shouldReceive('send')->andReturnUsing(function ($email, $purpose, $otp) use (&$code): void {
                        $code = $otp;
                    });
                });
                $user = User::factory()->acceptedTerms()->create(['telegram_id' => random_int(900000000, 999999999), 'available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE RACE']);
                $createdUserIds[] = $user->id;
                $fields = ['auth_date' => (string) now()->timestamp, 'query_id' => (string) Str::uuid(), 'user' => json_encode(['id' => $user->telegram_id, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR)];
                ksort($fields);
                $pairs = [];
                foreach ($fields as $key => $value) {
                    $pairs[] = $key.'='.$value;
                }
                $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:race-fixture', 'WebAppData', true));
                $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
                $first = $this->draft($token, $code);
                $second = $first;
                if (! $sameKey) {
                    $this->travel(61)->seconds();
                    $second = $this->draft($token, $code);
                    $this->travelBack();
                }
                $responses = $this->race($token, [$first, $second]);
                $statuses = array_column($responses, 'status');
                sort($statuses);
                $this->assertSame($sameKey ? [200, 200] : [200, 409], $statuses);
                if ($sameKey) {
                    $this->assertSame($responses[0]['data']['id'], $responses[1]['data']['id']);
                }
                $this->assertSame(1, Withdrawal::query()->where('user_id', $user->id)->count());
                $this->assertSame(1, WalletTransaction::query()->where('user_id', $user->id)->where('type', 'withdrawal_hold')->count());
                $this->assertSame(40000, $user->fresh()->available_balance);
                $this->assertSame(1, WithdrawalOtpChallenge::query()->where('user_id', $user->id)->whereNotNull('consumed_at')->count());
            }
        } finally {
            if ($createdUserIds !== []) {
                DB::table('member_notifications')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('member_notification_preferences')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('wallet_transactions')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('withdrawals')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('withdrawal_otp_challenges')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('telegram_mini_app_sessions')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('legal_acceptances')->whereIn('user_id', $createdUserIds)->delete();
                DB::table('users')->whereIn('id', $createdUserIds)->delete();
            }
        }
    }

    private function draft(string $token, string &$code): array
    {
        $preview = $this->withToken($token)->postJson('/api/telegram/mini-app/payout/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $this->postJson('/api/telegram/mini-app/payout/otp', ['confirmation' => $preview['confirmation']])->assertOk();

        return ['confirmation' => $preview['confirmation'], 'otp' => $code];
    }

    private function race(string $token, array $bodies): array
    {
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'shopee-race-'.Str::uuid();
        $processes = [];
        $db = config('database.connections.'.config('database.default'));
        try {
            foreach ($bodies as $body) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/telegram-payout-worker.php')], base_path(), [
                    'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
                    'DB_CONNECTION' => config('database.default'), 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
                    'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'DB_URL' => '',
                    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
                    'TELEGRAM_BOT_TOKEN' => '123456:race-fixture',
                ], json_encode(['barrier' => $barrier, 'token' => $token, 'body' => $body], JSON_THROW_ON_ERROR), 30);
                $process->start();
                $processes[] = $process;
            }
            foreach ($processes as $process) {
                $ready = $process->waitUntil(fn ($type, $output) => str_contains($output, 'READY'));
                $this->assertTrue($ready, 'Worker did not reach barrier. Exit: '.($process->getExitCode() ?? 'running').' Output: '.mb_substr($process->getOutput().' '.$process->getErrorOutput(), 0, 1200));
            }
            touch($barrier);
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), 'Race worker failed.');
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

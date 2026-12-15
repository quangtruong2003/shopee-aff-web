<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\AccountMergeService;
use App\Services\LedgerIntegrity;
use App\Services\SecurityEmailDelivery;
use App\Services\ShopeeAffiliateService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TelegramConcurrencyHardeningTest extends TestCase
{
    private const BOT_TOKEN = '123456:concurrency-fixture';

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<string> */
    private array $createdBotKeys = [];

    /** @var list<string> */
    private array $createdLaunchHashes = [];

    /** @var list<int> */
    private array $createdAffiliateAccountIds = [];

    private static function isDisposableMariaDb(): bool
    {
        $database = (string) DB::connection()->getDatabaseName();

        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            && $database !== 'shopee_aff_web'
            && (bool) preg_match('/^[a-z0-9_]+_test(?:_tmp)?$/i', $database);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (env('RUN_CONCURRENCY_TESTS') !== '1' || ! self::isDisposableMariaDb()) {
            $this->markTestSkipped('Requires opt-in disposable MariaDB fixture (RUN_CONCURRENCY_TESTS=1).');
        }

        Artisan::call('migrate', ['--force' => true]);
        config([
            'services.telegram.mini_app_enabled' => true,
            'services.telegram.financial_writes_enabled' => true,
            'services.telegram.account_merge_enabled' => true,
            'services.telegram.outbox_enabled' => true,
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
        ]);
        AppSetting::current(true)->update([
            'default_cashback_rate' => 70,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 1000,
            'auto_unlock_completed' => false,
            'bank_cooldown_hours' => 0,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]])]);
    }

    protected function tearDown(): void
    {
        try {
            if (self::isDisposableMariaDb()) {
                if ($this->createdUserIds !== []) {
                    $ids = array_values(array_unique($this->createdUserIds));
                    DB::table('attribution_aliases')->whereIn('source_user_id', $ids)->orWhereIn('canonical_user_id', $ids)->delete();
                    DB::table('account_merge_requests')->whereIn('target_user_id', $ids)->orWhereIn('source_user_id', $ids)->delete();
                    DB::table('member_notifications')->whereIn('user_id', $ids)->delete();
                    DB::table('member_notification_preferences')->whereIn('user_id', $ids)->delete();
                    DB::table('member_risk_events')->whereIn('user_id', $ids)->delete();
                    DB::table('wallet_transactions')->whereIn('user_id', $ids)->delete();
                    DB::table('withdrawals')->whereIn('user_id', $ids)->delete();
                    DB::table('cashback_orders')->whereIn('user_id', $ids)->delete();
                    DB::table('converted_links')->whereIn('user_id', $ids)->delete();
                    DB::table('withdrawal_otp_challenges')->whereIn('user_id', $ids)->delete();
                    DB::table('mini_app_security_codes')->whereIn('user_id', $ids)->delete();
                    DB::table('telegram_mini_app_sessions')->whereIn('user_id', $ids)->delete();
                    DB::table('legal_acceptances')->whereIn('user_id', $ids)->delete();
                    DB::table('users')->whereIn('id', $ids)->update(['merged_into_user_id' => null]);
                    DB::table('users')->whereIn('id', $ids)->delete();
                }
                if ($this->createdBotKeys !== []) {
                    $updateIds = DB::table('telegram_updates')->whereIn('bot_key', $this->createdBotKeys)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                    if ($updateIds !== []) {
                        foreach (DB::table('jobs')->where('queue', 'interactions')->get(['id', 'payload']) as $job) {
                            $decoded = json_decode((string) $job->payload, true);
                            $command = is_array($decoded) ? ($decoded['data']['command'] ?? '') : '';
                            if (is_string($command) && preg_match('/"inboxId";i:(\d+);/', $command, $m) === 1 && in_array((int) $m[1], $updateIds, true)) {
                                DB::table('jobs')->where('id', $job->id)->delete();
                            }
                        }
                    }
                    DB::table('telegram_updates')->whereIn('bot_key', $this->createdBotKeys)->delete();
                }
                if ($this->createdLaunchHashes !== []) {
                    DB::table('telegram_mini_app_launches')->whereIn('launch_hash', $this->createdLaunchHashes)->delete();
                }
                if ($this->createdAffiliateAccountIds !== []) {
                    DB::table('affiliate_accounts')->whereIn('id', $this->createdAffiliateAccountIds)->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_01_concurrent_create_withdrawal_vs_reject_withdrawal_has_no_deadlock_l1(): void
    {
        $admin = $this->createUser(['is_admin' => true]);
        $user = $this->createUser(['bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE RACE']);
        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($user, 'admin_adjust', 'available', 150000);
        $w1 = $wallet->createWithdrawal($user, 50000);

        $results = $this->race([
            ['action' => 'reject_withdrawal', 'withdrawal_id' => $w1->id, 'admin_id' => $admin->id],
            ['action' => 'create_withdrawal', 'user_id' => $user->id, 'amount_vnd' => 50000],
        ]);

        $this->assertSame('ok', $results[0]['status']);
        $this->assertContains($results[1]['status'], ['ok', 'conflict']);
        $this->assertSame(Withdrawal::STATUS_REJECTED, $w1->fresh()->status);

        $pendingHeld = (int) Withdrawal::query()->where('user_id', $user->id)->where('status', Withdrawal::STATUS_PENDING)->sum('amount_vnd');
        $this->assertSame(150000, $user->fresh()->available_balance + $pendingHeld);
        $this->assertTrue(app(LedgerIntegrity::class)->matches($user->fresh()));
    }

    public function test_02_concurrent_admin_approve_vs_reject_withdrawal_is_mutually_exclusive(): void
    {
        $admin1 = $this->createUser(['is_admin' => true]);
        $admin2 = $this->createUser(['is_admin' => true]);
        $user = $this->createUser(['bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE RACE']);
        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($user, 'admin_adjust', 'available', 100000);
        $w1 = $wallet->createWithdrawal($user, 50000);

        $results = $this->race([
            ['action' => 'approve_withdrawal', 'withdrawal_id' => $w1->id, 'admin_id' => $admin1->id],
            ['action' => 'reject_withdrawal', 'withdrawal_id' => $w1->id, 'admin_id' => $admin2->id],
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame(['conflict', 'ok'], $statuses);

        $w1->refresh();
        $user->refresh();
        $refunds = WalletTransaction::query()->where('user_id', $user->id)->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)->count();
        if ($w1->status === Withdrawal::STATUS_PAID) {
            $this->assertSame(0, $refunds);
            $this->assertSame(50000, $user->available_balance);
        } else {
            $this->assertSame(Withdrawal::STATUS_REJECTED, $w1->status);
            $this->assertSame(1, $refunds);
            $this->assertSame(100000, $user->available_balance);
        }
        $this->assertTrue(app(LedgerIntegrity::class)->matches($user));
    }

    public function test_03_concurrent_create_withdrawal_vs_save_bank_never_mismatches_bank_details(): void
    {
        AppSetting::current(true)->update(['bank_cooldown_hours' => 24]);

        $codes = [];
        $this->mock(SecurityEmailDelivery::class, function ($mock) use (&$codes): void {
            $mock->shouldReceive('send')->andReturnUsing(function ($email, $purpose, $otp) use (&$codes): void {
                $codes[$purpose] = $otp;
            });
        });

        $user = $this->createUser([
            'telegram_id' => random_int(820000000, 829999999),
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        app(WalletService::class)->recordLedgerEntry($user, 'admin_adjust', 'available', 100000);

        $token = $this->launchMiniApp($user);
        $preview = $this->withToken($token)->postJson('/api/telegram/mini-app/payout/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $this->postJson('/api/telegram/mini-app/payout/otp', ['confirmation' => $preview['confirmation']])->assertOk();
        $withdrawOtp = $codes['rút tiền'];

        $bankPayload = [
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ];
        $bankChallenge = $this->postJson('/api/telegram/mini-app/payout/bank/send', $bankPayload)->assertOk()->json('challenge');
        $bankOtp = $codes['thay đổi ngân hàng'];

        $results = $this->race([
            [
                'action' => 'http_post',
                'uri' => '/api/telegram/mini-app/payout/confirm',
                'token' => $token,
                'body' => ['confirmation' => $preview['confirmation'], 'otp' => $withdrawOtp],
            ],
            [
                'action' => 'http_post',
                'uri' => '/api/telegram/mini-app/payout/bank/save',
                'token' => $token,
                'body' => [...$bankPayload, 'challenge' => $bankChallenge, 'otp' => $bankOtp],
            ],
        ]);

        $this->assertContains($results[0]['http_status'], [200, 409]);
        $this->assertContains($results[1]['http_status'], [200, 409, 422]);

        $withdrawals = Withdrawal::query()->where('user_id', $user->id)->get();
        $this->assertLessThanOrEqual(1, $withdrawals->count());
        if ($withdrawals->count() === 1) {
            // Any created withdrawal must carry the original bound VCB account, never the newly rotated MB account.
            $this->assertSame('VCB', $withdrawals->first()->bank_code);
            $this->assertSame('1234567890', $withdrawals->first()->bank_account_number);
            $this->assertSame(40000, $user->fresh()->available_balance);
        } else {
            $this->assertSame(100000, $user->fresh()->available_balance);
        }
        $this->assertTrue(app(LedgerIntegrity::class)->matches($user->fresh()));
    }

    public function test_04_concurrent_account_merge_vs_unlock_existing_order_has_no_deadlock_l2(): void
    {
        $admin = $this->createUser(['is_admin' => true]);
        $source = $this->createUser([
            'telegram_id' => random_int(830000000, 839999999),
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
        ]);
        $target = $this->createUser(['telegram_id' => null]);

        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($source, 'admin_adjust', 'available', 60000);
        $wallet->recordLedgerEntry($target, 'admin_adjust', 'available', 100000);

        $order = CashbackOrder::create([
            'unique_item_key' => 'RACE-L2-'.$source->id.'-'.Str::random(6),
            'user_id' => $source->id,
            'order_id' => 'ORD-L2-'.$source->id,
            'item_id' => '200',
            'item_name' => 'Existing Ready Order',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 21429,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 15000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ]);
        $wallet->addPending($source, 15000, $order);

        $webSession = hash('sha256', 'l2-web-'.$target->id);
        $miniSession = hash('sha256', 'l2-mini-'.$source->id);
        $miniId = DB::table('telegram_mini_app_sessions')->insertGetId([
            'user_id' => $source->id,
            'telegram_id' => $source->telegram_id,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addMinutes(30),
            'created_at' => now(),
        ]);

        $mergeService = app(AccountMergeService::class);
        $start = $mergeService->start($target, $webSession);
        $mergeService->claim($source, $start['code'], $miniSession, $miniId);
        $mergeService->sourceConfirm($source, $start['id'], $miniSession, $miniId);

        $results = $this->race([
            ['action' => 'merge_confirm', 'target_id' => $target->id, 'merge_id' => $start['id'], 'session' => $webSession],
            ['action' => 'unlock_order', 'order_id' => $order->id, 'admin_id' => $admin->id],
        ]);

        $this->assertContains($results[0]['status'], ['ok', 'conflict']);
        $this->assertSame('ok', $results[1]['status']);

        $source->refresh();
        $target->refresh();
        $total = $source->available_balance + $source->pending_balance + $target->available_balance + $target->pending_balance;
        $this->assertSame(175000, $total);
        $unlockTxCount = WalletTransaction::query()
            ->whereIn('user_id', [$source->id, $target->id])
            ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->count();
        $this->assertContains($unlockTxCount, [0, 2]);
        $this->assertTrue(app(LedgerIntegrity::class)->matches($source));
        $this->assertTrue(app(LedgerIntegrity::class)->matches($target));
    }

    public function test_05_concurrent_canonical_resolve_descending_vs_ascending_lock_has_no_deadlock_l3(): void
    {
        // Create target FIRST (lower ID) and source SECOND (higher ID) so source_id > canonical_id.
        $target = $this->createUser(['telegram_id' => null]);
        $source = $this->createUser([
            'telegram_id' => random_int(840000000, 849999999),
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
        ]);
        $this->assertGreaterThan($target->id, $source->id);

        $webSession = hash('sha256', 'l3-web-'.$target->id);
        $miniSession = hash('sha256', 'l3-mini-'.$source->id);
        $miniId = DB::table('telegram_mini_app_sessions')->insertGetId([
            'user_id' => $source->id,
            'telegram_id' => $source->telegram_id,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addMinutes(30),
            'created_at' => now(),
        ]);

        $mergeService = app(AccountMergeService::class);
        $start = $mergeService->start($target, $webSession);
        $mergeService->claim($source, $start['code'], $miniSession, $miniId);
        $mergeService->sourceConfirm($source, $start['id'], $miniSession, $miniId);
        $mergeService->confirm($target, $start['id'], $webSession);

        $results = $this->race([
            ['action' => 'canonical_resolve_loop', 'source_id' => $source->id, 'iterations' => 10],
            ['action' => 'ascending_user_lock_loop', 'user_ids' => [$target->id, $source->id], 'iterations' => 10],
        ]);

        $this->assertSame('ok', $results[0]['status']);
        $this->assertSame('ok', $results[1]['status']);
        $this->assertSame(array_fill(0, 10, $target->id), $results[0]['resolved']);
    }

    public function test_06_concurrent_outbox_drain_across_two_workers_sends_each_notification_once(): void
    {
        $user = $this->createUser(['telegram_id' => random_int(850000000, 859999999)]);
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = DB::table('member_notifications')->insertGetId([
                'user_id' => $user->id,
                'event_key' => hash('sha256', 'outbox-race-'.$user->id.'-'.$i),
                'kind' => 'bank_changed',
                'body' => 'Thông báo thử nghiệm đồng thời #'.$i,
                'telegram_id' => $user->telegram_id,
                'status' => 'queued',
                'attempts' => 0,
                'next_attempt_at' => now()->subSecond(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $results = $this->race([
            ['action' => 'outbox_drain', 'limit' => 15],
            ['action' => 'outbox_drain', 'limit' => 15],
        ]);

        $this->assertSame('ok', $results[0]['status']);
        $this->assertSame('ok', $results[1]['status']);
        $this->assertSame(6, (int) $results[0]['sent'] + (int) $results[1]['sent']);
        $this->assertSame(6, DB::table('member_notifications')->whereIn('id', $ids)->where('status', 'delivered')->where('attempts', 1)->count());
    }

    public function test_07_concurrent_duplicate_webhook_accept_enqueues_single_update_and_job(): void
    {
        $botToken = '123456:webhook-race-'.Str::random(8);
        $botKey = hash('sha256', $botToken);
        $this->createdBotKeys[] = $botKey;
        $updateId = random_int(50000000, 59999999);
        $update = [
            'update_id' => $updateId,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 86000001, 'first_name' => 'Race'],
                'chat' => ['id' => 86000001, 'type' => 'private'],
                'text' => '/start',
            ],
        ];

        $results = $this->race([
            ['action' => 'webhook_accept', 'queue_default' => 'database', 'bot_token' => $botToken, 'update' => $update],
            ['action' => 'webhook_accept', 'queue_default' => 'database', 'bot_token' => $botToken, 'update' => $update],
        ]);

        $this->assertSame('ok', $results[0]['status']);
        $this->assertSame('ok', $results[1]['status']);

        $rows = DB::table('telegram_updates')->where('bot_key', $botKey)->where('update_id', $updateId)->get();
        $this->assertCount(1, $rows);
        $inboxId = (int) $rows->first()->id;
        $jobCount = DB::table('jobs')->where('queue', 'interactions')->get(['payload'])->filter(static function (object $job) use ($inboxId): bool {
            $decoded = json_decode((string) $job->payload, true);
            $command = is_array($decoded) ? ($decoded['data']['command'] ?? '') : '';

            return is_string($command) && str_contains($command, '"inboxId";i:'.$inboxId.';');
        })->count();
        $this->assertSame(1, $jobCount);
    }

    public function test_08_concurrent_mini_app_init_data_replay_returns_one_created_and_one_conflict(): void
    {
        $telegramId = random_int(870000000, 879999999);
        $fields = [
            'auth_date' => (string) now()->timestamp,
            'query_id' => (string) Str::uuid(),
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'Replay'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $dataCheckString = implode("\n", $pairs);
        $fields['hash'] = hash_hmac('sha256', $dataCheckString, hash_hmac('sha256', self::BOT_TOKEN, 'WebAppData', true));
        $initData = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $this->createdLaunchHashes[] = hash('sha256', self::BOT_TOKEN."\0".$dataCheckString."\0".$fields['hash']);

        $results = $this->race([
            ['action' => 'http_post', 'uri' => '/api/telegram/mini-app/session', 'body' => ['init_data' => $initData]],
            ['action' => 'http_post', 'uri' => '/api/telegram/mini-app/session', 'body' => ['init_data' => $initData]],
        ]);

        $user = User::query()->where('telegram_id', $telegramId)->first();
        if ($user !== null) {
            $this->createdUserIds[] = $user->id;
        }

        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $this->assertSame(1, User::query()->where('telegram_id', $telegramId)->count());
        $this->assertSame(1, DB::table('telegram_mini_app_sessions')->where('telegram_id', $telegramId)->count());
    }

    public function test_09_real_two_os_process_telegram_poll_lock_contention(): void
    {
        $lockPath = storage_path('app/private/telegram-poll.lock');
        $releaseFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'poll-release-'.Str::uuid();
        $holder = $this->startWorker([
            'action' => 'hold_poll_lock',
            'lock_path' => $lockPath,
            'release_file' => $releaseFile,
        ]);

        try {
            $ready = $holder->waitUntil(static fn ($type, $output): bool => str_contains($output, 'READY'));
            $this->assertTrue($ready, 'Poll lock holder did not reach READY: '.$holder->getErrorOutput());

            $contender = $this->startWorker(['action' => 'run_poll_once']);
            try {
                $contender->wait();
                $this->assertTrue($contender->isSuccessful(), 'Poll contender failed: '.$contender->getErrorOutput());
                $lines = explode("\n", trim($contender->getOutput()));
                $result = json_decode(end($lines), true, 32, JSON_THROW_ON_ERROR);
                $this->assertSame(1, $result['exit']);
                $this->assertStringContainsString('Một tiến trình polling đang hoạt động.', $result['output']);
                $this->assertSame(0, $result['http_sent']);
            } finally {
                $contender->stop(1);
            }
        } finally {
            touch($releaseFile);
            $holder->wait();
            $holder->stop(1);
            @unlink($releaseFile);
            @unlink($lockPath);
        }
    }

    public function test_10_concurrent_six_wrong_otp_attempts_never_exceed_lockout_limit(): void
    {
        $correctOtp = '';
        $this->mock(SecurityEmailDelivery::class, function ($mock) use (&$correctOtp): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($email, $purpose, $otp) use (&$correctOtp): void {
                $correctOtp = $otp;
            });
        });

        $user = $this->createUser([
            'telegram_id' => random_int(880000000, 889999999),
            'bank_code' => 'VCB',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
        app(WalletService::class)->recordLedgerEntry($user, 'admin_adjust', 'available', 100000);

        $token = $this->launchMiniApp($user);
        $preview = $this->withToken($token)->postJson('/api/telegram/mini-app/payout/preview', ['amount_vnd' => 60000])->assertOk()->json();
        $this->postJson('/api/telegram/mini-app/payout/otp', ['confirmation' => $preview['confirmation']])->assertOk();
        $wrongOtp = $correctOtp === '000000' ? '000001' : '000000';

        $actions = array_fill(0, 6, [
            'action' => 'http_post',
            'uri' => '/api/telegram/mini-app/payout/confirm',
            'token' => $token,
            'body' => ['confirmation' => $preview['confirmation'], 'otp' => $wrongOtp],
        ]);
        $results = $this->race($actions);

        $this->assertSame(array_fill(0, 6, 409), array_column($results, 'http_status'));
        $challenge = WithdrawalOtpChallenge::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(5, $challenge->attempts);
        $this->assertNull($challenge->consumed_at);
        $this->assertSame(0, Withdrawal::query()->where('user_id', $user->id)->count());

        // Even the real OTP must now fail closed because attempts reached MAX_ATTEMPTS = 5.
        $this->withToken($token)->postJson('/api/telegram/mini-app/payout/confirm', [
            'confirmation' => $preview['confirmation'],
            'otp' => $correctOtp,
        ])->assertConflict();
        $this->assertSame(100000, $user->fresh()->available_balance);
    }

    public function test_11_concurrent_duplicate_report_import_and_unlock_vs_clawback_conserve_ledger(): void
    {
        $admin = $this->createUser(['is_admin' => true]);
        $user = $this->createUser();
        $affiliate = AffiliateAccount::create([
            'name' => 'Race Affiliate '.Str::random(6),
            'affiliate_id' => '173'.random_int(10000000, 99999999),
            'is_active' => true,
        ]);
        $this->createdAffiliateAccountIds[] = $affiliate->id;
        $link = app(ShopeeAffiliateService::class)->convertForUser('https://shopee.vn/product/100/200', $user)['converted_link'];
        $orderCode = 'IMP-RACE-'.$user->id;

        $csvCompleted = $this->writeCsv($orderCode, 'Completed', 10000, $user->attribution_code, $link->attribution_code);
        $csvCancelled = $this->writeCsv($orderCode, 'Cancelled', 0, $user->attribution_code, $link->attribution_code);

        try {
            // Part A: Duplicate concurrent imports of the same Completed CSV -> single order, single 7,000 pending credit.
            $dupResults = $this->race([
                ['action' => 'report_import', 'path' => $csvCompleted],
                ['action' => 'report_import', 'path' => $csvCompleted],
            ]);
            $this->assertSame(['ok', 'ok'], array_column($dupResults, 'status'));
            $order = CashbackOrder::query()->where('order_id', $orderCode)->sole();
            $this->assertSame(7000, $user->fresh()->pending_balance);
            $this->assertSame(0, $user->fresh()->available_balance);
            $this->assertTrue(app(LedgerIntegrity::class)->matches($user->fresh()));

            // Part B: Concurrent unlockOrder vs Cancelled (clawback) import -> zero deadlock, zero residual balance.
            $raceResults = $this->race([
                ['action' => 'report_import', 'path' => $csvCancelled],
                ['action' => 'unlock_order', 'order_id' => $order->id, 'admin_id' => $admin->id],
            ]);
            $this->assertSame(['ok', 'ok'], array_column($raceResults, 'status'));
            $user->refresh();
            $this->assertSame(0, $user->available_balance);
            $this->assertSame(0, $user->pending_balance);
            $this->assertTrue(app(LedgerIntegrity::class)->matches($user));
        } finally {
            @unlink($csvCompleted);
            @unlink($csvCancelled);
        }
    }

    private function createUser(array $overrides = []): User
    {
        $user = User::factory()->acceptedTerms()->create($overrides);
        $this->createdUserIds[] = $user->id;

        return $user;
    }

    private function launchMiniApp(User $user): string
    {
        $fields = [
            'auth_date' => (string) now()->timestamp,
            'query_id' => (string) Str::uuid(),
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $dataCheckString = implode("\n", $pairs);
        $fields['hash'] = hash_hmac('sha256', $dataCheckString, hash_hmac('sha256', self::BOT_TOKEN, 'WebAppData', true));
        $this->createdLaunchHashes[] = hash('sha256', self::BOT_TOKEN."\0".$dataCheckString."\0".$fields['hash']);

        return $this->postJson('/api/telegram/mini-app/session', [
            'init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
        ])->assertCreated()->json('token');
    }

    private function writeCsv(string $orderCode, string $status, int $commission, string $sub1, string $sub4): string
    {
        $path = tempnam(sys_get_temp_dir(), 'shopee-race-csv-');
        $file = fopen($path, 'wb');
        fputcsv($file, ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Affiliate Commission', 'Sub_id1', 'Sub_id4', 'Purchase Time'], ',', '"', '');
        fputcsv($file, [$orderCode, '200', 'Race Item', $status, 100000, $commission, $sub1, $sub4, '2026-12-14 10:00:00'], ',', '"', '');
        fclose($file);

        return $path;
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     * @return list<array<string, mixed>>
     */
    private function race(array $actions): array
    {
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tg-concurrency-'.Str::uuid();
        $processes = [];
        try {
            foreach ($actions as $action) {
                $processes[] = $this->startWorker([...$action, 'barrier' => $barrier]);
            }
            foreach ($processes as $index => $process) {
                $ready = $process->waitUntil(static fn ($type, $output): bool => str_contains($output, 'READY'));
                $this->assertTrue($ready, "Worker #{$index} did not reach barrier. Exit: ".($process->getExitCode() ?? 'running').' Err: '.mb_substr($process->getErrorOutput(), 0, 1200));
            }
            touch($barrier);
            $results = [];
            foreach ($processes as $index => $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), "Worker #{$index} failed. Out: ".mb_substr($process->getOutput(), 0, 600).' Err: '.mb_substr($process->getErrorOutput(), 0, 1200));
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, 32, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }
            if (is_file($barrier)) {
                @unlink($barrier);
            }
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function startWorker(array $payload): Process
    {
        $db = config('database.connections.'.config('database.default'));
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/telegram-concurrency-worker.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'APP_KEY' => (string) config('app.key'),
                'APP_DEBUG' => 'false',
                'DB_CONNECTION' => (string) config('database.default'),
                'DB_HOST' => (string) $db['host'],
                'DB_PORT' => (string) $db['port'],
                'DB_DATABASE' => (string) $db['database'],
                'DB_USERNAME' => (string) $db['username'],
                'DB_PASSWORD' => (string) $db['password'],
                'DB_URL' => '',
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => (string) ($payload['queue_default'] ?? 'sync'),
                'MAIL_MAILER' => 'array',
                'TELEGRAM_BOT_TOKEN' => (string) ($payload['bot_token'] ?? self::BOT_TOKEN),
            ],
            json_encode($payload, JSON_THROW_ON_ERROR),
            45,
        );
        $process->start();

        return $process;
    }
}

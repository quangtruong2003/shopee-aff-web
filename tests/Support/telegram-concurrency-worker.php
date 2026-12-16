<?php

// Multi-process MariaDB concurrency test worker; never run against a production database.

use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AccountMergeService;
use App\Services\CanonicalAccount;
use App\Services\MemberNotificationOutbox;
use App\Services\ShopeeReportImportService;
use App\Services\TelegramUpdateInbox;
use App\Services\WalletService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$databaseName = (string) config('database.connections.'.config('database.default').'.database');
if (! $app->environment('testing') || $databaseName === 'shopee_aff_web' || ! preg_match('/^[a-z0-9_]+_test(?:_tmp)?$/i', $databaseName)) {
    fwrite(STDERR, "Refused non-disposable database: {$databaseName}\n");
    exit(2);
}

$data = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);

config([
    'services.telegram.mini_app_enabled' => true,
    'services.telegram.financial_writes_enabled' => true,
    'services.telegram.account_merge_enabled' => true,
    'services.telegram.outbox_enabled' => true,
    'services.telegram.bot_token' => $data['bot_token'] ?? '123456:concurrency-fixture',
    'cache.default' => 'array',
    'queue.default' => $data['queue_default'] ?? 'sync',
    'queue.connections.database.connection' => null,
    'queue.connections.database.after_commit' => false,
    'mail.default' => 'array',
]);

Http::preventStrayRequests();
Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]])]);

// Poll lock holder does not use the start barrier: it holds the lock until release_file appears.
if (($data['action'] ?? '') === 'hold_poll_lock') {
    $lockPath = (string) $data['lock_path'];
    $lockDir = dirname($lockPath);
    if (! is_dir($lockDir)) {
        mkdir($lockDir, 0755, true);
    }
    $handle = fopen($lockPath, 'c');
    if (! is_resource($handle) || ! flock($handle, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Failed to acquire poll lock.\n");
        exit(4);
    }
    echo "READY\n";
    flush();
    $deadline = microtime(true) + 20;
    while (! is_file($data['release_file'])) {
        if (microtime(true) > $deadline) {
            break;
        }
        usleep(10000);
        clearstatcache(true, $data['release_file']);
    }
    flock($handle, LOCK_UN);
    fclose($handle);
    echo json_encode(['status' => 'released'], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

echo "READY\n";
flush();

if (! empty($data['barrier'])) {
    $deadline = microtime(true) + 20;
    while (! is_file($data['barrier'])) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "Barrier timeout.\n");
            exit(3);
        }
        usleep(10000);
        clearstatcache(true, $data['barrier']);
    }
}

try {
    $result = match ($data['action']) {
        'create_withdrawal' => [
            'status' => 'ok',
            'withdrawal_id' => app(WalletService::class)->createWithdrawal(
                (int) $data['user_id'],
                (int) $data['amount_vnd'],
                $data['bank_code'] ?? 'VCB',
                $data['bank_account_number'] ?? '1234567890',
                $data['bank_account_name'] ?? 'FIXTURE RACE',
                $data['confirmation'] ?? null,
                authorize: static fn () => null,
            )->id,
        ],
        'approve_withdrawal' => [
            'status' => 'ok',
            'withdrawal_status' => app(WalletService::class)->approveWithdrawal(
                Withdrawal::findOrFail((int) $data['withdrawal_id']),
                User::findOrFail((int) $data['admin_id']),
                'Duyệt đồng thời',
            )->status,
        ],
        'reject_withdrawal' => [
            'status' => 'ok',
            'withdrawal_status' => app(WalletService::class)->rejectWithdrawal(
                Withdrawal::findOrFail((int) $data['withdrawal_id']),
                User::findOrFail((int) $data['admin_id']),
                'Từ chối đồng thời',
            )->status,
        ],
        'http_post' => (static function () use ($kernel, $data): array {
            $server = [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
            ];
            if (! empty($data['token'])) {
                $server['HTTP_AUTHORIZATION'] = 'Bearer '.$data['token'];
            }
            $request = Request::create(
                (string) $data['uri'],
                'POST',
                [],
                [],
                [],
                $server,
                json_encode($data['body'], JSON_THROW_ON_ERROR),
            );
            $response = $kernel->handle($request);
            $payload = [
                'status' => 'http',
                'http_status' => $response->getStatusCode(),
                'data' => json_decode($response->getContent(), true),
            ];
            $kernel->terminate($request, $response);

            return $payload;
        })(),
        'merge_confirm' => [
            'status' => 'ok',
            'result' => app(AccountMergeService::class)->confirm(
                User::findOrFail((int) $data['target_id']),
                (string) $data['merge_id'],
                (string) $data['session'],
            ),
        ],
        'unlock_order' => [
            'status' => 'ok',
            'unlocked' => app(WalletService::class)->unlockOrder(
                CashbackOrder::findOrFail((int) $data['order_id']),
                User::findOrFail((int) $data['admin_id']),
                notifyTelegram: false,
            ),
        ],
        'canonical_resolve_loop' => (static function () use ($data): array {
            $resolved = [];
            for ($i = 0; $i < (int) ($data['iterations'] ?? 8); $i++) {
                $resolved[] = DB::transaction(static function () use ($data): int {
                    $source = User::findOrFail((int) $data['source_id']);

                    return CanonicalAccount::resolve($source, lock: true)->id;
                }, 1);
            }

            return ['status' => 'ok', 'resolved' => $resolved];
        })(),
        'ascending_user_lock_loop' => (static function () use ($data): array {
            $lockedSets = [];
            for ($i = 0; $i < (int) ($data['iterations'] ?? 8); $i++) {
                $lockedSets[] = DB::transaction(static function () use ($data): array {
                    return User::query()
                        ->whereIn('id', $data['user_ids'])
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->pluck('id')
                        ->map(static fn ($id): int => (int) $id)
                        ->all();
                }, 1);
            }

            return ['status' => 'ok', 'locked_sets' => $lockedSets];
        })(),
        'outbox_drain' => (static function () use ($data): array {
            app(MemberNotificationOutbox::class)->drain((int) ($data['limit'] ?? 15));

            return ['status' => 'ok', 'sent' => count(Http::recorded())];
        })(),
        'webhook_accept' => (static function () use ($data): array {
            app(TelegramUpdateInbox::class)->accept($data['update'], (string) ($data['bot_token'] ?? '123456:concurrency-fixture'));

            return ['status' => 'ok'];
        })(),
        'run_poll_once' => (static function (): array {
            $exit = Artisan::call('telegram:poll', ['--once' => true]);

            return [
                'status' => 'ok',
                'exit' => $exit,
                'output' => trim(Artisan::output()),
                'http_sent' => count(Http::recorded()),
            ];
        })(),
        'report_import' => [
            'status' => 'ok',
            'delta' => app(ShopeeReportImportService::class)->commit((string) $data['path'], null, 'concurrency.csv')->total_delta_vnd,
        ],
    };

    echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
} catch (DomainException|HttpExceptionInterface $e) {
    echo json_encode([
        'status' => 'conflict',
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage()."\n");
    echo json_encode([
        'status' => 'error',
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n";
    exit(1);
}

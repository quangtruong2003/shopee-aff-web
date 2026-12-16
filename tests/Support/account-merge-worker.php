<?php

// Independent processes against a disposable MariaDB test database only.
use App\Models\User;
use App\Services\AccountMergeService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->instance('request', Request::create('/'));
$app->make(Kernel::class)->bootstrap();
$databaseName = (string) config('database.connections.'.config('database.default').'.database');
if (! $app->environment('testing') || $databaseName === 'shopee_aff_web' || ! preg_match('/^[a-z0-9_]+_test(?:_tmp)?$/i', $databaseName)) {
    exit(2);
}
config(['cache.default' => 'array', 'queue.default' => 'sync', 'services.telegram.account_merge_enabled' => true]);
Http::preventStrayRequests();
Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
$data = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
echo "READY\n";
flush();
$deadline = microtime(true) + 15;
while (! is_file($data['barrier'])) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(10000);
    clearstatcache(true, $data['barrier']);
}
try {
    $result = match ($data['action']) {
        'merge' => app(AccountMergeService::class)->confirm(User::findOrFail($data['target']), $data['id'], $data['session']),
        'report' => ['status' => 'imported', 'delta' => app(ShopeeReportImportService::class)->commit($data['path'], null, 'fixture.csv')->total_delta_vnd],
        'withdrawal' => ['status' => app(WalletService::class)->createWithdrawal($data['target'], 60000, 'VCB', '1234567890', 'FIXTURE', $data['confirmation'], authorize: static fn () => null)->status],
    };
    echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
} catch (DomainException|HttpExceptionInterface $e) {
    echo json_encode(['status' => 'conflict'], JSON_THROW_ON_ERROR)."\n";
}

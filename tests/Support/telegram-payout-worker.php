<?php

// Isolated MariaDB test worker; never run against a production database.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing') || ! in_array(config('database.connections.'.config('database.default').'.database'), ['shopee_t04_test', 'shopee_test'], true)) {
    exit(2);
}
config(['services.telegram.mini_app_enabled' => true, 'services.telegram.financial_writes_enabled' => true, 'cache.default' => 'array', 'queue.default' => 'sync']);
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
$request = Request::create('/api/telegram/mini-app/payout/confirm', 'POST', [], [], [], [
    'HTTP_AUTHORIZATION' => 'Bearer '.$data['token'],
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
], json_encode($data['body'], JSON_THROW_ON_ERROR));
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR)."\n";
$kernel->terminate($request, $response);

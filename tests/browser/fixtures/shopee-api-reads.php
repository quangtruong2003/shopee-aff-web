<?php

use App\Services\ShopeePortalApiClient;

// Explicit browser-only fixture. The client below never constructs a real transport.
$fixtureDatabase = (string) getenv('DB_DATABASE');
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isFixtureClient = in_array($remoteAddress, ['127.0.0.1', '::1'], true)
    || preg_match('/\A2001:db8:0:0:(?:[0-9a-f]{4}:){3}[0-9a-f]{4}\z/', $remoteAddress) === 1;
if (
    getenv('APP_ENV') !== 'testing'
    || ! $isFixtureClient
    || getenv('DB_CONNECTION') !== 'sqlite'
    || basename($fixtureDatabase) !== 'smoke.sqlite'
    || ! str_starts_with(basename(dirname($fixtureDatabase)), 'shopee-browser-')
    || ($_SERVER['HTTP_X_BROWSER_SHOPEE_API_FIXTURE'] ?? '') !== 'report-feed-read-v1'
) {
    throw new RuntimeException('Refusing report/feed fixture outside the disposable browser harness.');
}

$api = Mockery::mock(ShopeePortalApiClient::class);
$api->shouldReceive('available')->andReturn(false);
$api->shouldReceive('workerAvailable')->andReturn(false);
$calls = 0;
$oneCall = function () use (&$calls): void {
    if (++$calls !== 1) {
        throw new RuntimeException('Unexpected duplicate report/feed query in the browser fixture.');
    }
};

$api->shouldReceive('conversionReport')->andReturnUsing(function (array $params) use ($oneCall): array {
    $oneCall();
    if (($params['page_num'] ?? null) !== 1 || ($params['page_size'] ?? null) !== 20) {
        throw new RuntimeException('Unexpected conversion pagination in fixture.');
    }
    $from = $params['from'] ?? '';
    $to = $params['to'] ?? '';
    if ($from > $to) {
        throw new RuntimeException('Invalid conversion dates reached the fixture provider.');
    }
    if ($from === '2026-01-04') {
        return ['ok' => false, 'status' => 'access_refused'];
    }
    $rows = match ($from) {
        '2026-01-01' => [['orderId' => 'fixture-order-alpha', 'status' => 'confirmed', 'commission' => 1500]],
        '2026-01-02' => [['orderId' => 'fixture-order-beta', 'status' => 'pending', 'commission' => 2700]],
        '2026-01-03' => [],
        default => throw new RuntimeException('Unexpected conversion period in fixture.'),
    };

    return ['ok' => true, 'status' => 'fixture', 'data' => ['list' => $rows, 'total_count' => count($rows)]];
});
$api->shouldReceive('validatedReport')->andReturnUsing(function (array $params) use ($oneCall): array {
    $oneCall();
    if (($params['from'] ?? null) !== '2026-01-02' || ($params['to'] ?? null) !== '2026-01-05' || ($params['page_num'] ?? null) !== 1 || ($params['page_size'] ?? null) !== 20) {
        throw new RuntimeException('Unexpected validated period in fixture.');
    }
    $rows = [['validationId' => 'fixture-validation-beta', 'settlementAmount' => 2500]];

    return ['ok' => true, 'status' => 'fixture', 'data' => ['list' => $rows, 'total_count' => 1]];
});
$api->shouldReceive('listItemFeeds')->andReturnUsing(function (array $params) use ($oneCall): array {
    $oneCall();
    if (($params['page_size'] ?? null) !== 20) {
        throw new RuntimeException('Unexpected product feed size in fixture.');
    }
    $page = $params['page_num'] ?? 0;
    if ($page === 4) {
        return ['ok' => false, 'status' => 'access_refused'];
    }
    $rows = match ($page) {
        1 => [['feedId' => 'fixture-feed-alpha', 'name' => 'Bộ dữ liệu Alpha', 'itemCount' => 10]],
        2 => [['feedId' => 'fixture-feed-beta', 'name' => 'Bộ dữ liệu Beta', 'itemCount' => 20]],
        3 => [],
        default => throw new RuntimeException('Unexpected product feed page in fixture.'),
    };

    return ['ok' => true, 'status' => 'fixture', 'data' => ['list' => $rows, 'total_count' => count($rows)]];
});
$api->shouldReceive('getItemFeedData')->andReturnUsing(function (string $id) use ($oneCall): array {
    $oneCall();
    if ($id === 'fixture_ERROR') {
        return ['ok' => false, 'status' => 'access_refused'];
    }
    $links = match ($id) {
        'fixture_ALPHA' => ['https://example.test/data/alpha.csv'],
        'fixture_BETA' => ['https://example.test/data/beta.csv'],
        'fixture_EMPTY' => [],
        default => throw new RuntimeException('Unexpected feed ID in fixture.'),
    };

    return ['ok' => true, 'status' => 'fixture', 'links' => $links, 'amount' => count($links)];
});
app()->instance(ShopeePortalApiClient::class, $api);

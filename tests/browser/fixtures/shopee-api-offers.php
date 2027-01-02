<?php

use App\Services\ShopeePortalApiClient;

// Browser-only fixture. Refuse the explicit fixture marker unless the local disposable DB is in use.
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
    || ($_SERVER['HTTP_X_BROWSER_SHOPEE_API_FIXTURE'] ?? '') !== 'offers-read-v1'
) {
    throw new RuntimeException('Refusing offer fixture outside the disposable browser harness.');
}

$api = Mockery::mock(ShopeePortalApiClient::class);
$api->shouldReceive('available')->andReturn(false);
$api->shouldReceive('workerAvailable')->andReturn(false);
$calls = 0;
$api->shouldReceive('productOffers')->andReturnUsing(function (array $params) use (&$calls): array {
    if (++$calls !== 1) {
        throw new RuntimeException('Unexpected duplicate offer query in the browser fixture.');
    }
    $keyword = $params['keyword'] ?? '';
    if ($keyword === 'fixture-offer-source-error') {
        return ['ok' => false, 'status' => 'access_refused'];
    }
    $items = match ($keyword) {
        'fixture-offer-alpha' => [['name' => 'Sản phẩm kiểm thử Alpha', 'shop_name' => 'Nhà bán mẫu', 'item_id' => '2001', 'shop_id' => '4001', 'price_vnd' => 123000, 'commission_rate' => 2.5, 'link' => 'https://example.test/alpha']],
        'fixture-offer-beta' => [['name' => 'Sản phẩm kiểm thử Beta', 'shop_name' => 'Nhà bán mẫu', 'item_id' => '2002', 'shop_id' => '4001', 'price_vnd' => 456000, 'commission_rate' => 3.5, 'link' => 'https://example.test/beta']],
        'fixture-offer-empty' => [],
        default => throw new RuntimeException('Unexpected keyword in the offer browser fixture.'),
    };

    return ['ok' => true, 'status' => 'fixture', 'items' => $items, 'page' => 1, 'limit' => 20, 'has_next_page' => false];
});
app()->instance(ShopeePortalApiClient::class, $api);

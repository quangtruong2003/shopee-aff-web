<?php

use App\Services\AddLiveTagClient;
use Illuminate\Support\Facades\Http;

// Refuse the explicit browser marker unless the disposable SQLite DB and loopback harness are in use.
// Ordinary browser tests and all production requests keep their normal service wiring.
$fixtureDatabase = (string) getenv('DB_DATABASE');
if (getenv('APP_ENV') !== 'testing'
    || getenv('V2_FIXTURE') !== '1'
    || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || getenv('DB_CONNECTION') !== 'sqlite'
    || basename($fixtureDatabase) !== 'smoke.sqlite'
    || ! str_starts_with(basename(dirname($fixtureDatabase)), 'shopee-browser-')
    || ! hash_equals('pending-slots-v1', $_SERVER['HTTP_X_BROWSER_ADDLIVETAG_FIXTURE'] ?? '')) {
    throw new RuntimeException('Refusing AddLiveTag fixture outside the disposable browser harness.');
}

Http::preventStrayRequests();
app()->bind(AddLiveTagClient::class, function () {
    $client = Mockery::mock(AddLiveTagClient::class);
    $client->shouldReceive('sourceCooldownRemainingSeconds')->andReturn(0);
    $client->shouldReceive('searchMarket')->andReturnUsing(function (string $keyword): array {
        if (! in_array($keyword, ['fixture-alpha', 'fixture-bravo', 'fixture-empty', 'fixture-error'], true)) {
            throw new RuntimeException('Unexpected market query in AddLiveTag browser fixture.');
        }
        if ($keyword === 'fixture-error') {
            return ['ok' => false, 'error' => 'Không tải được dữ liệu thử.'];
        }
        $empty = $keyword === 'fixture-empty';

        return [
            'ok' => true, 'query' => ['raw' => $keyword],
            'market' => ['totalProducts' => (int) ! $empty, 'totalShops' => (int) ! $empty,
                'sellThroughRate' => 0.5, 'totalRevenue' => 160000, 'totalSold' => 4, 'avgPrice' => 40000,
                'minPrice' => 40000, 'maxPrice' => 41000, 'avgCommissionRate' => 0.025,
                'maxCommissionRate' => 0.065, 'hhi' => 0.2, 'blueOceanScore' => 48],
            'last30Days' => ['totalRevenue' => 120000, 'totalSold' => 3, 'coverage' => 0.5],
            'products' => $empty ? [] : [[
                'productName' => 'Thị trường '.$keyword, 'shopName' => 'Gian hàng thử', 'price' => 40000,
                'commissionRate' => 0.035, 'sold7d' => 1, 'sold30d' => 3, 'growth' => 1.24,
                'revenue30d' => 120000, 'productLink' => 'https://example.test/fixture-market',
            ]],
        ];
    });
    $client->shouldReceive('suggestLiveCart')->andReturnUsing(function (array $filters): array {
        $keyword = $filters['q'];
        if (! in_array($keyword, ['fixture-alpha', 'fixture-bravo', 'fixture-empty', 'fixture-error'], true)) {
            throw new RuntimeException('Unexpected Live query in AddLiveTag browser fixture.');
        }
        if ($keyword === 'fixture-error') {
            return ['ok' => false, 'error' => 'Không tải được dữ liệu thử.'];
        }
        $empty = $keyword === 'fixture-empty';

        return [
            'ok' => true, 'count' => (int) ! $empty, 'shops' => (int) ! $empty, 'poolSize' => 15,
            'dataAsOf' => '01/01/2027 04:30',
            'chunks' => $empty ? [] : [['https://example.test/fixture-live']],
            'items' => $empty ? [] : [[
                'name' => 'Giỏ Live '.$keyword, 'itemId' => '81001', 'price' => 60000,
                'commissionRate' => 0.055, 'estCommission' => 3300, 'sold7d' => 2, 'sold30d' => 8,
                'score' => 74.2, 'link' => 'https://example.test/fixture-live',
            ]],
        ];
    });
    $client->shouldReceive('getProductDataBatch')->andReturnUsing(function (array $items): array {
        $input = (string) $items[0];
        if (! in_array($input, ['81001', '81002', '81003', '81004', '81012'], true)) {
            throw new RuntimeException('Unexpected batch input in AddLiveTag browser fixture.');
        }
        if ($input === '81004') {
            return ['ok' => false, 'error' => 'Không tải được dữ liệu thử.'];
        }
        $empty = $input === '81003';
        $stale = in_array($input, ['81001', '81002'], true);

        return [
            'ok' => true, 'requested' => 1, 'returned' => (int) ! $empty,
            'summary' => ['fromCache' => (int) ! $empty, 'fromApi' => 0, 'stale' => (int) $stale,
                'skipped' => 0, 'notFound' => (int) $empty, 'invalid' => 0],
            'limits' => ['apiRemaining' => 20, 'dbRemaining' => 100],
            'products' => $empty ? [] : [[
                'input' => $input, 'item_id' => $stale ? '81012' : $input, 'status' => $stale ? 'stale' : 'success',
                'aff_link' => $input === '81012' ? null : 'https://example.test/fixture-batch',
                'product' => ['product_name' => 'Lô thử '.$input, 'product_price_vnd' => 80000,
                    'estimated_commission_rate' => 3.6, 'estimated_commission_vnd' => 2880, 'cat_name' => 'Mẫu'],
            ]],
        ];
    });

    return $client;
});

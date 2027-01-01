<?php

use App\Services\ShopeeCommissionInspectionService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

if (getenv('APP_ENV') !== 'testing') {
    http_response_code(404);

    return;
}

// The disposable V2 harness can model separate clients while preserving real rate limits.
$fixtureClient = $_SERVER['HTTP_X_BROWSER_FIXTURE_CLIENT'] ?? '';
if (getenv('V2_FIXTURE') === '1'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    && preg_match('/\A2001:db8:0:0:(?:[0-9a-f]{4}:){3}[0-9a-f]{4}\z/', $fixtureClient) === 1) {
    $_SERVER['REMOTE_ADDR'] = $fixtureClient;
}

$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($root.'/public'.$path)) {
    return false;
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

$app->booted(function (): void {
    if (getenv('V2_FIXTURE') === '1') {
        Route::middleware('web')->get('/__fixture/console-grant', function () {
            abort_unless(auth('admin')->check(), 403);
            session(['shopee_console_until' => now()->addMinutes(15)->timestamp]);

            return redirect('/admin/shopee-worker-console');
        });
    }

    if (($_SERVER['HTTP_X_BROWSER_SHOPEE_API_FIXTURE'] ?? '') === 'offers-read-v1') {
        require __DIR__.'/fixtures/shopee-api-offers.php';
    }

    if (($_SERVER['HTTP_X_BROWSER_SHOPEE_API_FIXTURE'] ?? '') === 'report-feed-read-v1') {
        require __DIR__.'/fixtures/shopee-api-reads.php';
    }

    if (getenv('APP_ENV') === 'testing'
        && getenv('V2_FIXTURE') === '1'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && hash_equals('pending-slots-v1', $_SERVER['HTTP_X_BROWSER_ADDLIVETAG_FIXTURE'] ?? '')) {
        require __DIR__.'/addlivetag-pending-fixture.php';
    }

    Http::fake([
        'https://api.telegram.org/bot123456:browser-fixture-token/sendMessage' => Http::response(['ok' => true]),
        'http://127.0.0.1:8766/health' => Http::response(['ok' => false, 'status' => 'idle']),
        'http://127.0.0.1:8767/health' => Http::response(['ok' => false, 'status' => 'idle']),
    ]);
    // Browser tests exercise the real panel, Livewire action and access checks without any account session or portal traffic.
    app()->bind(ShopeeCommissionInspectionService::class, function () {
        $service = Mockery::mock(ShopeeCommissionInspectionService::class);
        $service->shouldReceive('inspect')->andReturnUsing(function (string $input): array {
            $item = match ($input) {
                'https://shopee.vn/product/123456789/45364504028' => '45364504028',
                'https://shopee.vn/product/123456789/45364504029' => '45364504029',
                'https://shopee.vn/product/123456789/45364504030' => '45364504030',
                'https://shopee.vn/product/123456789/45364504031' => '45364504031',
                'https://shopee.vn/product/123456789/45364504032' => '45364504032',
                default => throw new RuntimeException('Unexpected product in browser commission fixture.'),
            };
            $result = [
                'status' => 'unavailable', 'reason' => 'access_refused', 'reason_stage' => 'direct', 'source' => null,
                'product_name' => 'Sản phẩm kiểm thử '.$item, 'shop_id' => '123456789', 'item_id' => $item,
                'price_vnd' => null, 'platform_rate_percent' => null, 'platform_amount_vnd' => null,
                'seller_rate_percent' => null, 'seller_amount_vnd' => null, 'cap_vnd' => null,
                'total_rate_percent' => null, 'total_commission_vnd' => null, 'cashback_rate_percent' => 70,
                'cashback_vnd' => null, 'retained_vnd' => null, 'is_capped' => null,
                'checked_at' => '30/12/2026 22:30:00', 'affiliate_masked' => '••••0149', 'cache_hit' => false,
            ];

            return match ($item) {
                '45364504028' => array_replace($result, [
                    'status' => 'verified', 'reason' => null, 'reason_stage' => null, 'source' => 'portal_cookie',
                    'price_vnd' => 2000000, 'platform_rate_percent' => 2.5, 'platform_amount_vnd' => 40000,
                    'seller_rate_percent' => 5, 'seller_amount_vnd' => 100000, 'cap_vnd' => 40000,
                    'total_rate_percent' => 7.5, 'total_commission_vnd' => 140000,
                    'cashback_vnd' => 98000, 'retained_vnd' => 42000, 'is_capped' => true,
                ]),
                '45364504031' => array_replace($result, [
                    'status' => 'verified', 'reason' => null, 'reason_stage' => null, 'source' => 'lg_worker', 'cache_hit' => true,
                    'price_vnd' => 335000, 'platform_rate_percent' => 2.5, 'platform_amount_vnd' => 8375,
                    'seller_rate_percent' => 0, 'seller_amount_vnd' => 0, 'cap_vnd' => 40000,
                    'total_rate_percent' => 2.5, 'total_commission_vnd' => 8375,
                    'cashback_vnd' => 5862, 'retained_vnd' => 2513, 'is_capped' => false,
                ]),
                '45364504029' => array_replace($result, [
                    'status' => 'reference', 'reason' => 'verification_required', 'reason_stage' => 'direct', 'source' => 'data_api', 'cache_hit' => false,
                    'price_vnd' => 335000, 'total_commission_vnd' => 8375,
                ]),
                '45364504032' => array_replace($result, [
                    'status' => 'reference', 'reason' => 'negative_cache', 'reason_stage' => 'lookup', 'source' => 'data_api', 'cache_hit' => true,
                    'price_vnd' => 339000, 'total_commission_vnd' => 8475,
                ]),
                default => $result,
            };
        });

        return $service;
    });
    Socialite::extend('google', function (): GoogleProvider {
        $provider = Socialite::buildProvider(GoogleProvider::class, config('services.google'));
        $identity = json_encode(['sub' => 'browser-google-member-'.request('code'), 'name' => 'Browser member', 'email_verified' => true], JSON_THROW_ON_ERROR);
        $provider->setHttpClient(new Client(['handler' => new MockHandler([
            new Response(200, [], '{"access_token":"browser-oauth-access-token","expires_in":60}'),
            new Response(200, [], $identity),
        ])]));

        return $provider;
    });
});

$app->handleRequest(Request::capture());

<?php

use App\Services\OtpCodeGenerator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

if (getenv('APP_ENV') !== 'testing') {
    http_response_code(404);

    return;
}

$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($root.'/public'.$path)) {
    return false;
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

$app->booted(function () use ($app): void {
    $app->singleton(OtpCodeGenerator::class, static fn (): OtpCodeGenerator => new class extends OtpCodeGenerator
    {
        public function generate(): string
        {
            return '123456';
        }
    });
    Http::fake(['https://api.telegram.org/bot123456:browser-fixture-token/sendMessage' => Http::response(['ok' => true])]);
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

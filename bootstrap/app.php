<?php

use App\Http\Controllers\SeoController;
use App\Http\Middleware\ApplySeoHeaders;
use App\Http\Middleware\RejectMergedAccount;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        $middleware->encryptCookies(except: ['seo_analytics_optout']);
        $middleware->append(ApplySeoHeaders::class);
        $middleware->web(append: [RejectMergedAccount::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'app_password',
            'init_data',
            'bank_account_number',
            'bank_account_name',
            'confirmation',
            'confirmation_password',
            'credential',
            'otp',
            'token',
            'privacy_message',
            'merge_code',
            'current_password',
            'message',
            'evidence',
            'telegram_bot_token',
            'telegram_webhook_secret',
            'google_client_secret',
            'shopee_open_api_secret',
            'shopee_data_api_key',
            'accesstrade_api_token',
            'seo_openrouter_key',
        ]);
        $exceptions->render(fn (NotFoundHttpException $exception, Request $request) => app(SeoController::class)->redirectMissing($request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

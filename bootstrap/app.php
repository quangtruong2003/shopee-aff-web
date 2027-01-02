<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\SeoController;
use App\Http\Middleware\ApplySeoHeaders;
use App\Http\Middleware\CaptureReferralAttribution;
use App\Http\Middleware\EnforceSessionEpoch;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            Route::get('/up', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
        $middleware->encryptCookies(except: ['seo_analytics_optout', 'shopee_admin_page_size']);
        $middleware->append(ApplySeoHeaders::class);
        $middleware->web(append: [
            CaptureReferralAttribution::class,
            EnforceSessionEpoch::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['bank_account_number', 'bank_account_name', 'confirmation', 'confirmation_password', 'credential', 'otp', 'token', 'privacy_message']);
        $exceptions->render(fn (NotFoundHttpException $exception, Request $request) => app(SeoController::class)->redirectMissing($request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

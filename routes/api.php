<?php

use App\Http\Controllers\ShopeeWorkerPairController;
use App\Http\Controllers\TelegramMiniAppController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\RequireTelegramMiniAppSession;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:120,1,telegram-webhook')
    ->name('api.telegram.webhook');

Route::prefix('telegram/mini-app')->name('api.telegram.mini-app.')->group(function (): void {
    Route::post('/session', [TelegramMiniAppController::class, 'launch'])->middleware('throttle:20,1,telegram-mini-launch')->name('launch');
    Route::middleware(RequireTelegramMiniAppSession::class)->group(function (): void {
        Route::prefix('shopping')->name('shopping.')->group(base_path('routes/shopping.php'));
        Route::get('/account', [TelegramMiniAppController::class, 'account'])->middleware('throttle:90,1,telegram-mini-account')->name('account');
        Route::get('/terms', [TelegramMiniAppController::class, 'terms'])->middleware('throttle:30,1,telegram-mini-terms')->name('terms');
        Route::post('/terms', [TelegramMiniAppController::class, 'acceptTerms'])->middleware('throttle:10,1,telegram-mini-accept')->name('accept');
        Route::delete('/session', [TelegramMiniAppController::class, 'revoke'])->middleware('throttle:20,1,telegram-mini-revoke')->name('revoke');
    });
});

Route::post('/shopee-worker/pair', ShopeeWorkerPairController::class)
    ->middleware('throttle:10,1,shopee-worker-pair')->name('api.shopee-worker.pair');

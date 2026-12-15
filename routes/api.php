<?php

use App\Http\Controllers\AccountMergeController;
use App\Http\Controllers\ShopeeWorkerPairController;
use App\Http\Controllers\TelegramFinanceController;
use App\Http\Controllers\TelegramMiniAppController;
use App\Http\Controllers\TelegramPayoutController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\RequireTelegramMiniAppSession;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:120,1,telegram-webhook')
    ->name('api.telegram.webhook');

Route::prefix('telegram/mini-app')->name('api.telegram.mini-app.')->group(function (): void {
    Route::post('/session', [TelegramMiniAppController::class, 'launch'])->middleware('throttle:20,1,telegram-mini-launch')->name('launch');
    Route::middleware(RequireTelegramMiniAppSession::class)->group(function (): void {
        Route::prefix('member')->group(base_path('routes/member-operations.php'));
        Route::prefix('shopping')->name('shopping.')->group(base_path('routes/shopping.php'));
        Route::prefix('finance')->name('finance.')->middleware('throttle:90,1,telegram-finance')->group(function (): void {
            Route::get('/wallet', [TelegramFinanceController::class, 'wallet'])->name('wallet');
            Route::get('/orders', [TelegramFinanceController::class, 'orders'])->name('orders');
            Route::get('/orders/detail', [TelegramFinanceController::class, 'order'])->name('order');
            Route::get('/ledger', [TelegramFinanceController::class, 'ledger'])->name('ledger');
            Route::get('/ledger/{id}', [TelegramFinanceController::class, 'transaction'])->where('id', '[1-9][0-9]{0,17}')->name('transaction');
            Route::get('/withdrawals/{id}', [TelegramFinanceController::class, 'withdrawal'])->where('id', '[1-9][0-9]{0,17}')->name('withdrawal');
        });
        Route::prefix('payout')->name('payout.')->middleware('throttle:30,1,telegram-payout')->group(function (): void {
            Route::get('/info', [TelegramPayoutController::class, 'info']);
            Route::post('/email/send', [TelegramPayoutController::class, 'sendEmail']);
            Route::post('/email/verify', [TelegramPayoutController::class, 'verifyEmail']);
            Route::post('/bank/send', [TelegramPayoutController::class, 'sendBank']);
            Route::post('/bank/save', [TelegramPayoutController::class, 'saveBank']);
            Route::post('/preview', [TelegramPayoutController::class, 'preview']);
            Route::post('/otp', [TelegramPayoutController::class, 'sendWithdrawalOtp']);
            Route::post('/confirm', [TelegramPayoutController::class, 'withdraw']);
            Route::get('/status', [TelegramPayoutController::class, 'status']);
        });
        Route::prefix('merge')->middleware('throttle:15,1,account-merge-mini')->group(function (): void {
            Route::post('/claim', [AccountMergeController::class, 'claim']);
            Route::post('/{id}/confirm', [AccountMergeController::class, 'sourceConfirm'])->whereUuid('id');
            Route::delete('/{id}', [AccountMergeController::class, 'miniCancel'])->whereUuid('id');
        });
        Route::get('/sessions', [AccountMergeController::class, 'sessions'])->middleware('throttle:30,1,mini-session-list');
        Route::delete('/sessions/{id}', [AccountMergeController::class, 'revokeSession'])->where('id', '[1-9][0-9]{0,17}')->middleware('throttle:15,1,mini-session-revoke');
        Route::delete('/sessions', [AccountMergeController::class, 'revokeAll'])->middleware('throttle:5,1,mini-session-revoke-all');
        Route::get('/account', [TelegramMiniAppController::class, 'account'])->middleware('throttle:90,1,telegram-mini-account')->name('account');
        Route::get('/terms', [TelegramMiniAppController::class, 'terms'])->middleware('throttle:30,1,telegram-mini-terms')->name('terms');
        Route::post('/terms', [TelegramMiniAppController::class, 'acceptTerms'])->middleware('throttle:10,1,telegram-mini-accept')->name('accept');
        Route::delete('/session', [TelegramMiniAppController::class, 'revoke'])->middleware('throttle:20,1,telegram-mini-revoke')->name('revoke');
    });
});

Route::post('/shopee-worker/pair', ShopeeWorkerPairController::class)
    ->middleware('throttle:10,1,shopee-worker-pair')->name('api.shopee-worker.pair');

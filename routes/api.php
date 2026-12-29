<?php

use App\Http\Controllers\Api\ShopeeShortlinkApiController;
use App\Http\Controllers\ShopeeWorkerPairController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:120,1,telegram-webhook')
    ->name('api.telegram.webhook');

Route::post('/shopee-worker/pair', ShopeeWorkerPairController::class)
    ->middleware('throttle:10,1,shopee-worker-pair')->name('api.shopee-worker.pair');

Route::post('/v1/shopee/short-links', [ShopeeShortlinkApiController::class, 'generate'])
    ->middleware('throttle:60,1,shopee-shortlink-api')
    ->name('api.shopee.short-links');

Route::post('/v1/shopee/short-links/refresh', [ShopeeShortlinkApiController::class, 'refresh'])
    ->middleware('throttle:10,1,shopee-shortlink-api-refresh')
    ->name('api.shopee.short-links.refresh');

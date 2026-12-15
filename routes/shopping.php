<?php

use App\Http\Controllers\ShoppingController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:mini-app-shopping')->group(function (): void {
    Route::post('/convert', [ShoppingController::class, 'convert'])->name('convert');
    Route::post('/bulk', [ShoppingController::class, 'bulk'])->name('bulk');
    Route::delete('/bulk/{batchId}', [ShoppingController::class, 'cancelBulk'])->whereUuid('batchId')->name('bulk.cancel');
    Route::post('/bulk/{batchId}/cancel', [ShoppingController::class, 'cancelBulk'])->whereUuid('batchId')->name('bulk.cancel.post');
    Route::get('/history', [ShoppingController::class, 'history'])->name('history');
    Route::get('/favorites', [ShoppingController::class, 'favorites'])->name('favorites');
    Route::put('/favorites/{link}', [ShoppingController::class, 'saveFavorite'])->whereNumber('link')->name('saveFavorite');
    Route::delete('/favorites/{link}', [ShoppingController::class, 'removeFavorite'])->whereNumber('link')->name('removeFavorite');
    Route::put('/favorites/{link}/price-alert', [ShoppingController::class, 'priceAlert'])->whereNumber('link')->name('priceAlert');
    Route::get('/deals', [ShoppingController::class, 'deals'])->name('deals');
    Route::get('/vouchers', [ShoppingController::class, 'vouchers'])->name('vouchers');
    Route::get('/price/{item}', [ShoppingController::class, 'price'])->where('item', '[0-9]{5,20}')->name('price');
});

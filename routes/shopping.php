<?php

use App\Http\Controllers\ShoppingController;
use Illuminate\Support\Facades\Route;

Route::post('/convert', [ShoppingController::class, 'convert'])->middleware('throttle:30,1,shopping-convert')->name('convert');
Route::post('/bulk', [ShoppingController::class, 'bulk'])->middleware('throttle:15,1,shopping-bulk')->name('bulk');
Route::get('/history', [ShoppingController::class, 'history'])->middleware('throttle:60,1,shopping-history')->name('history');
Route::get('/favorites', [ShoppingController::class, 'favorites'])->middleware('throttle:60,1,shopping-favorites')->name('favorites');
Route::put('/favorites/{link}', [ShoppingController::class, 'saveFavorite'])->whereNumber('link')->middleware('throttle:30,1,shopping-favorite-write')->name('saveFavorite');
Route::delete('/favorites/{link}', [ShoppingController::class, 'removeFavorite'])->whereNumber('link')->middleware('throttle:30,1,shopping-favorite-write')->name('removeFavorite');
Route::put('/favorites/{link}/price-alert', [ShoppingController::class, 'priceAlert'])->whereNumber('link')->middleware('throttle:30,1,shopping-alert-write')->name('priceAlert');
Route::get('/deals', [ShoppingController::class, 'deals'])->middleware('throttle:30,1,shopping-deals')->name('deals');
Route::get('/vouchers', [ShoppingController::class, 'vouchers'])->middleware('throttle:30,1,shopping-vouchers')->name('vouchers');
Route::get('/price/{item}', [ShoppingController::class, 'price'])->where('item', '[0-9]{5,20}')->middleware('throttle:30,1,shopping-price')->name('price');

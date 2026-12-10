<?php

use App\Http\Controllers\ProductApiController;
use App\Http\Middleware\RequireApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('product', [ProductApiController::class, 'show'])->middleware(RequireApiKey::class.':read');
    Route::post('products/ingest', [ProductApiController::class, 'ingest'])->middleware(RequireApiKey::class.':ingest');
    Route::post('products/import-csv', [ProductApiController::class, 'import'])->middleware(RequireApiKey::class.':admin');
});

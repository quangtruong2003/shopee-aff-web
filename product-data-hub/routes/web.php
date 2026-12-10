<?php

use App\Http\Controllers\AdminController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');
Route::prefix('admin')->group(function (): void {
    Route::view('login', 'admin.login')->middleware('guest')->name('login');
    Route::post('login', [AdminController::class, 'login'])->middleware(['guest', 'throttle:6,1'])->name('admin.login');

    Route::middleware('auth')->name('admin.')->group(function (): void {
        Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::post('logout', [AdminController::class, 'logout'])->name('logout');
        Route::get('products', [AdminController::class, 'products'])->name('products');
        Route::post('products/import', [AdminController::class, 'import'])->name('products.import');
        Route::get('products/{product}/edit', [AdminController::class, 'editProduct'])->name('products.edit');
        Route::put('products/{product}', [AdminController::class, 'updateProduct'])->name('products.update');
        Route::get('keys', [AdminController::class, 'keys'])->name('keys');
        Route::post('keys', [AdminController::class, 'createKey'])->name('keys.create');
        Route::patch('keys/{key}', [AdminController::class, 'updateKey'])->name('keys.update');
        Route::get('settings', [AdminController::class, 'settings'])->name('settings');
        Route::put('settings', [AdminController::class, 'updateSettings'])->name('settings.update');
        Route::post('settings/test', [AdminController::class, 'testConnection'])->name('settings.test');
    });
});

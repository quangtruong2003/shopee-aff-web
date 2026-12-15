<?php

use App\Http\Controllers\MemberOperationsController;
use Illuminate\Support\Facades\Route;

Route::get('/inbox', [MemberOperationsController::class, 'inbox'])->middleware('throttle:mini-app-read');
Route::put('/inbox/{id}/read', [MemberOperationsController::class, 'read'])->whereNumber('id')->middleware('throttle:mini-app-read');
Route::get('/preferences', [MemberOperationsController::class, 'preferences'])->middleware('throttle:mini-app-read');
Route::put('/preferences', [MemberOperationsController::class, 'savePreferences'])->middleware('throttle:mini-app-sensitive');
Route::get('/support', [MemberOperationsController::class, 'support'])->middleware('throttle:mini-app-read');
Route::post('/support', [MemberOperationsController::class, 'submitSupport'])->middleware('throttle:mini-app-sensitive');
Route::post('/support/{reference}/reply', [MemberOperationsController::class, 'replySupport'])->whereUuid('reference')->middleware('throttle:mini-app-sensitive');
Route::get('/privacy', [MemberOperationsController::class, 'privacy'])->middleware('throttle:mini-app-read');
Route::post('/privacy', [MemberOperationsController::class, 'submitPrivacy'])->middleware('throttle:mini-app-sensitive');
Route::get('/privacy/export/{format}', [MemberOperationsController::class, 'exportPrivacy'])
    ->whereIn('format', ['json', 'csv', 'orders', 'wallet', 'withdrawals'])
    ->middleware('throttle:mini-app-sensitive');

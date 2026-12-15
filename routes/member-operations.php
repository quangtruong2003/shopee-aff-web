<?php

use App\Http\Controllers\MemberOperationsController;
use Illuminate\Support\Facades\Route;

Route::get('/inbox', [MemberOperationsController::class, 'inbox'])->middleware('throttle:60,1,member-inbox');
Route::put('/inbox/{id}/read', [MemberOperationsController::class, 'read'])->whereNumber('id')->middleware('throttle:60,1,member-inbox-read');
Route::get('/preferences', [MemberOperationsController::class, 'preferences'])->middleware('throttle:30,1,member-preferences');
Route::put('/preferences', [MemberOperationsController::class, 'savePreferences'])->middleware('throttle:10,1,member-preferences-save');
Route::get('/support', [MemberOperationsController::class, 'support'])->middleware('throttle:30,1,member-support');
Route::post('/support', [MemberOperationsController::class, 'submitSupport'])->middleware('throttle:5,1,member-support-submit');
Route::get('/privacy', [MemberOperationsController::class, 'privacy'])->middleware('throttle:30,1,member-privacy');
Route::post('/privacy', [MemberOperationsController::class, 'submitPrivacy'])->middleware('throttle:5,1,member-privacy-submit');

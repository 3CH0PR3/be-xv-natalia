<?php

use App\Http\Controllers\Api\V1\ProfileController;
use Illuminate\Support\Facades\Route;

/*
|-------------------------------------------------------------
| APIs - GUEST PROFILES
|-------------------------------------------------------------
*/
Route::get('/profiles', [ProfileController::class, 'index']);
Route::get('/profile', [ProfileController::class, 'myProfile'])->middleware('device.lock');
Route::get('/profile/reactions', [ProfileController::class, 'myReactions'])->middleware('device.lock');
Route::post('/profile', [ProfileController::class, 'update'])->middleware(['device.lock', 'throttle:api.memories.interactions']);
Route::get('/profile/{id}/avatar', [ProfileController::class, 'avatar']);
Route::get('/profile/{id}/cover', [ProfileController::class, 'cover']);
Route::get('/profile/{id}/reactions', [ProfileController::class, 'reactions']);
Route::get('/profile/{id}', [ProfileController::class, 'show']);

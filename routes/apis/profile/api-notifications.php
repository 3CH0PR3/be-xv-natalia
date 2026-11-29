<?php

use App\Http\Controllers\Api\V1\NotificationController;
use Illuminate\Support\Facades\Route;

/*
|-------------------------------------------------------------
| APIs - GUEST NOTIFICATIONS
|-------------------------------------------------------------
*/
Route::get('/notifications', [NotificationController::class, 'index'])->middleware('device.lock');
Route::post('/notifications/read', [NotificationController::class, 'markAllRead'])->middleware('device.lock');
Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('device.lock');

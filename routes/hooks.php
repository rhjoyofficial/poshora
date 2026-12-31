<?php

use App\Modules\Couriers\Http\DoorController;
use App\Modules\Inbox\Http\MetaDoorController;
use Illuminate\Support\Facades\Route;

Route::post('/hooks/courier/{door}', DoorController::class)->where('door', '[0-9a-f]{40}')->name('courier.door');
Route::get('/hooks/meta', [MetaDoorController::class, 'greet'])->name('inbox.greet');
Route::post('/hooks/meta', [MetaDoorController::class, 'hear'])->name('inbox.hear');

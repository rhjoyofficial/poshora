<?php

use App\Modules\Couriers\Http\DoorController;
use Illuminate\Support\Facades\Route;

Route::post('/hooks/courier/{door}', DoorController::class)->where('door', '[0-9a-f]{40}')->name('courier.door');

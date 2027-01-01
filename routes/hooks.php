<?php

use App\Modules\Calls\Http\CallDoorController;
use App\Modules\Couriers\Http\DoorController;
use App\Modules\Inbox\Http\MetaDoorController;
use App\Modules\Payments\Http\PhoneDoorController;
use App\Modules\Woo\Http\WooDoorController;
use Illuminate\Support\Facades\Route;

Route::post('/hooks/courier/{door}', DoorController::class)->where('door', '[0-9a-f]{40}')->name('courier.door');
Route::get('/hooks/meta', [MetaDoorController::class, 'greet'])->name('inbox.greet');
Route::post('/hooks/meta', [MetaDoorController::class, 'hear'])->name('inbox.hear');
// The telephone company with the numbers of the shops.
Route::post('/hooks/calls', CallDoorController::class)->name('calls.door');
// The WooCommerce shop of a seller: first its keys, once, then news about orders.
Route::post('/hooks/woo/keys/{word}', [WooDoorController::class, 'keys'])->where('word', '[0-9a-f]{64}')->name('woo.keys');
Route::post('/hooks/woo/{door}', [WooDoorController::class, 'hear'])->where('door', '[0-9a-f]{40}')->name('woo.door');
// The phone of a shop that tells which money came.
Route::post('/hooks/pay-phone/join', [PhoneDoorController::class, 'join'])->middleware('throttle:codes')->name('pay-phone.join');
Route::post('/hooks/pay-phone', [PhoneDoorController::class, 'hear'])->name('pay-phone.hear');
Route::post('/hooks/pay-phone/leave', [PhoneDoorController::class, 'leave'])->name('pay-phone.leave');

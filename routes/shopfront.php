<?php

use App\Modules\Shopfront\Http\ShopfrontController;
use Illuminate\Support\Facades\Route;

// Pages for buyers. No session and no admin cookie here.
Route::get('/', [ShopfrontController::class, 'home']);
Route::fallback(fn () => abort(404));

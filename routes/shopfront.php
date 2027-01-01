<?php

use App\Modules\Bookings\Http\BookController;
use App\Modules\News\Http\NewsController;
use App\Modules\Payments\Http\BuyerPayController;
use App\Modules\Payments\Http\SendController;
use App\Modules\Returns\Http\AskController;
use App\Modules\Reviews\Http\WriteController;
use App\Modules\Shopfront\Http\BasketController;
use App\Modules\Shopfront\Http\CheckoutController;
use App\Modules\Shopfront\Http\InFrame;
use App\Modules\Shopfront\Http\SellsHere;
use App\Modules\Shopfront\Http\ShopfrontController;
use App\Modules\Shopfront\Http\ShopIsOpen;
use App\Modules\Shopfront\Http\ToolController;
use Illuminate\Support\Facades\Route;

// Pages for buyers. No session and no admin cookie here.
Route::get('/robots.txt', [ShopfrontController::class, 'robots']);
Route::get('/preview', [ShopfrontController::class, 'preview']);
Route::post('/preview/end', [ShopfrontController::class, 'endPreview']);
Route::post('/language', [ShopfrontController::class, 'language']);
// A buyer can follow an order also while the shop is paused.
Route::get('/o/{token}', [CheckoutController::class, 'track'])->where('token', '[0-9a-f]{32}');
Route::get('/o/{token}/return', [AskController::class, 'show'])->where('token', '[0-9a-f]{32}');
Route::post('/o/{token}/return', [AskController::class, 'send'])->where('token', '[0-9a-f]{32}');
Route::get('/o/{token}/review/{product}', [WriteController::class, 'show'])->where(['token' => '[0-9a-f]{32}', 'product' => '[0-9]{1,18}']);
Route::post('/o/{token}/review/{product}', [WriteController::class, 'send'])->where(['token' => '[0-9a-f]{32}', 'product' => '[0-9]{1,18}']);
Route::get('/review/{review}/{which}', [WriteController::class, 'photo'])->where(['review' => '[0-9]{1,18}', 'which' => '[0-2]']);
Route::get('/o/{token}/send', [SendController::class, 'show'])->where('token', '[0-9a-f]{32}');
Route::post('/o/{token}/send', [SendController::class, 'send'])->where('token', '[0-9a-f]{32}');
Route::post('/o/{token}/pay', [BuyerPayController::class, 'begin'])->where('token', '[0-9a-f]{32}');
Route::get('/pay/{invoice}', [BuyerPayController::class, 'back'])->where('invoice', 'P[0-9A-Z]{24}');
Route::get('/practice-pay/{id}', [BuyerPayController::class, 'practice'])->where('id', 'PR[A-Za-z0-9]{20}');
Route::post('/practice-pay/{id}', [BuyerPayController::class, 'practiced'])->where('id', 'PR[A-Za-z0-9]{20}');
Route::post('/o/{token}/sms', [CheckoutController::class, 'sms'])->where('token', '[0-9a-f]{32}');

Route::get('/draft/{pass}/{address?}', [ShopfrontController::class, 'draft'])->middleware(InFrame::class)
    ->where(['pass' => '[a-z0-9.-]{1,160}', 'address' => '[a-z0-9-]{1,40}']);

// The owner tries a tool before the shop is open.
Route::get('/tool/{sign}', [ToolController::class, 'show'])->where('sign', '[0-9a-f]{32}');
Route::get('/tool-letters/{which}', [ToolController::class, 'letters'])->where('which', '[a-z]{5,7}');

Route::get('/thanks', [CheckoutController::class, 'placed']);
Route::get('/thanks/order', [CheckoutController::class, 'toOrder']);

Route::middleware(ShopIsOpen::class)->group(function () {
    Route::get('/', [ShopfrontController::class, 'home']);
    Route::get('/page/{address}', [ShopfrontController::class, 'own'])->where('address', '[a-z0-9-]{1,40}');
    Route::get('/book', [BookController::class, 'show']);
    Route::post('/book', [BookController::class, 'send']);
    Route::get('/book/done', [BookController::class, 'done']);
    Route::get('/news', [NewsController::class, 'index']);
    Route::get('/news/{post}', [NewsController::class, 'one'])->where('post', '[1-9][0-9]{0,17}');
    Route::get('/sitemap.xml', [ShopfrontController::class, 'sitemap']);

    Route::middleware(SellsHere::class)->group(function () {
        Route::get('/products', [ShopfrontController::class, 'products']);
        Route::get('/product/{id}', [ShopfrontController::class, 'product'])->where('id', '[1-9][0-9]{0,17}');
        Route::get('/offer/{slug}', [ShopfrontController::class, 'landing'])->where('slug', '[a-z0-9-]{1,60}');
        Route::get('/basket', [BasketController::class, 'show']);
        Route::post('/basket', [BasketController::class, 'add']);
        Route::post('/basket/change', [BasketController::class, 'change']);
        Route::post('/basket/tidy', [BasketController::class, 'tidy']);
        Route::get('/checkout', [CheckoutController::class, 'show']);
        Route::post('/checkout', [CheckoutController::class, 'send']);
        Route::post('/checkout/keep', [CheckoutController::class, 'keep']);
    });
});

Route::fallback(fn () => abort(404));

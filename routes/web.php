<?php

use App\Modules\Accounts\Http\GoogleController;
use App\Modules\Accounts\Http\LanguageController;
use App\Modules\Accounts\Http\SignInController;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Domains\Http\DomainController;
use App\Modules\Shops\Http\ShopController;
use App\Modules\Shops\Http\StaffController;
use App\Modules\Stock\Http\StockController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/shops');
// Not a file in public/: that would also answer for every shop.
Route::get('/robots.txt', fn () => response("User-agent: *\nDisallow:\n")->header('Content-Type', 'text/plain; charset=utf-8'));
Route::post('/language', LanguageController::class)->middleware('throttle:writes')->name('language');

Route::middleware('guest')->group(function () {
    Route::get('/sign-in', [SignInController::class, 'phone'])->name('sign-in');
    Route::get('/sign-in/code', [SignInController::class, 'code'])->name('sign-in.code');

    Route::middleware('throttle:sign-in')->group(function () {
        Route::post('/sign-in', [SignInController::class, 'send'])->name('sign-in.send');
        Route::post('/sign-in/code', [SignInController::class, 'check'])->name('sign-in.check');
        Route::get('/auth/google', [GoogleController::class, 'go'])->name('google');
        Route::get('/auth/google/back', [GoogleController::class, 'back']);
        Route::post('/auth/google/forget', [GoogleController::class, 'forget'])->name('google.forget');
    });
});

Route::middleware('auth')->group(function () {
    Route::post('/sign-out', [SignInController::class, 'out'])->name('sign-out');
    Route::get('/auth/google/join', [GoogleController::class, 'ask'])->name('google.ask');
    Route::post('/auth/google/join', [GoogleController::class, 'answer'])->middleware('throttle:writes')->name('google.answer');
    Route::get('/shops', [ShopController::class, 'index'])->name('shops');

    Route::post('/invites/{seat}', [ShopController::class, 'answer'])->where('seat', '[0-9]{1,18}')->middleware('throttle:writes')->name('invite.answer');

    Route::get('/start', [ShopController::class, 'name'])->name('start.name');
    Route::get('/start/address', [ShopController::class, 'address'])->name('start.address');
    Route::middleware('throttle:writes')->group(function () {
        Route::post('/start', [ShopController::class, 'keepName'])->name('start.keep-name');
        Route::post('/start/address', [ShopController::class, 'open'])->name('start.open');
    });

    Route::prefix('/s/{shop}')->middleware('in.shop')->group(function () {
        Route::get('/', [ShopController::class, 'today'])->name('today');

        Route::middleware('allow:domain')->group(function () {
            Route::get('/address', [DomainController::class, 'show'])->name('domain');
            Route::middleware('throttle:looks')->group(function () {
                Route::post('/address', [DomainController::class, 'add'])->name('domain.add');
                Route::post('/address/check', [DomainController::class, 'check'])->name('domain.check');
                Route::delete('/address', [DomainController::class, 'remove'])->name('domain.remove');
            });
        });

        Route::middleware('allow:products')->group(function () {
            Route::pattern('product', '[0-9]{1,18}');
            Route::pattern('variant', '[0-9]{1,18}');
            Route::get('/products', [ProductController::class, 'index'])->name('products');
            Route::get('/products/new', [ProductController::class, 'create'])->name('products.new');
            Route::get('/products/{product}', [ProductController::class, 'edit'])->name('products.edit');
            Route::get('/stock', [StockController::class, 'index'])->name('stock');
            Route::get('/stock/count', [StockController::class, 'count'])->name('stock.count');
            Route::get('/stock/{variant}', [StockController::class, 'show'])->name('stock.show');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/products', [ProductController::class, 'store'])->name('products.store');
                Route::post('/products/{product}', [ProductController::class, 'update'])->name('products.update');
                Route::post('/stock/{variant}/count', [StockController::class, 'saveCount'])->name('stock.save-count');
                Route::patch('/stock/{variant}', [StockController::class, 'warnAt'])->name('stock.warn-at');
            });
        });

        Route::middleware('allow:staff')->group(function () {
            Route::get('/staff', [StaffController::class, 'index'])->name('staff');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/staff', [StaffController::class, 'invite'])->name('staff.invite');
                Route::patch('/staff/{member}', [StaffController::class, 'change'])->where('member', '[0-9]{1,18}')->name('staff.change');
                Route::delete('/staff/{member}', [StaffController::class, 'remove'])->where('member', '[0-9]{1,18}')->name('staff.remove');
            });
        });
    });
});

// Unknown addresses pass through the same steps, so the page knows the language.
Route::fallback(fn () => abort(404));

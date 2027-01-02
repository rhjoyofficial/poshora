<?php

use App\Http\Middleware\QuietWords;
use App\Modules\Accounts\Http\GoogleController;
use App\Modules\Accounts\Http\LanguageController;
use App\Modules\Accounts\Http\SecondStepController;
use App\Modules\Accounts\Http\SecurityController;
use App\Modules\Accounts\Http\SignInController;
use App\Modules\AdMaking\Http\MadeAdController;
use App\Modules\Ads\Http\AdController;
use App\Modules\Ads\Http\CampaignController;
use App\Modules\Balance\Http\BalanceController;
use App\Modules\Beginning\Http\BeginController;
use App\Modules\Bin\Http\BinController;
use App\Modules\Bookings\Http\BookingsController;
use App\Modules\Buying\Http\PurchaseController;
use App\Modules\Buying\Http\SupplierController;
use App\Modules\Calls\Http\CallsController;
use App\Modules\Calls\Http\SoundController;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Couriers\Http\AccountController;
use App\Modules\Couriers\Http\ParcelController;
use App\Modules\Domains\Http\DomainController;
use App\Modules\Help\Http\DeskController;
use App\Modules\Help\Http\HelpController;
use App\Modules\Help\Http\LetInController;
use App\Modules\Import\Http\ImportController;
use App\Modules\Inbox\Http\InboxController;
use App\Modules\Inbox\Http\LineController;
use App\Modules\Leaving\Http\LeavingController;
use App\Modules\Messages\Http\NewsController;
use App\Modules\Messages\Http\TextController;
use App\Modules\Names\Http\NameController;
use App\Modules\News\Http\PostsController;
use App\Modules\Orders\Http\AroundController;
use App\Modules\Orders\Http\CouponController;
use App\Modules\Orders\Http\CustomerController;
use App\Modules\Orders\Http\DailyController;
use App\Modules\Orders\Http\FindController;
use App\Modules\Orders\Http\OrderController;
use App\Modules\Orders\Http\OrderFormController;
use App\Modules\Orders\Http\PartController;
use App\Modules\Orders\Http\PrintController;
use App\Modules\Orders\Http\UnfinishedController;
use App\Modules\Payments\Http\ClaimController;
use App\Modules\Payments\Http\NumberController;
use App\Modules\Payments\Http\PayController;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payouts\Http\PayoutController;
use App\Modules\Plans\Http\PlanController;
use App\Modules\Posters\Http\PosterController;
use App\Modules\Profit\Http\AccountsController;
use App\Modules\Returns\Http\RequestController;
use App\Modules\Returns\Http\ReturnController;
use App\Modules\Reviews\Http\ReviewController;
use App\Modules\Shopfront\Http\ChatController;
use App\Modules\Shopfront\Http\DetailsController;
use App\Modules\Shopfront\Http\LandingController;
use App\Modules\Shopfront\Http\LibraryController;
use App\Modules\Shopfront\Http\LookController;
use App\Modules\Shopfront\Http\OfferController;
use App\Modules\Shopfront\Http\SettingsController;
use App\Modules\Shops\Http\ShopController;
use App\Modules\Shops\Http\StaffController;
use App\Modules\Stock\Http\SheetController;
use App\Modules\Stock\Http\StockController;
use App\Modules\Woo\Http\WooBackController;
use App\Modules\Woo\Http\WooController;
use App\Modules\Writing\Http\ProductTextController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/shops');
// Not a file in public/: that would also answer for every shop.
Route::get('/robots.txt', fn () => response("User-agent: *\nDisallow:\n")->header('Content-Type', 'text/plain; charset=utf-8'));
Route::post('/language', LanguageController::class)->middleware('throttle:writes')->name('language');

Route::middleware('guest')->group(function () {
    Route::get('/sign-in', [SignInController::class, 'phone'])->name('sign-in');
    Route::get('/sign-in/code', [SignInController::class, 'code'])->name('sign-in.code');
    Route::get('/sign-in/second', [SecondStepController::class, 'show'])->name('sign-in.second');

    Route::middleware('throttle:sign-in')->group(function () {
        Route::post('/sign-in', [SignInController::class, 'send'])->name('sign-in.send');
        Route::post('/sign-in/code', [SignInController::class, 'check'])->name('sign-in.check');
        Route::post('/sign-in/second', [SecondStepController::class, 'check'])->name('sign-in.second.check');
        Route::post('/sign-in/second/lost', [SecondStepController::class, 'lost'])->name('sign-in.second.lost');
        Route::post('/sign-in/second/without', [SecondStepController::class, 'without'])->name('sign-in.second.without');
        Route::get('/auth/google', [GoogleController::class, 'go'])->name('google');
        Route::get('/auth/google/back', [GoogleController::class, 'back']);
        Route::post('/auth/google/forget', [GoogleController::class, 'forget'])->name('google.forget');
    });
});

// Also for a person who has not signed in: see the controller.
Route::get('/woo/back/{word}', WooBackController::class)->where('word', '[0-9a-f]{64}')->name('woo.back');

Route::middleware('auth')->group(function () {
    Route::post('/sign-out', [SignInController::class, 'out'])->name('sign-out');

    Route::get('/prove', [SecondStepController::class, 'ask'])->name('prove');
    // Local work only: stands in for the page of the payment company.
    Route::get('/practice-pay/{id}', [PlanController::class, 'practice'])->where('id', 'PR[A-Za-z0-9]{20}');
    Route::post('/practice-pay/{id}', [PlanController::class, 'practiced'])->where('id', 'PR[A-Za-z0-9]{20}');

    Route::get('/me/security', [SecurityController::class, 'show'])->name('security');
    Route::middleware('throttle:writes')->group(function () {
        Route::post('/prove', [SecondStepController::class, 'prove'])->name('prove.check');
        Route::post('/prove/send', [SecondStepController::class, 'send'])->name('prove.send');
        // Also to turn it on: else a phone left on a table could be used to lock its owner out.
        Route::post('/me/security/begin', [SecurityController::class, 'begin'])->middleware('proved:fresh')->name('security.begin');
        Route::post('/me/security/on', [SecurityController::class, 'on'])->middleware('proved:fresh')->name('security.on');
        Route::post('/me/security/codes', [SecurityController::class, 'codes'])->middleware('proved:key,fresh')->name('security.codes');
        Route::post('/me/security/off', [SecurityController::class, 'off'])->middleware('proved:key,fresh')->name('security.off');
        Route::post('/me/security/keep', [SecurityController::class, 'keep'])->name('security.keep');
        Route::post('/me/security/others', [SecurityController::class, 'signOutOthers'])->middleware('proved:fresh')->name('security.others');
    });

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

    Route::pattern('message', '[0-9]{1,18}');
    Route::prefix('/help-desk')->middleware(['support', 'proved:key'])->group(function () {
        Route::get('/', [DeskController::class, 'index'])->name('desk');
        Route::get('/{shop}', [DeskController::class, 'show'])->name('desk.talk');
        Route::get('/{shop}/photo/{message}', [DeskController::class, 'photo'])->name('desk.photo');
        Route::post('/{shop}', [DeskController::class, 'say'])->middleware('throttle:help')->name('desk.say');
        Route::post('/{shop}/done', [DeskController::class, 'done'])->middleware('throttle:writes')->name('desk.done');
    });

    Route::prefix('/s/{shop}')->middleware([QuietWords::class, 'in.shop'])->group(function () {
        Route::get('/', [ShopController::class, 'today'])->name('today');

        Route::pattern('order', '[0-9]{1,18}');
        Route::pattern('parcel', '[0-9]{1,18}');
        Route::pattern('customer', '[0-9]{1,18}');
        Route::pattern('left', '[0-9]{1,18}');

        // Somebody who only packs comes here too. The pages show and allow less for them.
        Route::middleware('allow:orders,packing')->group(function () {
            Route::get('/orders', [OrderController::class, 'index'])->name('orders');
            Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
            Route::get('/orders/print', PrintController::class)->name('orders.print');
            Route::post('/orders/{order}/move', [OrderController::class, 'move'])->middleware('throttle:writes')->name('orders.move');
        });

        // The talk with us can be about money and staff, so it is for those who run the shop.
        Route::middleware('allow:settings')->group(function () {
            Route::get('/help', [HelpController::class, 'index'])->name('help');
            Route::get('/help/photo/{message}', [HelpController::class, 'photo'])->name('help.photo');
            Route::post('/help', [HelpController::class, 'say'])->middleware('throttle:help')->name('help.say');
            Route::middleware(['allow:staff', 'throttle:writes'])->group(function () {
                Route::post('/help/look', [LetInController::class, 'open'])->middleware('proved:fresh')->name('help.look');
                Route::delete('/help/look', [LetInController::class, 'end'])->name('help.look.end');
            });
        });

        // Money that couriers hold.
        Route::middleware('allow:courier_money')->group(function () {
            Route::pattern('payout', '[0-9]{1,18}');
            Route::get('/payouts', [PayoutController::class, 'index'])->name('payouts');
            Route::get('/payouts/new', [PayoutController::class, 'create'])->name('payouts.new');
            Route::get('/payouts/owed', [PayoutController::class, 'owed'])->name('payouts.owed');
            Route::get('/payouts/{payout}', [PayoutController::class, 'show'])->name('payouts.show');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/payouts', [PayoutController::class, 'store'])->name('payouts.store');
                Route::post('/payouts/{payout}/file', [PayoutController::class, 'file'])->name('payouts.file');
                Route::post('/payouts/{payout}/columns', [PayoutController::class, 'columns'])->name('payouts.columns');
                Route::post('/payouts/{payout}/close', [PayoutController::class, 'close'])->name('payouts.close');
                Route::post('/payouts/{payout}/turn', [PayoutController::class, 'turn'])->name('payouts.turn');
                Route::delete('/payouts/{payout}', [PayoutController::class, 'remove'])->name('payouts.remove');
                Route::post('/payouts/let-go/{parcel}', [PayoutController::class, 'letGo'])->name('payouts.let-go');
            });
        });

        // Which of the two a photo needs depends on who took it.
        Route::get('/returns/photo/{photo}', [RequestController::class, 'photo'])->middleware('allow:orders,packing')->where('photo', '[0-9]{1,18}')->name('returns.photo');

        // Who packs also opens what comes back.
        Route::middleware('allow:packing')->group(function () {
            Route::get('/returns', [ReturnController::class, 'index'])->name('returns');
            Route::get('/returns/{order}', [ReturnController::class, 'show'])->name('returns.show');
            Route::post('/returns/{order}', [ReturnController::class, 'store'])->middleware('throttle:writes')->name('returns.check');
        });

        Route::middleware('allow:inbox')->group(function () {
            Route::get('/inbox/lines', [LineController::class, 'index'])->middleware('allow:settings')->name('inbox.lines');
            Route::get('/inbox/photo/{message}', [InboxController::class, 'photo'])->where('message', '[0-9]{1,18}')->name('inbox.photo');
            Route::get('/inbox', [InboxController::class, 'index'])->name('inbox');
            Route::get('/inbox/{chat}', [InboxController::class, 'index'])->where('chat', '[0-9]{1,18}')->name('inbox.chat');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/inbox/{chat}', [InboxController::class, 'reply'])->where('chat', '[0-9]{1,18}')->name('inbox.reply');
                Route::middleware('allow:settings')->group(function () {
                    Route::delete('/inbox/{chat}', [InboxController::class, 'clear'])->where('chat', '[0-9]{1,18}')->name('inbox.clear');
                    Route::post('/inbox/lines', [LineController::class, 'practice'])->name('inbox.lines.practice');
                    Route::post('/inbox/lines/{line}/buyer', [LineController::class, 'buyer'])->where('line', '[0-9]{1,18}')->name('inbox.lines.buyer');
                    Route::post('/inbox/lines/{line}/paid', [LineController::class, 'paid'])->where('line', '[0-9]{1,18}')->middleware('allow:billing')->name('inbox.lines.paid');
                    Route::delete('/inbox/lines/{line}', [LineController::class, 'drop'])->where('line', '[0-9]{1,18}')->name('inbox.lines.drop');
                });
            });
        });

        Route::middleware('allow:orders')->group(function () {
            Route::pattern('booking', '[0-9]{1,18}');
            Route::get('/bookings', [BookingsController::class, 'index'])->name('bookings');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/bookings/{booking}', [BookingsController::class, 'save'])->name('bookings.save');
                Route::delete('/bookings/{booking}', [BookingsController::class, 'drop'])->name('bookings.drop');
            });
            Route::pattern('call', '[0-9]{1,18}');
            Route::get('/calls', [CallsController::class, 'index'])->name('calls');
            Route::get('/calls/{call}/sound', [SoundController::class, 'hear'])->name('calls.sound');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/calls', [CallsController::class, 'start'])->name('calls.start');
                Route::post('/calls/ring', [CallsController::class, 'ring'])->middleware('allow:settings')->name('calls.ring');
                Route::post('/calls/practice', [CallsController::class, 'practice'])->middleware('allow:settings')->name('calls.practice');
                Route::post('/calls/record', [SoundController::class, 'switch'])->name('calls.record');
                Route::post('/calls/{call}', [CallsController::class, 'save'])->name('calls.save');
                Route::delete('/calls/{call}/sound', [SoundController::class, 'drop'])->name('calls.sound.drop');
            });
            Route::get('/orders/new', [OrderFormController::class, 'create'])->name('orders.new');
            Route::get('/orders/message', [OrderFormController::class, 'message'])->name('orders.message');
            Route::get('/orders/goods', [OrderFormController::class, 'goods'])->middleware('throttle:typing')->name('orders.goods');
            Route::get('/orders/campaigns', [CampaignController::class, 'names'])->middleware('throttle:typing')->name('orders.campaigns');
            Route::get('/find', FindController::class)->middleware('throttle:typing')->name('find');
            Route::get('/orders/later', [AroundController::class, 'index'])->name('orders.later');
            Route::get('/orders/payments', [PayController::class, 'look'])->name('orders.payments');
            Route::get('/orders/unfinished', [UnfinishedController::class, 'index'])->name('orders.unfinished');
            Route::get('/orders/{order}/change', [OrderFormController::class, 'edit'])->name('orders.edit');
            Route::get('/sms', [NewsController::class, 'index'])->name('sms');
            Route::post('/sms', [NewsController::class, 'send'])->middleware('throttle:writes')->name('sms.send');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/orders', [OrderFormController::class, 'store'])->name('orders.store');
                Route::post('/orders/message', [OrderFormController::class, 'read'])->name('orders.read');
                Route::post('/orders/{order}/change', [OrderFormController::class, 'update'])->name('orders.update');
                Route::pattern('payment', '[0-9]{1,18}');
                Route::pattern('claim', '[0-9]{1,18}');
                Route::post('/orders/{order}/claims/{claim}/yes', [ClaimController::class, 'yes'])->name('orders.claims.yes');
                Route::post('/orders/{order}/claims/{claim}/no', [ClaimController::class, 'no'])->name('orders.claims.no');
                Route::post('/orders/{order}/payments/{payment}/place', [PayController::class, 'place'])->name('orders.payments.place');
                Route::post('/orders/{order}/payments/{payment}/again', [PayController::class, 'again'])->name('orders.payments.again');
                Route::post('/orders/{order}/payments/{payment}/backs/{back}/again', [PayController::class, 'againBack'])->where('back', '[0-9]{1,18}')->name('orders.payments.again-back');
                Route::middleware(['allow:billing', 'proved:key,fresh'])->group(function () {
                    Route::post('/orders/{order}/payments/{payment}/settled', [PayController::class, 'settled'])->name('orders.payments.settled');
                    Route::post('/orders/{order}/payments/{payment}/never', [PayController::class, 'never'])->name('orders.payments.never');
                    Route::post('/orders/{order}/payments/{payment}/backs/{back}/never', [PayController::class, 'neverBack'])->where('back', '[0-9]{1,18}')->name('orders.payments.never-back');
                    Route::post('/orders/{order}/payments/{payment}/back', [PayController::class, 'giveBack'])->name('orders.payments.back');
                });
                Route::post('/orders/{order}/happened', [OrderController::class, 'happened'])->name('orders.happened');
                Route::post('/orders/{order}/mark', [AroundController::class, 'mark'])->name('orders.mark');
                Route::post('/orders/{order}/tags', [AroundController::class, 'tags'])->name('orders.tags');
                Route::post('/orders/{order}/later', [AroundController::class, 'later'])->name('orders.later.set');
                Route::delete('/orders/{order}/later', [AroundController::class, 'done'])->name('orders.later.done');
                Route::post('/orders/{order}/return/{ask}', [RequestController::class, 'answer'])->where('ask', '[0-9]{1,18}')->name('orders.return');
                Route::post('/orders/{order}/campaign', [CampaignController::class, 'order'])->name('orders.campaign');
                Route::post('/orders/{order}/part', PartController::class)->name('orders.part');
                Route::post('/orders/{order}/pay', [OrderController::class, 'pay'])->name('orders.pay');
                Route::delete('/orders/unfinished/{left}', [UnfinishedController::class, 'remove'])->name('orders.unfinished.remove');
            });
        });

        Route::middleware('allow:couriers')->group(function () {
            Route::get('/couriers', [ParcelController::class, 'index'])->name('couriers');
            Route::get('/couriers/areas', [ParcelController::class, 'areas'])->middleware('throttle:typing')->name('couriers.areas');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/couriers/book', [ParcelController::class, 'book'])->name('couriers.book');
                Route::post('/orders/{order}/parcel', [ParcelController::class, 'bookOne'])->name('parcels.book');
                Route::post('/orders/{order}/parcel/by-hand', [ParcelController::class, 'byHand'])->name('parcels.by-hand');
                Route::post('/parcels/{parcel}/cancel', [ParcelController::class, 'cancel'])->name('parcels.cancel');
                Route::post('/parcels/{parcel}/settle', [ParcelController::class, 'settle'])->name('parcels.settle');
                Route::post('/parcels/{parcel}/looked', [ParcelController::class, 'looked'])->name('parcels.looked');
            });
        });

        Route::middleware('allow:purchases')->group(function () {
            Route::pattern('purchase', '[0-9]{1,18}');
            Route::pattern('supplier', '[0-9]{1,18}');
            Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases');
            Route::get('/purchases/new', [PurchaseController::class, 'create'])->name('purchases.new');
            Route::get('/purchases/goods', [PurchaseController::class, 'goods'])->middleware('throttle:typing')->name('purchases.goods');
            Route::get('/purchases/suppliers', [SupplierController::class, 'index'])->name('suppliers');
            Route::get('/purchases/suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->name('purchases.show');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
                Route::post('/purchases/{purchase}/undo', [PurchaseController::class, 'undo'])->name('purchases.undo');
                Route::post('/purchases/{purchase}/back', [PurchaseController::class, 'back'])->name('purchases.back');
                Route::post('/purchases/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
                Route::post('/purchases/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
                Route::post('/purchases/suppliers/{supplier}/money', [SupplierController::class, 'money'])->name('suppliers.money');
            });
        });

        // Profit gives every cost price away, so it needs that right and not only "reports".
        Route::middleware('allow:costs')->group(function () {
            Route::pattern('cost', '[0-9]{1,18}');
            Route::pattern('variant', '[0-9]{1,18}');
            Route::get('/accounts', [AccountsController::class, 'month'])->name('accounts');
            Route::get('/accounts/products', [AccountsController::class, 'products'])->name('accounts.products');
            Route::get('/accounts/costs', [AccountsController::class, 'costs'])->name('accounts.costs');
            Route::get('/accounts/ads', [CampaignController::class, 'show'])->name('accounts.ads');
            Route::get('/accounts/missing', [AccountsController::class, 'missing'])->name('accounts.missing');
            Route::get('/accounts/file', [AccountsController::class, 'file'])->middleware(['allow:reports', 'throttle:looks'])->name('accounts.file');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/accounts/ads', [CampaignController::class, 'spend'])->name('accounts.ads.spend');
                Route::post('/accounts/ads/{campaign}/name', [CampaignController::class, 'rename'])->whereNumber('campaign')->name('accounts.ads.rename');
                Route::delete('/accounts/ads/{campaign}/typed', [CampaignController::class, 'drop'])->whereNumber('campaign')->name('accounts.ads.drop');
                Route::post('/accounts/ads/account', [CampaignController::class, 'connect'])->middleware('allow:settings')->name('accounts.ads.connect');
                Route::delete('/accounts/ads/account', [CampaignController::class, 'disconnect'])->middleware('allow:settings')->name('accounts.ads.disconnect');
                Route::post('/accounts/costs', [AccountsController::class, 'addCost'])->name('accounts.costs.add');
                Route::post('/accounts/costs/{cost}/undo', [AccountsController::class, 'undoCost'])->name('accounts.costs.undo');
                Route::post('/accounts/missing/{variant}', [AccountsController::class, 'sizeCost'])->name('accounts.size-cost');
                Route::post('/accounts/filled/{move}', [AccountsController::class, 'filledCost'])->whereNumber('move')->name('accounts.filled-cost');
                Route::post('/accounts/charges', [AccountsController::class, 'charges'])->name('accounts.charges');
            });
        });

        Route::middleware('allow:customers')->group(function () {
            Route::post('/orders/buyer', [OrderFormController::class, 'buyer'])->middleware('throttle:typing')->name('orders.buyer');
            Route::get('/customers', [CustomerController::class, 'index'])->name('customers');
            Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
            Route::post('/customers/{customer}/note', [CustomerController::class, 'note'])->middleware('throttle:writes')->name('customers.note');
            Route::post('/customers/{customer}/sms', [CustomerController::class, 'sms'])->middleware('throttle:writes')->name('customers.sms');
        });

        Route::middleware('allow:domain')->group(function () {
            Route::get('/address', [DomainController::class, 'show'])->name('domain');
            Route::get('/address/buy', [NameController::class, 'show'])->middleware('throttle:names')->name('name.buy');
            Route::middleware('allow:billing')->group(function () {
                Route::post('/address/buy', [NameController::class, 'buy'])->middleware('throttle:looks');
                Route::post('/address/name/renew', [NameController::class, 'renew'])->middleware('throttle:looks')->name('name.renew');
            });
            Route::post('/address/name/connect', [NameController::class, 'connect'])->middleware('throttle:looks')->name('name.connect');
            Route::post('/address/name/code', [NameController::class, 'code'])->middleware(['proved:key,fresh', 'throttle:looks'])->name('name.code');
            Route::middleware('throttle:looks')->group(function () {
                Route::post('/address', [DomainController::class, 'add'])->name('domain.add');
                Route::post('/address/check', [DomainController::class, 'check'])->name('domain.check');
                Route::delete('/address', [DomainController::class, 'remove'])->name('domain.remove');
            });
        });

        // Setting up a new shop is for its owner, as the list on the first page is.
        Route::middleware('allow:staff')->group(function () {
            Route::get('/begin', [BeginController::class, 'show'])->name('begin');
            Route::post('/begin', [BeginController::class, 'use'])->middleware('throttle:writes')->name('begin.use');
            Route::post('/begin/draft', [BeginController::class, 'draft'])->middleware('throttle:looks')->name('begin.draft');
        });

        Route::get('/preview', [LookController::class, 'preview'])->name('preview');

        Route::middleware('allow:design')->group(function () {
            Route::get('/look', [LookController::class, 'show'])->name('look');
            Route::pattern('post', '[0-9]{1,18}');
            Route::get('/news', [PostsController::class, 'index'])->name('posts');
            Route::get('/news/new', [PostsController::class, 'create'])->name('posts.new');
            Route::get('/news/{post}', [PostsController::class, 'edit'])->name('posts.edit');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/news', [PostsController::class, 'store'])->name('posts.store');
                Route::post('/news/{post}', [PostsController::class, 'update'])->name('posts.update');
                Route::delete('/news/{post}', [PostsController::class, 'drop'])->name('posts.drop');
            });
            Route::pattern('made', '[0-9]{1,18}');
            Route::get('/made-ads', [MadeAdController::class, 'index'])->name('made-ads');
            Route::get('/made-ads/{made}', [MadeAdController::class, 'show'])->name('made-ads.one');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/made-ads', [MadeAdController::class, 'start'])->name('made-ads.start');
                Route::post('/made-ads/{made}', [MadeAdController::class, 'save'])->name('made-ads.save');
                Route::post('/made-ads/{made}/again', [MadeAdController::class, 'again'])->name('made-ads.again');
                Route::delete('/made-ads/{made}', [MadeAdController::class, 'drop'])->name('made-ads.drop');
                Route::post('/made-ads/account/page', [MadeAdController::class, 'page'])->name('made-ads.page');
                Route::delete('/made-ads/account', [MadeAdController::class, 'leave'])->name('made-ads.leave');
            });
            // Each try asks Meta, so a key can not be guessed here.
            Route::post('/made-ads/account', [MadeAdController::class, 'join'])->middleware('throttle:looks')->name('made-ads.join');
            Route::get('/pictures', [LibraryController::class, 'index'])->name('pictures');
            Route::get('/pictures/ad', [PosterController::class, 'show'])->name('posters');
            Route::get('/pictures/ad/goods', [PosterController::class, 'goods'])->middleware('throttle:typing')->name('posters.goods');
            Route::get('/pictures/ad/photo/{photo}', [PosterController::class, 'photo'])->where('photo', '[0-9]{1,18}')->name('posters.photo');
            Route::get('/pictures/ad/logo', [PosterController::class, 'logo'])->name('posters.logo');
            Route::post('/pictures/ad/lines', [PosterController::class, 'lines'])->middleware('throttle:looks')->name('posters.lines');
            Route::post('/pictures/ad/scene', [PosterController::class, 'draw'])->middleware('throttle:looks')->name('posters.scene');
            Route::post('/pictures/ad/check', [PosterController::class, 'check'])->middleware('throttle:writes')->name('posters.check');
            Route::post('/pictures/ad', [PosterController::class, 'keep'])->middleware('throttle:writes')->name('posters.keep');
            Route::get('/pictures/pick', [LibraryController::class, 'pick'])->name('pictures.pick');
            Route::get('/pictures/{picture}/file', [LibraryController::class, 'file'])->where('picture', '[0-9]{1,18}')->name('pictures.file');
            Route::post('/pictures', [LibraryController::class, 'add'])->middleware('throttle:writes')->name('pictures.add');
            Route::delete('/pictures/{picture}', [LibraryController::class, 'drop'])->where('picture', '[0-9]{1,18}')->middleware('throttle:writes')->name('pictures.drop');
            Route::get('/look/frame/{shows}/{page?}', [LookController::class, 'frame'])
                ->where(['shows' => 'live|(?:draft|version)-[1-9][0-9]{0,17}', 'page' => '[a-z0-9-]{1,40}'])->name('look.frame');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/look/step', [LookController::class, 'step'])->name('look.step');
                Route::post('/look/undo', [LookController::class, 'undo'])->name('look.undo');
                Route::post('/look/say', [ChatController::class, 'say'])->name('look.say');
                Route::post('/look/stop/{turn}', [ChatController::class, 'stop'])->where('turn', '[0-9]{1,18}')->name('look.stop');
                Route::post('/look/offers/{turn}/{answer}', [ChatController::class, 'offers'])->where(['turn' => '[0-9]{1,18}', 'answer' => 'yes|no'])->name('look.offers');
                Route::post('/look/adds/{turn}/{answer}', [ChatController::class, 'adds'])->where(['turn' => '[0-9]{1,18}', 'answer' => 'yes|no'])->name('look.adds');
                Route::post('/look/live', [LookController::class, 'live'])->name('look.live');
                Route::post('/look/drop', [LookController::class, 'drop'])->name('look.drop');
                Route::post('/look/back', [LookController::class, 'back'])->name('look.back');
            });
        });

        Route::middleware('allow:settings')->group(function () {
            Route::get('/settings', [SettingsController::class, 'show'])->name('settings');
            Route::get('/settings/shop', [DetailsController::class, 'show'])->name('details');
            Route::post('/settings/shop', [DetailsController::class, 'save'])->middleware('throttle:writes')->name('details.save');
            Route::post('/settings/shop/site', [DetailsController::class, 'site'])->middleware('throttle:writes')->name('details.site');
            Route::post('/settings/shop/logo', [DetailsController::class, 'logo'])->middleware('throttle:writes')->name('details.logo');
            Route::post('/settings/shop/logo/draw', [DetailsController::class, 'draw'])->middleware(['allow:design', 'throttle:looks'])->name('details.logo.draw');
            Route::post('/settings/shop/logo/alone', [DetailsController::class, 'alone'])->middleware('throttle:writes')->name('details.logo.alone');
            Route::delete('/settings/shop/logo', [DetailsController::class, 'drop'])->middleware('throttle:writes')->name('details.logo.drop');
            Route::post('/settings', [SettingsController::class, 'save'])->middleware('throttle:writes')->name('settings.save');
            Route::pattern('tag', '[0-9]{1,18}');
            Route::get('/settings/daily', [DailyController::class, 'show'])->name('daily');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/settings/daily', [DailyController::class, 'save'])->name('daily.save');
                Route::post('/settings/menu', [DailyController::class, 'menu'])->name('daily.menu');
                Route::patch('/settings/tags/{tag}', [DailyController::class, 'change'])->name('tags.change');
                Route::delete('/settings/tags/{tag}', [DailyController::class, 'remove'])->name('tags.remove');
            });
            Route::get('/woo', [WooController::class, 'show'])->name('woo');
            Route::get('/woo/goods', [WooController::class, 'goods'])->name('woo.goods');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/woo', [WooController::class, 'join'])->name('woo.join');
                Route::delete('/woo', [WooController::class, 'leave'])->name('woo.leave');
                Route::post('/woo/stock', [WooController::class, 'stock'])->name('woo.stock');
                Route::post('/woo/goods/{good}', [WooController::class, 'match'])->where('good', '[0-9]{1,18}')->name('woo.match');
                Route::post('/woo/orders/{row}', [WooController::class, 'handled'])->where('row', '[0-9]{1,18}')->name('woo.handled');
                Route::post('/woo/practice', [WooController::class, 'practice'])->name('woo.practice');
            });
            Route::post('/woo/again', [WooController::class, 'again'])->middleware('throttle:looks')->name('woo.again');
            Route::get('/ads', [AdController::class, 'show'])->name('ads');
            Route::post('/ads', [AdController::class, 'save'])->middleware('throttle:writes')->name('ads.save');
            Route::get('/sms/texts', [TextController::class, 'show'])->name('sms.texts');
            Route::post('/sms/texts', [TextController::class, 'save'])->middleware('throttle:writes')->name('sms.texts.save');
            Route::post('/sms/texts/try', [TextController::class, 'try'])->middleware('throttle:typing')->name('sms.texts.try');
            Route::get('/couriers/accounts', [AccountController::class, 'index'])->name('couriers.accounts');
            Route::middleware('throttle:looks')->group(function () {
                // The courier pays the money of the parcels to this account, so an open computer is not enough.
                Route::post('/couriers/accounts/{courier}', [AccountController::class, 'save'])->middleware('proved:fresh')->name('couriers.keys');
                Route::post('/couriers/accounts/{courier}/places', [AccountController::class, 'places'])->name('couriers.places');
                Route::post('/couriers/accounts/{courier}/place', [AccountController::class, 'place'])->name('couriers.place');
            });
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/couriers/accounts/{courier}/usual', [AccountController::class, 'usual'])->middleware('proved:fresh')->name('couriers.usual');
                Route::delete('/couriers/accounts/{courier}', [AccountController::class, 'forget'])->name('couriers.forget');
            });
        });

        // The account that the buyers' money goes to, and what the shop pays us.
        Route::middleware('allow:billing')->group(function () {
            Route::get('/plan', [PlanController::class, 'show'])->name('plan');
            Route::post('/plan', [PlanController::class, 'pay'])->middleware('throttle:looks')->name('plan.pay');
            Route::get('/balance', [BalanceController::class, 'show'])->name('balance');
            Route::post('/balance', [BalanceController::class, 'pay'])->middleware('throttle:looks')->name('balance.pay');
            Route::get('/plan/back/{invoice}', [PlanController::class, 'back'])->where('invoice', 'P[A-Z0-9]{24}')->name('plan.back');
            Route::get('/plan/bills/{bill}', [PlanController::class, 'bill'])->where('bill', '[0-9]{1,18}')->name('plan.bill');
            Route::get('/pay', [PayController::class, 'show'])->name('pay');
            // Taking a phone off makes nothing less safe, so it needs no key.
            Route::delete('/pay/phones/{phone}', [PayController::class, 'dropPhone'])->where('phone', '[0-9]{1,18}')->middleware('throttle:writes')->name('pay.phone.off');
            Route::middleware('proved:key,fresh')->group(function () {
                Route::pattern('how', implode('|', PayNumber::WAYS));
                Route::get('/pay/numbers/{how}', [NumberController::class, 'edit'])->name('pay.number');
                Route::post('/pay/numbers/{how}', [NumberController::class, 'save'])->middleware('throttle:writes')->name('pay.number.save');
                Route::post('/pay/phones', [PayController::class, 'addPhone'])->middleware('throttle:looks')->name('pay.phone.add');
                Route::get('/pay/keys', [PayController::class, 'form'])->name('pay.keys');
                Route::post('/pay/keys', [PayController::class, 'save'])->middleware('throttle:looks')->name('pay.save');
                Route::delete('/pay/keys', [PayController::class, 'off'])->middleware('throttle:writes')->name('pay.off');
            });
        });

        Route::get('/closed', [LeavingController::class, 'closed'])->name('closed');

        // Opening and closing the shop is for the owner alone.
        Route::middleware(['allow:close_shop', 'throttle:writes'])->group(function () {
            Route::post('/open', [SettingsController::class, 'open'])->name('shop.open');
            Route::post('/pause', [SettingsController::class, 'pause'])->name('shop.pause');
            Route::get('/data', [LeavingController::class, 'show'])->name('data');
            Route::post('/data', [LeavingController::class, 'ask'])->middleware('proved:key,fresh')->name('data.ask');
            Route::get('/data/{export}', [LeavingController::class, 'take'])->middleware('proved:key,fresh')->where('export', '[0-9]{1,18}')->name('data.take');
            Route::post('/close', [LeavingController::class, 'close'])->middleware('proved:fresh')->name('shop.close');
            Route::post('/reopen', [LeavingController::class, 'reopen'])->name('shop.reopen');
        });

        // Which of the two a thing needs depends on what it is.
        Route::middleware('allow:orders,products')->group(function () {
            Route::get('/bin', [BinController::class, 'index'])->name('bin');
            Route::middleware('throttle:writes')->where(['id' => '[0-9]{1,18}'])->group(function () {
                Route::post('/bin/{kind}/{id}', [BinController::class, 'put'])->name('bin.put');
                Route::post('/bin/{kind}/{id}/back', [BinController::class, 'back'])->name('bin.back');
                Route::delete('/bin/{kind}/{id}', [BinController::class, 'drop'])->name('bin.drop');
            });
        });

        Route::middleware('allow:products')->group(function () {
            Route::pattern('coupon', '[0-9]{1,18}');
            Route::pattern('landing', '[0-9]{1,18}');
            Route::get('/offers', OfferController::class)->name('offers');
            Route::get('/offers/coupon/new', [CouponController::class, 'create'])->name('coupons.new');
            Route::get('/offers/coupon/{coupon}', [CouponController::class, 'edit'])->name('coupons.edit');
            Route::get('/offers/page/new', [LandingController::class, 'create'])->name('landing.new');
            Route::get('/offers/page/{landing}', [LandingController::class, 'edit'])->name('landing.edit');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/offers/coupon', [CouponController::class, 'store'])->name('coupons.store');
                Route::post('/offers/coupon/{coupon}', [CouponController::class, 'update'])->name('coupons.update');
                Route::post('/offers/page', [LandingController::class, 'store'])->name('landing.store');
                Route::post('/offers/page/{landing}', [LandingController::class, 'update'])->name('landing.update');
            });
        });

        Route::middleware('allow:products')->group(function () {
            Route::pattern('product', '[0-9]{1,18}');
            Route::pattern('variant', '[0-9]{1,18}');
            Route::get('/products', [ProductController::class, 'index'])->name('products');
            Route::pattern('row', '[0-9]{1,18}');
            Route::get('/products/import', [ImportController::class, 'show'])->name('imports');
            Route::get('/products/import/sheet', [ImportController::class, 'sheet'])->name('imports.sheet');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/products/import', [ImportController::class, 'start'])->name('imports.start');
                Route::post('/products/import/rows/{row}', [ImportController::class, 'change'])->name('imports.change');
                Route::post('/products/import/bring', [ImportController::class, 'bring'])->name('imports.bring');
                Route::delete('/products/import', [ImportController::class, 'leave'])->name('imports.leave');
            });
            Route::post('/products/text', ProductTextController::class)->middleware('throttle:looks')->name('products.text');
            Route::get('/products/new', [ProductController::class, 'create'])->name('products.new');
            Route::get('/products/{product}', [ProductController::class, 'edit'])->name('products.edit');
            Route::get('/stock', [StockController::class, 'index'])->name('stock');
            Route::get('/stock/count', [StockController::class, 'count'])->name('stock.count');
            Route::pattern('review', '[0-9]{1,18}');
            Route::get('/reviews', [ReviewController::class, 'index'])->name('reviews');
            Route::get('/reviews/{review}/photo/{which}', [ReviewController::class, 'photo'])->where('which', '[0-2]')->name('reviews.photo');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/reviews/{review}/answer', [ReviewController::class, 'answer'])->name('reviews.answer');
                Route::post('/reviews/{review}/show', [ReviewController::class, 'show'])->name('reviews.show');
                Route::post('/reviews/{review}/hide', [ReviewController::class, 'hide'])->name('reviews.hide');
            });
            Route::pattern('sheet', '[0-9]{1,18}');
            Route::get('/stock/sheets', [SheetController::class, 'index'])->name('sheets');
            Route::get('/stock/sheets/{sheet}', [SheetController::class, 'show'])->name('sheets.show');
            Route::get('/stock/sheets/{sheet}/review', [SheetController::class, 'review'])->name('sheets.review');
            Route::middleware('throttle:typing')->group(function () {
                Route::get('/stock/sheets/{sheet}/code', [SheetController::class, 'code'])->name('sheets.code');
                Route::post('/stock/sheets/{sheet}/counts', [SheetController::class, 'write'])->name('sheets.write');
            });
            Route::get('/stock/{variant}', [StockController::class, 'show'])->name('stock.show');
            Route::get('/stock/{variant}/labels', [SheetController::class, 'labels'])->middleware('throttle:writes')->name('stock.labels');
            Route::middleware('throttle:writes')->group(function () {
                Route::post('/products', [ProductController::class, 'store'])->name('products.store');
                Route::post('/products/{product}', [ProductController::class, 'update'])->name('products.update');
                Route::post('/stock/{variant}/count', [StockController::class, 'saveCount'])->name('stock.save-count');
                Route::patch('/stock/{variant}', [StockController::class, 'warnAt'])->name('stock.warn-at');
                Route::post('/stock/{variant}/barcode', [SheetController::class, 'give'])->name('stock.barcode');
                Route::post('/stock/sheets', [SheetController::class, 'store'])->name('sheets.store');
                Route::post('/stock/sheets/{sheet}/sizes/{variant}', [SheetController::class, 'change'])->name('sheets.change');
                Route::post('/stock/sheets/{sheet}/rest', [SheetController::class, 'rest'])->name('sheets.rest');
                Route::post('/stock/sheets/{sheet}/close', [SheetController::class, 'close'])->name('sheets.close');
                Route::delete('/stock/sheets/{sheet}', [SheetController::class, 'leave'])->name('sheets.leave');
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

<?php

use App\Http\Middleware\Allow;
use App\Http\Middleware\CleanText;
use App\Http\Middleware\EnterShop;
use App\Http\Middleware\ForgetTyped;
use App\Http\Middleware\GuardAdminPages;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KnowThePerson;
use App\Http\Middleware\KnowVisitor;
use App\Http\Middleware\OnlySupport;
use App\Http\Middleware\OwnReferer;
use App\Http\Middleware\Proved;
use App\Http\Middleware\SmallBodies;
use App\Modules\Shopfront\Http\OpenShopfront;
use App\Modules\Shopfront\Http\ShopPageRules;
use App\Modules\Watching\Beats;
use App\Support\DatabaseFault;
use App\Support\Hosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

// What a function was called with can be a name or a phone, and a trace ends up in the log.
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            $admin = Hosts::admin();

            // For a watcher outside: the clock goes and the queues move. Nothing more is said.
            Route::get('/up/work', fn () => Beats::works() ? response('ok') : response('no', 503));

            // Our small server for names without www asks here before it gets a certificate for one.
            Route::get('/up/name', fn (Request $request) => is_string($name = $request->query('domain')) && strlen($name) <= 253
                && DB::selectOne('select host from shop_for_host(?)', [strtolower($name)])?->host === 'www.'.strtolower($name) ? response('ok') : response('no', 404));

            // Services write here. No session and no cookie, so it stands before the pages.
            Route::middleware('throttle:hooks')->domain($admin)->group(base_path('routes/hooks.php'));
            Route::middleware('web')->domain($admin)->group(base_path('routes/web.php'));
            // Every other name belongs to a shop, or to nobody.
            Route::middleware('shopfront')->domain('{host}')->where(['host' => '(?!'.preg_quote($admin).'$).+'])
                ->group(base_path('routes/shopfront.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([KnowVisitor::class, SmallBodies::class, OwnReferer::class, CleanText::class]);
        $middleware->web(prepend: [GuardAdminPages::class], append: [ForgetTyped::class, KnowThePerson::class, HandleInertiaRequests::class]);
        // Before the shop is looked up, so an unknown shop and a stranger's shop
        // give exactly the same answer.
        $middleware->prependToPriorityList(SubstituteBindings::class, KnowThePerson::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, HandleInertiaRequests::class);
        $middleware->group('shopfront', [OpenShopfront::class, ShopPageRules::class]);
        $middleware->alias(['in.shop' => EnterShop::class, 'allow' => Allow::class, 'support' => OnlySupport::class, 'proved' => Proved::class]);
        $middleware->redirectGuestsTo('/sign-in');
        $middleware->redirectUsersTo('/shops');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(DatabaseFault::report(...));
        // The keys of a courier never go back into a form, so they never go into a session either.
        $exceptions->dontFlash(['keys']);
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419) {
                // A question from an open form is not a page, so it cannot be sent back to one.
                if ($request->expectsJson() && ! $request->inertia()) {
                    return response()->json(['message' => __('ui.page_expired')], 419);
                }

                return back()->with('note', __('ui.page_expired'));
            }

            // A wrong method on an address is the same as no such page.
            $status = $status === 405 ? 404 : $status;

            if (in_array($status, [403, 404, 413, 429, 503], true) || ($status === 500 && ! config('app.debug'))) {
                if ($request->expectsJson() && ! $request->inertia()) {
                    // The framework's text would tell a real shop from a missing one.
                    return response()->json(['message' => trans('ui.problem')[$status][0] ?? ''], $status);
                }

                if ($request->getHost() !== Hosts::admin()) {
                    // It can come before the rules of the shop page are there, so it brings its own.
                    return response()->view('shopfront.problem', ['status' => $status], $status, [
                        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }

                // An error can come before anything is shared, so the page brings its own texts.
                Inertia::flushShared();

                return Inertia::render('problem', [
                    'status' => $status,
                    'locale' => app()->getLocale(),
                    'texts' => Arr::only((array) trans('ui'), ['brand', 'problem']),
                ])->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();

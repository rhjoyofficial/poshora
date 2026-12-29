<?php

use App\Http\Middleware\Allow;
use App\Http\Middleware\CleanText;
use App\Http\Middleware\EnterShop;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KnowThePerson;
use App\Http\Middleware\OwnReferer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([OwnReferer::class, CleanText::class]);
        $middleware->web(append: [KnowThePerson::class, HandleInertiaRequests::class]);
        // Before the shop is looked up, so an unknown shop and a stranger's shop
        // give exactly the same answer.
        $middleware->prependToPriorityList(SubstituteBindings::class, KnowThePerson::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, HandleInertiaRequests::class);
        $middleware->trustHosts(at: fn () => ['^'.preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST)).'$'], subdomains: false);
        $middleware->alias(['in.shop' => EnterShop::class, 'allow' => Allow::class]);
        $middleware->redirectGuestsTo('/sign-in');
        $middleware->redirectUsersTo('/shops');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419) {
                return back()->with('note', __('ui.page_expired'));
            }

            // A wrong method on an address is the same as no such page.
            $status = $status === 405 ? 404 : $status;

            if (in_array($status, [403, 404, 429, 503], true) || ($status === 500 && ! config('app.debug'))) {
                if ($request->expectsJson() && ! $request->inertia()) {
                    // The framework's text would tell a real shop from a missing one.
                    return response()->json(['message' => trans('ui.problem')[$status][0] ?? ''], $status);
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

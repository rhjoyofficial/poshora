<?php

use App\Http\Middleware\Allow;
use App\Http\Middleware\EnterShop;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KnowThePerson;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [KnowThePerson::class, HandleInertiaRequests::class]);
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

            if (in_array($status, [403, 404, 429, 503], true) || ($status === 500 && ! config('app.debug'))) {
                return $request->expectsJson() && ! $request->inertia()
                    ? $response
                    : Inertia::render('problem', ['status' => $status])->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();

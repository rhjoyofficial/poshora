<?php

namespace App\Http\Middleware;

use App\Modules\Accounts\Models\User;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Starts every request clean, then tells the database who is asking. */
final class KnowThePerson
{
    public function __construct(private readonly Tenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->forget();

        $user = $request->user();

        if ($user instanceof User && $this->isOver($user, $request)) {
            // Not a full sign-out: that would end the other visits, and those are the good ones.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $user = null;
            // The door was looked at before us and let this visit in.
            if (in_array('auth', $request->route()?->gatherMiddleware() ?? [], true)) {
                throw new AuthenticationException(redirectTo: route('sign-in'));
            }
        }

        if ($user instanceof User) {
            $this->tenant->actAs($user->id);
        }

        $locale = $user->locale ?? $request->session()->get('locale', 'bn');
        app()->setLocale(in_array($locale, ['bn', 'en'], true) ? $locale : 'bn');

        return $next($request);
    }

    /** The person has said "sign out everywhere else" after this visit began. */
    private function isOver(User $user, Request $request): bool
    {
        // The cookie that keeps a person signed in was just looked at, and an old one no longer fits.
        if (Auth::viaRemember() && ! $request->session()->has('signed_in_at')) {
            $request->session()->put('signed_in_at', now()->getTimestamp());
        }

        return $user->signed_out_at !== null && (int) $request->session()->get('signed_in_at', 0) < $user->signed_out_at->getTimestamp();
    }
}

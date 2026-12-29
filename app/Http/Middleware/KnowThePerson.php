<?php

namespace App\Http\Middleware;

use App\Modules\Accounts\Models\User;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Starts every request clean, then tells the database who is asking. */
final class KnowThePerson
{
    public function __construct(private readonly Tenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->forget();

        $user = $request->user();

        if ($user instanceof User) {
            $this->tenant->actAs($user->id);
        }

        $locale = $user->locale ?? $request->session()->get('locale', 'bn');
        app()->setLocale(in_array($locale, ['bn', 'en'], true) ? $locale : 'bn');

        return $next($request);
    }
}

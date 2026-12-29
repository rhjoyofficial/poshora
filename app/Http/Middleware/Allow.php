<?php

namespace App\Http\Middleware;

use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets a person through who has the right named in the route, or one of several. */
final class Allow
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member, 403);

        foreach ($permissions as $permission) {
            if ($member->may(Permission::from($permission))) {
                return $next($request);
            }
        }

        abort(403);
    }
}

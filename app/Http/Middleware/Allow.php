<?php

namespace App\Http\Middleware;

use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class Allow
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $member = $request->attributes->get('member');

        abort_unless($member instanceof Member && $member->may(Permission::from($permission)), 403);

        return $next($request);
    }
}

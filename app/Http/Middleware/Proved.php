<?php

namespace App\Http\Middleware;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For pages where money or everything of a shop is at stake.
 *
 * key: the person has a second step. fresh: the person proved who they are a
 * few minutes ago, so a computer that was left open is not enough.
 */
final class Proved
{
    public function __construct(private readonly SecondStep $second) {}

    public function handle(Request $request, Closure $next, string ...$needs): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        if (in_array('key', $needs, true) && ! $this->second->isOn($user)) {
            return $this->send($request, 'security', __('auth.second_needed'));
        }

        if (in_array('fresh', $needs, true) && ! self::isFresh($request)) {
            return $this->send($request, 'prove', null);
        }

        return $next($request);
    }

    public static function isFresh(Request $request): bool
    {
        $at = $request->session()->get('proved_at');

        return is_int($at) && now()->getTimestamp() - $at < SecondStep::FRESH;
    }

    private function send(Request $request, string $page, ?string $note): Response
    {
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json(['message' => __('auth.second_needed')], 403);
        }

        // What was sent is not kept. The person comes back to the page and presses once more.
        redirect()->setIntendedUrl($request->isMethod('GET') ? $request->fullUrl() : url()->previous(route('shops')));
        $go = to_route($page, status: $request->isMethod('GET') ? 302 : 303);

        return $note === null ? $go : $go->with('note', $note);
    }
}

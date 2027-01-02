<?php

namespace App\Http\Middleware;

use App\Modules\Shops\Models\Shop;
use App\Support\Words;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sellers look for a buyer by phone. An address is written down in many places: in the browser,
 * in the log of a server, in a message to a colleague. So such words come in a header, and in
 * the address they only stand sealed. Reload, the way back and the next page work as ever.
 * Only the person who looked can open them, and only in that shop: an address gets passed on.
 */
final class QuietWords
{
    public const HEADER = 'X-Words';

    private const LONGEST = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            return $next($request);
        }

        $typed = $request->query('q');
        $sealed = is_string($typed) && str_starts_with($typed, '~') ? $typed : null;
        $words = $sealed === null ? null : self::open($request, $sealed);
        $said = Words::cut(trim(Words::clean(rawurldecode((string) $request->header(self::HEADER)))), self::LONGEST);

        if ($said !== '' && $said !== $words) {
            if ($request->hasHeader('X-Inertia')) {
                return redirect()->to($request->url().'?'.http_build_query([...$request->query(), 'q' => self::seal($request, $said)]));
            }
            $words = $said;
        }
        if ($words !== null) {
            $request->query->set('q', $words);
            $request->attributes->set('sealed', $sealed);
        }

        return $next($request);
    }

    /** What may stand in an address for these words. */
    public static function seal(Request $request, string $words): string
    {
        return '~'.rtrim(strtr(Crypt::encryptString(self::mark($request).$words), '+/', '-_'), '=');
    }

    /** The same for the words of this request, as they came. */
    public static function asked(Request $request, string $words): string
    {
        $sealed = $request->attributes->get('sealed');

        return is_string($sealed) ? $sealed : $words;
    }

    /** The links to the next page are made from what was asked. */
    public static function forPages(): void
    {
        Paginator::queryStringResolver(function (): array {
            $asked = request()->query();

            return isset($asked['q']) && is_string($asked['q']) ? [...$asked, 'q' => self::asked(request(), $asked['q'])] : $asked;
        });
    }

    private static function open(Request $request, string $sealed): string
    {
        try {
            $words = Crypt::decryptString(strtr(substr($sealed, 1), '-_', '+/'));
        } catch (DecryptException) {
            return '';
        }

        $mark = self::mark($request);

        return str_starts_with($words, $mark) ? substr($words, strlen($mark)) : '';
    }

    /** This runs before the shop is looked up, so it may still be the plain name from the address. */
    private static function mark(Request $request): string
    {
        $shop = $request->route('shop');
        $person = $request->user()?->getAuthIdentifier();

        return 'find '.json_encode([$shop instanceof Shop ? $shop->slug : $shop, $person]).' ';
    }
}

<?php

namespace App\Modules\Shopfront\Http;

use App\Modules\Ads\AdsOnPage;
use App\Modules\Payments\Outside\Bkash;
use App\Modules\Shopfront\Preview;
use App\Modules\Shopfront\ShopPage;
use App\Support\Hosts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/** Language, and the rules a browser must follow on a shop page. */
final class ShopPageRules
{
    public const LANGUAGES = ['bn', 'en'];

    /** Set on a request whose answer brings rules of its own. */
    public const OWN = 'own_rules';

    /** Set on a request whose page has a tool in it. */
    public const TOOLS = 'tools';

    public function handle(Request $request, Closure $next): Response
    {
        $language = $request->cookies->get('lang');
        app()->setLocale(in_array($language, self::LANGUAGES, true) ? $language : 'bn');

        // There is no sign-in here, so no secret token in forms either. A form
        // sent from another site is known by where the browser says it came from.
        $from = $request->headers->get('Origin');
        abort_if(! $request->isMethodSafe() && $from !== null && parse_url($from, PHP_URL_HOST) !== $request->getHost(), 403);

        // A page with somebody's order opens in a window of its own and cannot be fetched. So a program
        // on another page of this shop does not get at it. Old browsers do not say what they fetch for.
        $private = $request->is('o/*', 'thanks/order');
        $for = $request->headers->get('Sec-Fetch-Dest');
        abort_if($private && $request->isMethodSafe() && $for !== null && $for !== 'document', 403);

        $response = $next($request);
        if ($request->attributes->has(self::OWN)) {
            return $response;
        }

        $photos = parse_url((string) config('filesystems.disks.photos.url'), PHP_URL_HOST);
        // "data:" is for the empty icon of a shop without a logo.
        $images = "'self' data:".(is_string($photos) ? " https://$photos" : '');
        $rules = [
            'default-src' => ["'none'"], 'img-src' => [$images], 'style-src' => ["'self'"], 'script-src' => ["'self'"], 'font-src' => ["'self'"],
            'connect-src' => ["'self'"], 'form-action' => ["'self'"], 'base-uri' => ["'none'"], 'frame-ancestors' => ["'none'"],
        ];
        $style = $request->attributes->get(ShopPage::STYLE);
        if (is_string($style)) {
            $rules['style-src'][] = "'sha256-".base64_encode(hash('sha256', $style, true))."'";
        }
        $framed = $request->attributes->has(Preview::FRAME);
        if ($framed) {
            $rules['frame-ancestors'] = [rtrim(Hosts::url(Hosts::admin()), '/')];
        }
        if ($private) {
            // The button to pay sends the buyer on to the payment page, and browsers count that as a place of the form.
            array_push($rules['form-action'], ...Bkash::HOUSES);
        }
        $ads = $request->attributes->get(AdsOnPage::NOTE);
        if ($ads instanceof AdsOnPage) {
            foreach ($ads->rules((string) Vite::cspNonce()) as $rule => $more) {
                $rules[$rule] = [...$rules[$rule] ?? [], ...$more];
            }
        }
        if ($request->attributes->has(self::TOOLS)) {
            // This also holds when a tool tries to lead its own frame somewhere else, with whatever a buyer put
            // into it. So it comes last and alone: Tag Manager would open it to every address.
            $rules['frame-src'] = [Hosts::url($request->getHost(), '/tool/')];
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            // The address of an order is private and must not travel to other sites. Nor to the
            // next page of the shop, where an ad company's program could read it: with "origin"
            // the list of visited pages does not give it away either.
            'Referrer-Policy' => $private ? 'origin' : 'same-origin',
            'Cache-Control' => 'private, no-cache',
        ];
        if (! $framed) {
            $headers['X-Frame-Options'] = 'DENY';
        }
        if ($private || $request->is('checkout')) {
            // Whoever opened it from another page keeps no hold on its window.
            $headers['Cross-Origin-Opener-Policy'] = 'same-origin';
        }
        if (! Vite::isRunningHot()) {
            $headers['Content-Security-Policy'] = implode('; ', array_map(fn (string $rule, array $from) => $rule.' '.implode(' ', array_unique($from)), array_keys($rules), $rules));
        }
        foreach ($headers as $name => $value) {
            if (! ($name === 'Cache-Control' && $response->isRedirect())) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}

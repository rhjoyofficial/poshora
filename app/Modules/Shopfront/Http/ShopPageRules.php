<?php

namespace App\Modules\Shopfront\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/** Language, and the rules a browser must follow on a shop page. */
final class ShopPageRules
{
    public const LANGUAGES = ['bn', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $language = $request->cookies->get('lang');
        app()->setLocale(in_array($language, self::LANGUAGES, true) ? $language : 'bn');

        // There is no sign-in here, so no secret token in forms either. A form
        // sent from another site is known by where the browser says it came from.
        $from = $request->headers->get('Origin');
        abort_if(! $request->isMethodSafe() && $from !== null && parse_url($from, PHP_URL_HOST) !== $request->getHost(), 403);

        $response = $next($request);

        $photos = parse_url((string) config('filesystems.disks.photos.url'), PHP_URL_HOST);
        $images = "'self'".(is_string($photos) ? " https://$photos" : '');
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            // The address of an order is private and must not travel to other sites.
            'Referrer-Policy' => 'same-origin',
            'Cache-Control' => 'private, no-cache',
        ];
        if (! Vite::isRunningHot()) {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src $images; style-src 'self'; script-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
        }
        foreach ($headers as $name => $value) {
            if (! ($name === 'Cache-Control' && $response->isRedirect())) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}

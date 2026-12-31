<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Design\Colour;
use App\Modules\Design\Tools;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Hosts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

/**
 * Gives a small tool as a page for its box. The page may run its own script and nothing
 * else: to the browser it belongs to no site, so it has no cookies and no storage, it can
 * ask no server, send no form and open no window. Where it can lead its own frame is
 * decided by the shop page around it (frame-src).
 */
final class ToolController extends Controller
{
    private const LETTERS = ['bengali', 'latin'];

    /**
     * Runs before the script of the tool, in one piece with it. The page may run this piece and
     * no other, known by its hash. So a frame that a tool makes in itself can run nothing new, and
     * cannot get back what is taken away here: calls to other computers, which no rule covers.
     */
    private const BEFORE = <<<'JS'
        (() => {
            ['RTCPeerConnection', 'webkitRTCPeerConnection'].forEach((name) => delete window[name]);
            // These reach out of the box: one moves the page around it, the other fills what the buyer had copied.
            Element.prototype.scrollIntoView = Element.prototype.scrollIntoViewIfNeeded = () => {};
            Document.prototype.execCommand = () => false;
            // A field stays what it was when we looked at it.
            const kind = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'type');
            Object.defineProperty(HTMLInputElement.prototype, 'type', { get: kind.get, set: () => {}, configurable: false });
            const shop = window.parent;
            const tell = () => shop.postMessage({ toolHeight: Math.ceil(document.body.getBoundingClientRect().height) }, '*');
            // Once it has come to rest, and when the shop page asks because it was not ready to hear it.
            let wait;
            new ResizeObserver(() => { clearTimeout(wait); wait = setTimeout(tell, 60); }).observe(document.body);
            addEventListener('message', (event) => { if (event.source === shop) tell(); });
            // A field for a number does not know Bangla digits.
            addEventListener('beforeinput', (event) => {
                const field = event.target;
                if (field.type !== 'number' || !/^[০-৯.]+$/.test(event.data ?? '') || event.data === '.') return;
                event.preventDefault();
                field.value += event.data.replace(/[০-৯]/g, (digit) => digit.codePointAt(0) - 2534);
                field.dispatchEvent(new Event('input', { bubbles: true }));
            }, true);
        })();

        JS;

    public function show(Request $request, string $sign): Response
    {
        // Only inside a page of the shop. Old browsers do not say what they fetch for.
        abort_unless(in_array($request->headers->get('Sec-Fetch-Dest'), [null, 'iframe'], true), 403);
        $tool = Tools::find($sign) ?? abort(404);
        $look = array_find(ShopFront::LOOKS, fn (string $one) => $one === $request->query('look')) ?? ShopFront::LOOKS[0];
        $hex = $request->query('colour');
        $colour = is_string($hex) && Colour::isOne("#$hex") ? Colour::on($look, "#$hex") : null;
        $fonts = Hosts::url($request->getHost(), '/tool-letters/');

        // A browser reads every end of a line as this one before it counts the hash.
        $script = str_replace(["\r\n", "\r"], "\n", self::BEFORE.$tool->script);
        $hash = base64_encode(hash('sha256', $script, true));

        $request->attributes->set(ShopPageRules::OWN, true);

        return response()->view('shopfront.tool', ['tool' => $tool, 'script' => $script, 'look' => $look, 'colour' => $colour, 'fonts' => $fonts])->withHeaders([
            'Content-Security-Policy' => "sandbox allow-scripts; default-src 'none'; script-src 'sha256-$hash'; style-src 'unsafe-inline'; img-src data:; font-src $fonts; form-action 'none'; base-uri 'none'; frame-ancestors 'self'",
            'X-Content-Type-Options' => 'nosniff', 'X-DNS-Prefetch-Control' => 'off', 'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), clipboard-read=(), clipboard-write=()',
            // Another code has another address. What was kept for a frame is not shown as a page.
            'Cache-Control' => 'private, max-age=3600', 'Vary' => 'Sec-Fetch-Dest, Cookie',
        ]);
    }

    /** The letters of the shop. A page that belongs to no site only gets them when every site may have them. */
    public function letters(Request $request, string $which): Response
    {
        in_array($which, self::LETTERS, true) || abort(404);
        $request->attributes->set(ShopPageRules::OWN, true);

        return response(Vite::content("node_modules/@fontsource-variable/anek-bangla/files/anek-bangla-$which-wght-normal.woff2"), 200, [
            'Content-Type' => 'font/woff2', 'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=2592000',
        ]);
    }
}

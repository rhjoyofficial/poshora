<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Quote;
use App\Modules\Orders\QuoteLine;
use App\Modules\Shopfront\ShopPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BasketController extends Controller
{
    public const FROM = 'from';

    public function show(Request $request, ShopPage $page): Response
    {
        return $page->show('basket', ['full' => $request->has('full'), 'quote' => Quote::make($page->basket(), $page->front)]);
    }

    /** "now" goes straight to the order; otherwise the thing waits in the bag. */
    public function add(Request $request, ShopPage $page): RedirectResponse
    {
        $id = $request->integer('variant');
        $basket = $page->basket();

        if ($id < 1) {
            return redirect($this->backTo($request), 303);
        }

        if (! isset($basket->lines[$id]) && count($basket->lines) >= Basket::MOST_LINES) {
            return redirect('/basket?full=1', 303);
        }

        // Tapping "order" twice must not order two.
        $basket = $request->has('now') ? $basket->set($id, max(1, $basket->lines[$id] ?? 1)) : $basket->add($id, 1);
        $answer = redirect($request->has('now') ? '/checkout' : '/basket', 303)->withCookie(ShopPage::keepBasket($basket));
        $landing = $request->integer('landing');

        return $landing > 0 ? $answer->withCookie(ShopPage::cookie(self::FROM, (string) $landing, 60 * 24)) : $answer;
    }

    public function change(Request $request, ShopPage $page): RedirectResponse
    {
        $id = $request->integer('variant');
        $basket = $page->basket();
        $pieces = match ($request->input('do')) {
            'more' => ($basket->lines[$id] ?? 0) + 1,
            'less' => ($basket->lines[$id] ?? 0) - 1,
            'remove' => 0,
            default => $request->integer('pieces'),
        };

        if (isset($basket->lines[$id])) {
            $basket = $basket->set($id, $pieces);
        }

        return redirect('/basket', 303)->withCookie(ShopPage::keepBasket($basket));
    }

    /** Drops what is no longer sold, once the buyer has read that. */
    public function tidy(ShopPage $page): RedirectResponse
    {
        $still = array_map(fn (QuoteLine $line) => $line->variant->id, Quote::make($page->basket(), $page->front)->lines);
        $basket = Basket::of(array_intersect_key($page->basket()->lines, array_flip($still)));

        return redirect('/basket', 303)->withCookie(ShopPage::keepBasket($basket));
    }

    private function backTo(Request $request): string
    {
        $product = $request->integer('product');

        return $product > 0 ? "/product/$product" : '/';
    }
}

<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderList;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Buyers who typed their number and left. A call often brings them back. */
final class UnfinishedController extends Controller
{
    public function index(): Response
    {
        $page = UnfinishedOrder::query()->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(OrderList::PER_PAGE);
        $wanted = array_unique(array_merge(...array_map(fn (UnfinishedOrder $left) => array_keys($left->basket), $page->items()), ...[[]]));
        $goods = Variant::query()->with('product')->whereKey($wanted)->get()->keyBy('id');

        return Inertia::render('orders/unfinished', [
            'rows' => array_map(fn (UnfinishedOrder $left) => [
                'id' => $left->id, 'name' => $left->name, 'phone' => Phone::local($left->phone), 'address' => $left->address, 'at' => $left->updated_at?->toIso8601String(),
                'goods' => array_values(array_filter(array_map(fn (int $id) => $goods->get($id)?->product->name, array_keys($left->basket)))),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function remove(Shop $shop, int $left): RedirectResponse
    {
        UnfinishedOrder::query()->whereKey($left)->delete();

        return redirect()->route('orders.unfinished', $shop);
    }
}

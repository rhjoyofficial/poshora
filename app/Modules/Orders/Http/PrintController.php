<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderList;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Labels and bills on paper, one order or many at once. */
final class PrintController extends Controller
{
    private const PAPERS = ['label', 'bill', 'a4'];

    private const MOST = 50;

    public function __invoke(Request $request, Shop $shop): View
    {
        $all = OrderController::view($request)->all();
        // A bill shows every amount, so it is not for somebody who only packs.
        $papers = $all ? self::PAPERS : ['label'];
        $paper = Typed::text($request, 'paper') ?: 'label';
        abort_unless(in_array($paper, $papers, true), in_array($paper, self::PAPERS, true) ? 403 : 404);

        $ids = array_slice(array_filter(explode(',', Typed::text($request, 'ids')), fn (string $id) => preg_match('/^[1-9]\d{0,17}$/D', $id) === 1), 0, self::MOST);
        $orders = Order::query()->with('lines')->whereKey($ids)
            ->when(! $all, fn ($query) => $query->whereIn('state', OrderList::TO_PACK))
            ->orderBy('id')->get();
        abort_if($orders->isEmpty(), 404);

        return view('print.orders', [
            'parcels' => Parcel::query()->with('account')->where('state', 'booked')->whereNotNull('code')->whereIn('order_id', $orders->modelKeys())->get()->keyBy('order_id'),
            'shop' => $shop, 'front' => ShopFront::mine(), 'orders' => $orders, 'paper' => $paper, 'papers' => $papers,
            'link' => fn (string $other) => route('orders.print', ['shop' => $shop, 'paper' => $other, 'ids' => $orders->modelKeys() === [] ? '' : implode(',', $orders->modelKeys())]),
            'back' => $orders->count() === 1 ? route('orders.show', [$shop, $orders->firstOrFail()->id]) : route('orders', $shop),
        ]);
    }
}

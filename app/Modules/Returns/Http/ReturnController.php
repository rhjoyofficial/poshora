<?php

namespace App\Modules\Returns\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Profit\Facts;
use App\Modules\Returns\Actions\CheckReturn;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Parcels that came back: which ones nobody has opened yet, and what was inside. */
final class ReturnController extends Controller
{
    private const PER_PAGE = 30;

    private const ANSWERS = ['good', 'damaged', 'missing', 'wrong'];

    public function index(Request $request, Shop $shop): Response
    {
        $done = Typed::text($request, 'tab') === 'done';
        $waiting = self::back()->whereNotIn('id', ReturnCheck::query()->select('order_id'));

        // Who has waited longest stands first.
        $page = ($done ? self::back()->whereIn('id', ReturnCheck::query()->select('order_id'))->orderByDesc('ended_at')->orderByDesc('id') : $waiting->clone()->orderBy('ended_at')->orderBy('id'))
            ->with('lines')->simplePaginate(self::PER_PAGE)->withQueryString();
        /** @var list<Order> $orders */
        $orders = array_values($page->items());
        $checks = $done ? ReturnCheck::query()->whereIn('order_id', array_map(fn (Order $order) => $order->id, $orders))->get()->groupBy('order_id') : collect();

        return Inertia::render('returns/index', [
            'tab' => $done ? 'done' : 'wait', 'waiting' => $waiting->count(),
            'rows' => array_map(fn (Order $order) => [
                'id' => $order->id, 'number' => $order->number, 'name' => $order->name, 'at' => $order->ended_at?->toIso8601String(),
                'goods' => $order->lines->map(fn (OrderLine $line) => trim("$line->name $line->label"))->values(), 'pieces' => (int) $order->lines->sum('quantity'),
                'bad' => $done ? (int) $checks->get($order->id)?->sum(fn (ReturnCheck $check) => $check->damaged + $check->missing + $check->wrong) : 0,
            ], $orders),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function show(Request $request, Shop $shop, int $order, Facts $facts): Response
    {
        $found = self::back()->with('lines')->findOrFail($order);
        $checks = ReturnCheck::query()->where('order_id', $found->id)->get()->keyBy('variant_id');
        $parcel = Parcel::query()->where('order_id', $found->id)->where('state', 'booked')->latest('id')->first();
        $money = self::may($request, Permission::Costs) ? $facts->goods($found->id) : null;
        $first = $checks->first();

        return Inertia::render('returns/one', ['order' => [
            'id' => $found->id, 'number' => $found->number, 'name' => $found->name, 'at' => $found->ended_at?->toIso8601String(),
            'courier' => $parcel?->courierLabel(), 'code' => $parcel?->code,
            'opens' => self::may($request, Permission::Orders),
            'lines' => $found->lines->map(fn (OrderLine $line) => [
                'id' => $line->variant_id, 'name' => $line->name, 'label' => $line->label, 'pieces' => $line->quantity,
                'photo' => $line->photo === null ? null : PhotoStore::url($line->photo, 320),
                'found' => $checks->get($line->variant_id)?->only(self::ANSWERS),
                // Only for those who may see what goods cost.
                ...($money === null ? [] : ['worth' => $money['worth'][$line->variant_id] ?? null]),
            ])->values(),
            'done' => $first === null ? null : ['by' => $first->by_name, 'at' => $first->created_at->toIso8601String(), 'note' => $first->note],
            ...($money === null ? [] : ['money' => ['charge' => $money['charge']]]),
        ]]);
    }

    public function store(Request $request, Shop $shop, int $order, CheckReturn $check): RedirectResponse
    {
        $data = $request->validate([
            'found' => ['required', 'array', 'max:100'], 'note' => ['nullable', 'string', 'max:200'],
            ...array_fill_keys(array_map(fn (string $answer) => "found.*.$answer", self::ANSWERS), ['required', 'integer', 'between:0,1000000']),
        ]);
        $found = [];
        foreach ($data['found'] as $id => $said) {
            $found[(int) $id] = ['good' => (int) $said['good'], 'damaged' => (int) $said['damaged'], 'missing' => (int) $said['missing'], 'wrong' => (int) $said['wrong']];
        }

        try {
            $check(self::back()->findOrFail($order)->id, $found, $data['note'] ?? null);
        } catch (ReturnRefused $e) {
            throw ValidationException::withMessages(['found' => __("returns.refused.$e->reason")]);
        }

        return redirect()->route('returns', $shop)->with('note', __('returns.saved'));
    }

    /** @return Builder<Order> */
    private static function back(): Builder
    {
        return Order::query()->where('state', OrderState::Returned);
    }

    private static function may(Request $request, Permission $what): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->may($what);
    }
}

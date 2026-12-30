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
use App\Modules\Returns\Models\ReturnPhoto;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Returns\PrivatePhotos;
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
        if (Typed::text($request, 'tab') === 'asked' && self::may($request, Permission::Orders)) {
            return $this->asked();
        }
        $waiting = self::back()->whereNotIn('id', ReturnCheck::query()->select('order_id'));

        // Who has waited longest stands first.
        $page = ($done ? self::back()->whereIn('id', ReturnCheck::query()->select('order_id'))->orderByDesc('ended_at')->orderByDesc('id') : $waiting->clone()->orderBy('ended_at')->orderBy('id'))
            ->with('lines')->simplePaginate(self::PER_PAGE)->withQueryString();
        /** @var list<Order> $orders */
        $orders = array_values($page->items());
        $checks = $done ? ReturnCheck::query()->whereIn('order_id', array_map(fn (Order $order) => $order->id, $orders))->get()->groupBy('order_id') : collect();

        return Inertia::render('returns/index', [
            'tab' => $done ? 'done' : 'wait', 'waiting' => $waiting->count(), 'asking' => self::may($request, Permission::Orders) ? self::open()->count() : null,
            'rows' => array_map(fn (Order $order) => [
                'id' => $order->id, 'number' => $order->number, 'name' => $order->name, 'at' => $order->ended_at?->toIso8601String(),
                'goods' => $order->lines->map(fn (OrderLine $line) => trim("$line->name $line->label"))->values(), 'pieces' => (int) $order->lines->sum('quantity'),
                'bad' => $done ? (int) $checks->get($order->id)?->sum(fn (ReturnCheck $check) => $check->damaged + $check->missing + $check->wrong) : 0,
            ], $orders),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    /** What buyers asked for and nobody has answered yet. */
    private function asked(): Response
    {
        $page = self::open()->with('order.lines')->orderBy('created_at')->orderBy('id')->simplePaginate(self::PER_PAGE)->withQueryString();
        /** @var list<ReturnRequest> $asked */
        $asked = array_values($page->items());

        return Inertia::render('returns/index', [
            'tab' => 'asked', 'waiting' => self::back()->whereNotIn('id', ReturnCheck::query()->select('order_id'))->count(), 'asking' => self::open()->count(),
            'rows' => array_map(fn (ReturnRequest $one) => [
                'id' => $one->order_id, 'number' => $one->order->number, 'name' => $one->order->name, 'at' => $one->created_at->toIso8601String(),
                'goods' => array_column(self::goods($one), 'name'), 'pieces' => array_sum($one->pieces), 'bad' => 0, 'kind' => $one->kind,
            ], $asked),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    /** @return list<array{name: string, pieces: int}> */
    private static function goods(ReturnRequest $one): array
    {
        return array_values($one->order->lines->filter(fn (OrderLine $line) => isset($one->pieces[$line->variant_id]))
            ->map(fn (OrderLine $line) => ['name' => trim("$line->name $line->label"), 'pieces' => $one->pieces[$line->variant_id]])->all());
    }

    /** @return list<array<string, mixed>> for the page of the order */
    public static function of(Order $order): array
    {
        return array_values(ReturnRequest::query()->with(['photos', 'order.lines'])->where('order_id', $order->id)->orderByDesc('id')->get()->map(fn (ReturnRequest $one) => [
            'id' => $one->id, 'kind' => $one->kind, 'reason' => $one->reason, 'words' => $one->words, 'state' => $one->state, 'answer' => $one->answer, 'by' => $one->by_name,
            'at' => $one->created_at->toIso8601String(), 'answered' => $one->answered_at?->toIso8601String(),
            'goods' => self::goods($one), 'photos' => $one->photos->modelKeys(),
        ])->all());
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
            'photos' => ReturnPhoto::query()->where('order_id', $found->id)->whereNull('request_id')->orderBy('id')->pluck('id'),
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

    public function store(Request $request, Shop $shop, int $order, CheckReturn $check, PrivatePhotos $photos): RedirectResponse
    {
        $data = $request->validate([
            'found' => ['required', 'array', 'max:100'], 'note' => ['nullable', 'string', 'max:200'],
            'photos' => ['array', 'max:'.PrivatePhotos::MOST], 'photos.*' => ['file'],
            ...array_fill_keys(array_map(fn (string $answer) => "found.*.$answer", self::ANSWERS), ['required', 'integer', 'between:0,1000000']),
        ]);
        $found = [];
        foreach ($data['found'] as $id => $said) {
            $found[(int) $id] = ['good' => (int) $said['good'], 'damaged' => (int) $said['damaged'], 'missing' => (int) $said['missing'], 'wrong' => (int) $said['wrong']];
        }

        try {
            $id = self::back()->findOrFail($order)->id;
            $photos->keep(array_values($data['photos'] ?? []), fn (array $names) => $check($id, $found, $data['note'] ?? null, $names));
        } catch (ReturnRefused $e) {
            throw ValidationException::withMessages([$e->reason === 'photo' ? 'photos' : 'found' => __("returns.refused.$e->reason")]);
        }

        return redirect()->route('returns', $shop)->with('note', __('returns.saved'));
    }

    /** @return Builder<ReturnRequest> */
    private static function open(): Builder
    {
        return ReturnRequest::query()->where('state', 'open');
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

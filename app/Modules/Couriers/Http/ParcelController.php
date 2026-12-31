<?php

namespace App\Modules\Couriers\Http;

use App\Http\Controllers\Controller;
use App\Modules\Couriers\Actions\CancelParcel;
use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\Actions\NotThere;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Couriers\Weight;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Http\OrderController;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderList;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Parcels: what can go, what is on its way, and what needs a person. */
final class ParcelController extends Controller
{
    public const MOST = 50;

    private const TABS = ['book', 'look', 'away'];

    public function index(Request $request, Shop $shop, CourierDesk $desk): Response
    {
        $tab = Typed::text($request, 'tab');
        $tab = in_array($tab, self::TABS, true) ? $tab : 'book';
        $waiting = Order::query()->whereIn('state', [OrderState::Confirmed, OrderState::Packed])
            ->whereNotIn('id', Parcel::query()->alive()->select('order_id'));

        $page = match ($tab) {
            // What is packed goes first.
            'book' => $waiting->clone()->orderByRaw("state = 'packed' desc")->orderByDesc('id')->simplePaginate(self::MOST),
            'look' => Parcel::query()->forAPerson()->with(['order', 'account'])->orderBy('id')->simplePaginate(self::MOST),
            default => Parcel::query()->away()->with(['order', 'account'])->orderByDesc('id')->simplePaginate(self::MOST),
        };
        $page->withQueryString();
        /** @var list<Order|Parcel> $items */
        $items = array_values($page->items());
        $member = $request->attributes->get('member');

        return Inertia::render('couriers/index', [
            'tab' => $tab,
            'counts' => fn () => ['book' => $waiting->count(), 'look' => Parcel::query()->forAPerson()->count(), 'away' => Parcel::query()->away()->count()],
            'orders' => $tab === 'book' ? $this->toBook(array_values(array_filter($items, fn ($item) => $item instanceof Order))) : [],
            'parcels' => $tab === 'book' ? [] : array_map($this->withOrder(...), array_values(array_filter($items, fn ($item) => $item instanceof Parcel))),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
            'accounts' => ParcelView::choices($desk),
            'batch' => fn () => $this->batch($request),
            'not_started' => $request->session()->get('not_started', []),
            'opens_orders' => $member instanceof Member && $member->may(Permission::Orders),
        ]);
    }

    /** Up to fifty at once. One that cannot go stops nobody else. */
    public function book(Request $request, Shop $shop, StartParcel $start): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['required', 'integer'], 'rows' => ['required', 'array', 'list', 'min:1', 'max:'.self::MOST],
            'rows.*.order' => ['required', 'integer', 'distinct'], 'rows.*.seen' => ['required', 'integer'],
            ...$this->parcelRules('rows.*.'),
        ]);
        $account = CourierAccount::query()->findOrFail((int) $data['account']);
        [$started, $not] = [[], []];
        $orders = $this->within($request)->whereKey(array_column($data['rows'], 'order'))->get()->keyBy('id');

        foreach ($data['rows'] as $row) {
            $order = $orders->get((int) $row['order']);
            if ($order === null) {
                $not[] = ['order' => (int) $row['order'], 'number' => null, 'name' => '', 'why' => __('orders.not_to_pack')];

                continue;
            }
            try {
                $started[] = $start($order->id, (int) $row['seen'], $account, (int) $row['weight'], $row['note'] ?? null, $row['area'] ?? null)->id;
            } catch (ParcelRefused $e) {
                $not[] = ['order' => $order->id, 'number' => $order->number, 'name' => $order->name, 'why' => ParcelView::refusal($e)];
            }
        }

        return redirect()->route('couriers', ['shop' => $shop, ...($started === [] ? [] : ['sent' => implode(',', $started)])])->with('not_started', $not);
    }

    /** One order, from its own page. */
    public function bookOne(Request $request, Shop $shop, int $order, StartParcel $start): RedirectResponse
    {
        $data = $request->validate(['account' => ['required', 'integer'], 'seen' => ['required', 'integer'], ...$this->parcelRules()]);
        $account = CourierAccount::query()->findOrFail((int) $data['account']);

        return $this->tryTo(fn () => $start($this->within($request)->findOrFail($order)->id, (int) $data['seen'], $account, (int) $data['weight'], $data['note'] ?? null, $data['area'] ?? null));
    }

    /** Given to a courier without us. */
    public function byHand(Request $request, Shop $shop, int $order, StartParcel $start): RedirectResponse
    {
        $data = $request->validate(['seen' => ['required', 'integer'], 'courier' => ['required', 'string', 'max:40'], 'code' => $this->codeRule()]);

        return $this->tryTo(fn () => $start->byHand($this->within($request)->findOrFail($order)->id, (int) $data['seen'], $data['courier'], $data['code']), 'couriers.code_saved');
    }

    public function cancel(Request $request, Shop $shop, int $parcel, CancelParcel $cancel): RedirectResponse
    {
        $request->validate(['phoned' => ['boolean']]);
        $found = Parcel::query()->with('account')->findOrFail($parcel);

        return $this->tryTo(fn () => $cancel($found, $request->boolean('phoned')), 'couriers.let_go');
    }

    /** "It is there with this code", or "it is not there". */
    public function settle(Request $request, Shop $shop, int $parcel, KeepAnswer $keep, NotThere $notThere): RedirectResponse
    {
        $data = $request->validate(['there' => ['required', 'boolean'], 'code' => ['exclude_unless:there,true,1', ...$this->codeRule()]]);
        $found = Parcel::query()->with('account')->findOrFail($parcel);

        return $this->tryTo(fn () => $request->boolean('there') ? $keep->settle($found->id, $data['code']) : $notThere($found));
    }

    public function looked(Shop $shop, int $parcel): RedirectResponse
    {
        // One that ended meanwhile needs no look any more.
        Parcel::query()->whereKey(Parcel::query()->findOrFail($parcel)->id)->alive()->update(['looked_at' => now()]);

        return back();
    }

    /** Delivery areas for a courier that wants one chosen. */
    public function areas(Request $request, Shop $shop, CourierDesk $desk): JsonResponse
    {
        $data = $request->validate(['account' => ['required', 'integer'], 'q' => ['required', 'string', 'min:2', 'max:60']]);
        $account = CourierAccount::query()->where('state', 'ready')->findOrFail((int) $data['account']);

        try {
            return response()->json(['areas' => $desk->for($account->courier)->areas($account, $data['q'])]);
        } catch (CourierFailed $e) {
            return response()->json(['message' => __("couriers.failed.$e->why")], 503);
        }
    }

    /**
     * @param  list<Order>  $orders
     * @return list<array<string, mixed>>
     */
    private function toBook(array $orders): array
    {
        $tried = Parcel::query()->with('account')->whereIn('order_id', array_map(fn (Order $order) => $order->id, $orders))->where(fn (Builder $either) => $either->where('state', 'refused')->orWhere(fn (Builder $over) => $over->ended()))
            // The one that counts comes last: a parcel the courier may still have weighs more than a refused one.
            ->orderByRaw("state = 'cancelled'")->orderBy('id')->get()->keyBy('order_id');

        $weights = Weight::of(array_map(fn (Order $order) => $order->id, $orders));

        return array_map(fn (Order $order) => [
            'id' => $order->id, 'number' => $order->number, 'seen' => $order->version, 'name' => $order->name, 'address' => $order->address,
            'collect' => $order->toCollect(), 'packed' => $order->state === OrderState::Packed,
            'weight' => $tried[$order->id]->weight ?? $weights[$order->id]['grams'], 'no_weight' => isset($tried[$order->id]) ? [] : $weights[$order->id]['missing'], 'heavy' => isset($tried[$order->id]) ? null : $weights[$order->id]['over'], 'why' => isset($tried[$order->id]) ? ParcelView::why($tried[$order->id]) : null,
        ], $orders);
    }

    /** @return array<string, mixed> */
    private function withOrder(Parcel $parcel): array
    {
        return [...ParcelView::one($parcel), 'order' => ['id' => $parcel->order->id, 'number' => $parcel->order->number, 'name' => $parcel->order->name, 'address' => $parcel->order->address]];
    }

    /**
     * What became of the parcels that were just sent off. The page asks again until none is open.
     *
     * @return array{open: int, booked: int, orders: list<int>, stopped: list<array<string, mixed>>}|null
     */
    private function batch(Request $request): ?array
    {
        $ids = array_slice(array_filter(explode(',', Typed::text($request, 'sent')), fn (string $id) => preg_match('/^[1-9]\d{0,17}$/D', $id) === 1), 0, self::MOST);
        if ($ids === []) {
            return null;
        }
        $parcels = Parcel::query()->with(['order', 'account'])->whereKey($ids)->whereIn('order_id', $this->within($request)->select('id'))->get();

        return [
            'open' => $parcels->where('state', 'booking')->count(), 'booked' => $parcels->where('state', 'booked')->count(),
            'orders' => array_values($parcels->where('state', 'booked')->map(fn (Parcel $parcel) => $parcel->order_id)->all()),
            'stopped' => array_map($this->withOrder(...), array_values($parcels->whereIn('state', ['refused', 'unsure'])->all())),
        ];
    }

    /**
     * Who may only book reaches what the tabs of this page show, and does not learn
     * that other orders exist.
     *
     * @return Builder<Order>
     */
    private function within(Request $request): Builder
    {
        return Order::query()->when(! OrderController::view($request)->all(), fn (Builder $query) => $query->where(fn (Builder $either) => $either
            ->whereIn('state', OrderList::TO_PACK)
            ->orWhereIn('id', Parcel::query()->away()->select('order_id'))
            ->orWhereIn('id', Parcel::query()->forAPerson()->select('order_id'))));
    }

    /** @param Closure(): mixed $work */
    private function tryTo(Closure $work, ?string $note = null): RedirectResponse
    {
        try {
            $work();
        } catch (ParcelRefused $e) {
            throw ValidationException::withMessages([match ($e->reason) {
                'old_page', 'step' => 'seen', 'code_used' => 'code', 'area' => 'area', default => 'parcel'
            } => ParcelView::refusal($e)]);
        }

        return $note === null ? back() : back()->with('note', __($note));
    }

    /** @return array<string, list<string>> */
    private function parcelRules(string $in = ''): array
    {
        return [
            "{$in}weight" => ['required', 'integer', 'min:1', 'max:30000'], "{$in}note" => ['nullable', 'string', 'max:200'],
            "{$in}area" => ['nullable', 'array:id,name'], "{$in}area.id" => ["required_with:{$in}area", 'string', 'regex:/^\d{1,20}$/D'], "{$in}area.name" => ["required_with:{$in}area", 'string', 'max:80'],
        ];
    }

    /** @return list<string> */
    private function codeRule(): array
    {
        return ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.:\/ -]+$/D'];
    }
}

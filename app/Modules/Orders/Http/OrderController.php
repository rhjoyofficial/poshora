<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QuietWords;
use App\Modules\Calls\CallBox;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Couriers\Http\ParcelView;
use App\Modules\Messages\Http\NewsBox;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Advance;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderList;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Actions\WriteByHand;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Returns\Http\ReturnController;
use App\Modules\Returns\Waiting;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use App\Support\Typed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The list of orders and one order beside it. */
final class OrderController extends Controller
{
    public function index(Request $request, Shop $shop, OrderList $list): Response
    {
        return $this->page($request, $shop, $list, null);
    }

    public function show(Request $request, Shop $shop, int $order, OrderList $list): Response
    {
        return $this->page($request, $shop, $list, $this->find($request, $order));
    }

    public function move(Request $request, Shop $shop, int $order, MoveOrder $move): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::enum(OrderState::class)], 'seen' => ['required', 'integer'],
            'without' => ['boolean'], 'note' => ['nullable', 'string', 'max:200'],
        ]);
        $found = $this->within($request)->find($order);
        if ($found === null) {
            // For somebody who packs, an order that has moved on is gone, like one that never was.
            abort_if(self::view($request)->all(), 404);

            return redirect()->route('orders', $shop)->with('note', __('orders.not_to_pack'));
        }
        $to = OrderState::from($data['to']);

        try {
            // An old page ends here. What is allowed is decided for this very version, and the
            // action looks at the version again with the order locked, so no step slips between.
            if ((int) $data['seen'] !== $found->version) {
                throw new OrderRefused('old_page');
            }
            if (! in_array($to, $found->state->next(), true)) {
                throw new OrderRefused('step');
            }
            abort_unless(in_array($to, self::view($request)->steps($found->state), true), 403);

            $moved = $move($found->id, $to, (int) $data['seen'], $request->boolean('without'), $data['note'] ?? null);
        } catch (OrderRefused $e) {
            throw ValidationException::withMessages([$e->reason === 'old_page' || $e->reason === 'step' ? 'seen' : 'order' => Refusal::text($e, $order)]);
        }

        return self::backTo($request, $shop, $moved)->with('note', __("orders.moved.$to->value", ['number' => $moved->number]));
    }

    /** Things that happened around an order and change nothing in it. */
    public function happened(Request $request, Shop $shop, int $order): RedirectResponse
    {
        $what = $request->validate(['what' => ['required', Rule::in(['no_answer', 'asked'])]])['what'];

        $found = DB::transaction(function () use ($order, $what): Order {
            $found = Order::query()->lockForUpdate()->findOrFail($order);
            if ($what === 'asked') {
                $due = Advance::due($found, ShopFront::mine(), BuyerHistory::of([$found->phone])[$found->phone]);
                if ($due === 0 || PayClaim::waiting()->where('order_id', $found->id)->exists()) {
                    return $found;
                }
                $found->update(['asked_advance' => $due + $found->paid]);
            }
            History::add($found, $what);
            // A shop that sorts its calls by it gets the mark with the same tap.
            if ($what === 'no_answer' && $found->mark === null && Mark::NoAnswer->fits($found->state) && in_array($what, ShopFront::mine()->marks, true)) {
                $found->update(['mark' => Mark::NoAnswer]);
            }

            return $found;
        });

        return self::backTo($request, $shop, $found);
    }

    public function pay(Request $request, Shop $shop, int $order, WriteByHand $write): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:20'], 'how' => ['required', Rule::in(OrderPayment::WAYS)],
            'reference' => ['nullable', 'string', 'max:60'], 'back' => ['boolean'], 'again' => ['boolean'], 'key' => ['required', 'uuid'],
        ]);
        $amount = Money::read($data['amount']);
        if ($amount === null || $amount === 0) {
            throw ValidationException::withMessages(['amount' => __('products.money_wrong')]);
        }

        try {
            $paid = $write($order, $request->boolean('back') ? -$amount : $amount, $data['how'], $data['reference'] ?? null, $data['key'], $request->boolean('again'));
        } catch (OrderRefused $e) {
            if ($e->reason === 'written') {
                $at = WriteByHand::standsAt((string) ($data['reference'] ?? ''));
                throw ValidationException::withMessages(['again' => __('payments.again.'.match (true) {
                    $at === null => WriteByHand::wentBack((string) ($data['reference'] ?? '')) ? 'went_back' : 'shop', $at->id === $order => 'same', default => 'other',
                }, ['number' => $at->number ?? ''])]);
            }
            throw ValidationException::withMessages(['amount' => Refusal::text($e)]);
        }

        return self::backTo($request, $shop, $paid)->with('note', __('orders.payment_saved'));
    }

    private function page(Request $request, Shop $shop, OrderList $list, ?Order $order): Response
    {
        $view = self::view($request);
        $search = ProductController::searched($request);
        $states = $view->all() ? OrderState::cases() : OrderList::TO_PACK;
        $tab = OrderState::tryFrom(Typed::text($request, 'tab')) ?? $order?->state;
        $tab = $tab !== null && in_array($tab, $states, true) ? $tab : $states[0];

        $tags = $view->all() ? Tag::query()->where('kind', 'order')->orderByRaw('lower(name)')->get(['id', 'name']) : collect();
        $tag = $tags->firstWhere('id', (int) Typed::text($request, 'tag'));
        $mark = $view->all() ? Mark::tryFrom(Typed::text($request, 'mark')) : null;
        // A tag is looked for like a word: in every state.
        $page = $list->page($search === '' && $tag === null ? [$tab] : $states, $search, $mark, $tag?->id);
        $keep = array_filter(['tab' => $tab->value, 'q' => QuietWords::asked($request, $search), 'mark' => $mark?->value, 'tag' => $tag?->id, 'page' => $page->currentPage() > 1 ? $page->currentPage() : null]);
        $page->setPath(route('orders', $shop, false))->appends(array_diff_key($keep, ['page' => 0]));

        // One that was switched off still finds the orders that have it.
        $marks = $view->all() ? [...$view->front()->marks, ...Order::query()->whereNotNull('mark')->distinct()->toBase()->pluck('mark')->all(), ...($tab === OrderState::Delivered && Order::query()->whereNotNull('came_back')->exists() ? [Mark::Part->value] : [])] : [];

        return Inertia::render('orders/index', [
            'tab' => $tab->value, 'search' => $search, 'keep' => http_build_query($keep),
            'counts' => array_intersect_key($list->counts(), array_flip(array_map(fn (OrderState $state) => $state->value, $states))),
            'marks' => $view->all() ? array_values(array_filter(Mark::values(), fn (string $one) => Mark::from($one)->fits($tab) && (in_array($one, $marks, true) || $one === $mark?->value))) : [],
            'mark' => $mark?->value, 'tags' => $tags->map(fn (Tag $one) => ['id' => $one->id, 'name' => $one->name])->all(), 'tag' => $tag?->id,
            'unfinished' => $view->all() ? UnfinishedOrder::query()->count() : null,
            'rows' => $view->rows(array_values($page->items())),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
            'order' => $order === null ? null : $view->one($order, $shop),
            'courier' => fn () => $order === null ? null : ParcelView::box($order, $view),
            'earned' => fn () => $order === null ? null : $view->earned($order),
            'asked' => fn () => $order === null || ! $view->all() ? [] : ReturnController::of($order),
            'asking' => $view->all() ? Waiting::toAnswer()->count() : 0,
            'sms' => fn () => $order === null || ! $view->all() ? null : NewsBox::of($order, $shop),
            'calls' => fn () => $order === null ? null : CallBox::of($request, array_values(array_filter([$order->phone, $order->phone2])), $order->id),
        ]);
    }

    public static function backTo(Request $request, Shop $shop, Order $order): RedirectResponse
    {
        // The list beside the order stays where it was.
        parse_str(Typed::text($request, 'keep'), $keep);

        return redirect()->route('orders.show', ['shop' => $shop, 'order' => $order->id, ...array_filter(array_intersect_key($keep, ['tab' => 0, 'q' => 0, 'page' => 0, 'mark' => 0, 'tag' => 0]), is_string(...))]);
    }

    /** Somebody who only packs does not learn that other orders exist. */
    private function find(Request $request, int $id): Order
    {
        return $this->within($request)->findOrFail($id);
    }

    /** @return Builder<Order> */
    private function within(Request $request): Builder
    {
        return Order::query()->when(! self::view($request)->all(), fn (Builder $query) => $query->whereIn('state', OrderList::TO_PACK));
    }

    public static function view(Request $request): OrderView
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member, 403);

        return new OrderView($member);
    }
}

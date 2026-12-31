<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Actions\TagOrder;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Models\FollowUp;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\OrderList;
use App\Modules\Orders\TagNames;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Day;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** What people write around an order to find it again: a mark, tags and a day to come back to it. */
final class AroundController extends Controller
{
    /** Nobody plans a call further away than this. */
    private const MOST_DAYS = 366;

    public function mark(Request $request, Shop $shop, int $order): RedirectResponse
    {
        $data = $request->validate(['mark' => ['nullable', Rule::enum(Mark::class)], 'seen' => ['required', 'integer']]);
        $mark = isset($data['mark']) ? Mark::from($data['mark']) : null;

        $found = DB::transaction(function () use ($order, $mark, $data): Order {
            $found = Order::query()->lockForUpdate()->findOrFail($order);
            if ($found->version !== (int) $data['seen']) {
                throw ValidationException::withMessages(['seen' => __('orders.refused.old_page')]);
            }
            self::put($found, $mark);

            return $found;
        });

        return OrderController::backTo($request, $shop, $found);
    }

    /** @param Order $order locked by the caller */
    public static function put(Order $order, ?Mark $mark): void
    {
        if ($order->mark === $mark) {
            return;
        }
        if ($mark !== null && ($mark === Mark::Part || ! $mark->fits($order->state) || ! in_array($mark->value, ShopFront::mine()->marks, true))) {
            throw ValidationException::withMessages(['seen' => __('orders.mark_off')]);
        }
        $order->update(['mark' => $mark]);
        History::add($order, $mark === null ? 'mark_off' : "mark_$mark->value");
    }

    public function tags(Request $request, Shop $shop, int $order, TagOrder $tag): RedirectResponse
    {
        $data = $request->validate(['names' => ['present', 'array', 'list', 'max:'.TagNames::MOST], 'names.*' => ['string', 'max:'.Tag::LONGEST]]);
        $tag($order, array_values($data['names']));

        return OrderController::backTo($request, $shop, Order::query()->findOrFail($order));
    }

    public function later(Request $request, Shop $shop, int $order): RedirectResponse
    {
        $data = $request->validate(['day' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:200']]);
        $start = Day::start($data['day']);
        if ($start === null || $data['day'] < self::today() || $start->isAfter(now()->addDays(self::MOST_DAYS))) {
            throw ValidationException::withMessages(['day' => __('orders.later_day')]);
        }

        $found = DB::transaction(function () use ($order, $data): Order {
            $found = Order::query()->lockForUpdate()->findOrFail($order);
            $before = FollowUp::query()->find($found->id);
            $new = ['due_on' => $data['day'], 'note' => $data['note'] ?? null];
            if ($before?->only('due_on', 'note') !== $new) {
                FollowUp::query()->updateOrCreate(['order_id' => $found->id], [...$new, 'by_name' => History::person()]);
                // The day is written as the database keeps it; the page says it in the words of the reader.
                History::add($found, 'later', trim($data['day'].' '.($data['note'] ?? '')));
            }

            return $found;
        });

        return OrderController::backTo($request, $shop, $found);
    }

    public function done(Request $request, Shop $shop, int $order): RedirectResponse
    {
        $found = DB::transaction(function () use ($order): Order {
            $found = Order::query()->lockForUpdate()->findOrFail($order);
            if (FollowUp::query()->whereKey($found->id)->delete() > 0) {
                History::add($found, 'later_done');
            }

            return $found;
        });

        return $request->boolean('list') ? redirect()->route('orders.later', $shop) : OrderController::backTo($request, $shop, $found);
    }

    public function index(): Response
    {
        $page = FollowUp::query()->whereHas('order')->with('order')->orderBy('due_on')->orderBy('order_id')->simplePaginate(OrderList::PER_PAGE);

        return Inertia::render('orders/later', [
            'rows' => array_map(fn (FollowUp $one) => [
                'id' => $one->order_id, 'number' => $one->order->number, 'name' => $one->order->name, 'phone' => Phone::local($one->order->phone),
                'state' => $one->order->state->value, 'day' => $one->due_on, 'note' => $one->note, 'by' => $one->by_name,
            ], $page->items()),
            'today' => self::today(), 'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public static function today(): string
    {
        return Day::first(now());
    }
}

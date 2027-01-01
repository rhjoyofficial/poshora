<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Calls\CallBox;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerNote;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderList;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $search = ProductController::searched($request);
        $page = Customer::query()
            ->when($search !== '', fn (Builder $query) => OrderList::search($query, $search, numbers: false))
            ->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(OrderList::PER_PAGE)->withQueryString();
        $phones = array_values(array_map(fn (Customer $customer) => $customer->phone, $page->items()));
        $history = BuyerHistory::of($phones);
        $orders = Order::query()->toBase()->whereIn('phone', $phones)->groupBy('phone')->selectRaw('phone, count(*) as orders, max(created_at) as last')->get()->keyBy('phone');

        return Inertia::render('orders/customers', [
            'search' => $search,
            'rows' => array_map(fn (Customer $customer) => [
                'id' => $customer->id, 'name' => $customer->name, 'phone' => Phone::local($customer->phone),
                'orders' => (int) ($orders->get($customer->phone)->orders ?? 0), 'took' => $history[$customer->phone]->took, 'parcels' => $history[$customer->phone]->parcels(),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function show(Request $request, Shop $shop, int $customer): Response
    {
        $found = Customer::query()->findOrFail($customer);
        $history = BuyerHistory::of([$found->phone])[$found->phone];
        $all = Order::query()->where('phone', $found->phone);
        $page = (clone $all)->with('lines')->orderByDesc('id')->simplePaginate(OrderList::PER_PAGE);

        return Inertia::render('orders/customer', [
            'customer' => [
                'id' => $found->id, 'name' => $found->name, 'phone' => Phone::local($found->phone), 'address' => (clone $all)->orderByDesc('id')->value('address'),
                'bought' => (int) (clone $all)->where('state', 'delivered')->sum('total'), 'took' => $history->took, 'parcels' => $history->parcels(),
                'first' => (clone $all)->orderBy('id')->first()?->created_at->toIso8601String(),
                'no_sms' => NoMessage::query()->where('phone', $found->phone)->value('by'),
            ],
            'orders' => array_map(fn (Order $order) => [
                'id' => $order->id, 'number' => $order->number, 'state' => $order->state->value, 'total' => $order->total, 'at' => $order->created_at->toIso8601String(),
                'goods' => $order->lines->map(fn ($line) => implode(', ', array_filter([$line->name, $line->label])))->all(),
                'photo' => ($path = $order->lines->first()?->photo) === null ? null : PhotoStore::url($path, 320),
            ], $page->items()),
            'notes' => $found->notes()->limit(50)->get()->map(fn (CustomerNote $note) => ['id' => $note->id, 'text' => $note->text, 'by' => $note->by_name, 'at' => $note->created_at->toIso8601String()]),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
            'calls' => fn () => CallBox::of($request, array_values(array_unique([$found->phone, ...Order::query()->where('customer_id', $found->id)->whereNotNull('phone2')->distinct()->pluck('phone2')->all()]))),
        ]);
    }

    public function note(Request $request, Shop $shop, int $customer): RedirectResponse
    {
        $text = $request->validate(['text' => ['required', 'string', 'max:300']], attributes: ['text' => __('ui.customer.note')])['text'];
        // Notes stand in a list, one line each.
        $text = Words::clean($text);
        CustomerNote::query()->create(['customer_id' => Customer::query()->findOrFail($customer)->id, 'text' => $text, 'by_name' => History::person()]);

        return back()->with('note', __('seller.saved'));
    }

    /** Whether this buyer gets SMS from the shop. A "no" of the buyer's own is not undone here. */
    public function sms(Request $request, Shop $shop, int $customer): RedirectResponse
    {
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $phone = Customer::query()->findOrFail($customer)->phone;

        if (! $on) {
            NoMessage::stop($phone, 'shop');
        } elseif (NoMessage::query()->where('phone', $phone)->where('by', 'shop')->delete() === 0 && NoMessage::query()->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['on' => __('messages.buyer_said_no')]);
        }

        return back()->with('note', __($on ? 'messages.turned_on' : 'messages.turned_off'));
    }
}

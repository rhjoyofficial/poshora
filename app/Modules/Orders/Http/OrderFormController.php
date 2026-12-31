<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\FromChat;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\Places;
use App\Modules\Orders\ReadMessage;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Typed;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** One form for a new order, an order from a message and a change. */
final class OrderFormController extends Controller
{
    /** The most a delivery may cost: 10,000 taka, as in the database. */
    private const MOST_DELIVERY = 1_000_000;

    public function create(Request $request): Response
    {
        $left = $request->integer('from') > 0 ? UnfinishedOrder::query()->find($request->integer('from')) : null;
        $known = $request->integer('customer') > 0 && OrderController::view($request)->history() ? Customer::query()->find($request->integer('customer')) : null;
        $last = $known === null ? null : Order::query()->where('phone', $known->phone)->orderByDesc('id')->first();
        $address = $left->address ?? $last->address ?? '';

        return $this->form($request, null, [
            // Without one the page makes its own, a new one each time it is opened, also with the back button.
            'key' => $left->once_key ?? '',
            'name' => $left->name ?? $known->name ?? '',
            'phone' => Phone::local($left->phone ?? $known?->phone), 'phone2' => '',
            'address' => $address, 'area' => $last->area ?? Places::area($address) ?? '', 'note' => '', 'delivery' => '', 'lowered' => '',
        ], $left === null ? [] : Basket::of($left->basket)->lines);
    }

    public function message(Request $request): Response
    {
        return $this->form($request, null, [
            'key' => '', 'name' => '', 'phone' => '', 'phone2' => '', 'address' => '', 'area' => '', 'note' => '', 'delivery' => '', 'lowered' => '',
        ], [], true, $this->chat($request, $request->integer('chat')));
    }

    /** The talk an order comes from. Only for somebody who may read it. */
    private function chat(Request $request, int $id): ?Chat
    {
        $member = $request->attributes->get('member');

        return $id > 0 && $member instanceof Member && $member->may(Permission::Inbox) ? Chat::query()->findOrFail($id) : null;
    }

    public function edit(Request $request, Shop $shop, int $order): Response|RedirectResponse
    {
        $found = Order::query()->with('lines')->findOrFail($order);
        if (! $found->state->isOpen()) {
            return redirect()->route('orders.show', [$shop, $found->id]);
        }

        return $this->form($request, $found, [
            'key' => '', 'name' => $found->name, 'phone' => Phone::local($found->phone), 'phone2' => Phone::local($found->phone2), 'address' => $found->address, 'area' => $found->area,
            'note' => (string) $found->note, 'delivery' => Money::show($found->delivery), 'lowered' => $found->lowered === 0 ? '' : Money::show($found->lowered),
        ], $found->pieces());
    }

    public function store(Request $request, Shop $shop, WriteOrder $write): RedirectResponse
    {
        $typed = $this->typed($request);
        $data = $request->validate(['key' => ['required', 'uuid'], 'source' => ['required', Rule::in(['hand', 'message'])], 'chat' => ['nullable', 'integer']]);
        $id = (int) ($data['chat'] ?? 0);
        $member = $request->attributes->get('member');
        $mayRead = $member instanceof Member && $member->may(Permission::Inbox);

        return $this->saved($shop, fn () => DB::transaction(function () use ($write, $typed, $data, $id, $mayRead): Order {
            // The talk may have been deleted while the form was open. The order matters more than the link to it.
            $chat = $id > 0 && $mayRead ? Chat::query()->sharedLock()->find($id) : null;
            $order = $write->take($typed, $data['source'] === 'message' ? 'message' : 'hand', $data['key']);
            $chat === null || $order->chat_id !== null ?: $order->update(['chat_id' => $chat->id, 'campaign_id' => $order->campaign_id ?? $chat->campaignNow()]);

            return $order;
        }), 'orders.taken');
    }

    public function update(Request $request, Shop $shop, int $order, WriteOrder $write): RedirectResponse
    {
        $typed = $this->typed($request);
        $seen = (int) $request->validate(['seen' => ['required', 'integer']])['seen'];

        return $this->saved($shop, fn () => $write->change($order, $seen, $typed), 'orders.changed', $order);
    }

    /** Products to choose from while typing, or the newest prices of what is chosen. */
    public function goods(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'ids' => ['nullable', 'array', 'max:20'], 'ids.*' => ['integer']]);
        $like = '%'.addcslashes($data['q'] ?? '', '%_\\').'%';

        $found = $this->variants()
            ->where('active', true)->whereHas('product', fn (Builder $product) => $product->where('status', 'live'))
            ->when(isset($data['ids']), fn (Builder $query) => $query->whereKey(array_map(intval(...), $data['ids'])))
            ->when(isset($data['q']), fn (Builder $query) => $query->where(fn (Builder $either) => $either->where('sku', 'ilike', $like)
                ->orWhereRaw("concat_ws(' ', (select p.name from products p where p.id = variants.product_id), option1, option2) ilike ?", [$like])))
            ->orderByDesc('product_id')->orderBy('position')->limit(20)->get();

        return response()->json($found->map(fn (Variant $variant) => self::good($variant)));
    }

    public function read(Request $request, ReadMessage $read): JsonResponse
    {
        $body = $request->validate(['body' => ['required', 'string', 'max:'.ReadMessage::LONGEST]])['body'];
        $found = $read($body);
        $ids = [...array_column($found['lines'], 'id'), ...$found['maybe']];
        $goods = $this->variants()->whereKey($ids)->get()->keyBy('id');

        return response()->json([
            'name' => $found['name'], 'phone' => Phone::local($found['phone']), 'other' => Phone::local($found['other']), 'address' => $found['address'], 'area' => $found['area'],
            'lines' => array_map(fn (array $line) => [...self::good($goods->findOrFail($line['id'])), 'pieces' => $line['pieces']], $found['lines']),
            'maybe' => array_map(fn (int $id) => self::good($goods->findOrFail($id)), $found['maybe']),
        ]);
    }

    /** What this shop knows about a phone number. Sent in the body, so it stands in no address line. */
    public function buyer(Request $request): JsonResponse
    {
        $phone = Phone::normalise(Typed::text($request, 'phone'));
        if ($phone === null) {
            return response()->json(null);
        }
        $last = Order::query()->where('phone', $phone)->orderByDesc('id')->first();

        return response()->json([
            'name' => $last?->name, 'address' => $last?->address, 'area' => $last?->area,
            'history' => OrderView::said(BuyerHistory::of([$phone])[$phone], ShopFront::mine()),
        ]);
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<int, int>  $pieces
     */
    private function form(Request $request, ?Order $order, array $values, array $pieces, bool $message = false, ?Chat $chat = null): Response
    {
        $front = ShopFront::mine();
        $goods = $this->variants()->whereKey(array_keys($pieces))->get()->keyBy('id');
        $coupon = $order?->coupon_id === null ? null : Coupon::query()->find($order->coupon_id);
        $lines = [];

        foreach ($pieces as $id => $number) {
            $variant = $goods->get($id);
            $agreed = $order?->lines->firstWhere('variant_id', $id);
            // Something from a left checkout may no longer be on sale.
            if ($variant === null || ($agreed === null && (! $variant->active || $variant->product->status !== 'live'))) {
                continue;
            }
            $good = self::good($variant);
            // What this order keeps for itself counts as free for it.
            $kept = $order?->state->value === 'confirmed' && $good['free'] !== null ? $number : 0;
            $lines[] = [...$good, 'pieces' => $number, ...($agreed instanceof OrderLine ? ['price' => $agreed->price, 'agreed' => true] : []), ...($kept > 0 ? ['free' => $good['free'] + $kept] : [])];
        }

        return Inertia::render('orders/form', [
            'values' => $values, 'lines' => $lines, 'fromMessage' => $message,
            'chat' => $chat === null ? null : ['id' => $chat->id, 'name' => $chat->name, 'phone' => Phone::normalise((string) $chat->phone) === null ? '' : Phone::local($chat->phone), 'words' => FromChat::words($chat)],
            'order' => $order === null ? null : ['id' => $order->id, 'number' => $order->number, 'version' => $order->version, 'paid' => $order->paid],
            'coupon' => $coupon === null ? null : ['code' => $coupon->code, 'kind' => $coupon->kind, 'value' => $coupon->value, 'least' => $coupon->least_total],
            'charges' => ['dhaka' => $front->delivery_dhaka, 'outside' => $front->delivery_outside, 'free_from' => $front->free_from],
            'mayHistory' => OrderController::view($request)->history(),
        ]);
    }

    private function saved(Shop $shop, callable $work, string $note, ?int $changing = null): RedirectResponse
    {
        try {
            $order = $work();
        } catch (OrderRefused $e) {
            $key = match ($e->reason) {
                'old_page', 'step' => 'seen', 'changed' => 'total', 'lowered' => 'lowered', 'delivery' => 'delivery', 'twice' => 'key', default => 'order'
            };
            throw ValidationException::withMessages([$key => Refusal::text($e, $changing)]);
        }

        return redirect()->route('orders.show', [$shop, $order->id])->with('note', __($note, ['number' => $order->number]));
    }

    private function typed(Request $request): StaffOrder
    {
        // Every rule sits in one list, so the person sees all the problems at once.
        $money = function (string $field, mixed $value, Closure $fail): void {
            $read = is_string($value) ? Money::read($value) : null;
            match (true) {
                $read === null => $fail(__('products.money_wrong')),
                $field === 'delivery' && $read > self::MOST_DELIVERY => $fail(__('seller.delivery_most')),
                default => null,
            };
        };
        $phone = fn (string $field, mixed $value, Closure $fail) => is_string($value) && Phone::normalise($value) !== null ? null : $fail(__('auth.phone_wrong'));

        $other = fn (string $field, mixed $value, Closure $fail) => is_string($value) && Phone::normalise($value) === Phone::normalise(Typed::text($request, 'phone')) ? $fail(__('orders.phone_same')) : null;

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'], 'phone' => ['bail', 'required', 'string', 'max:30', $phone], 'phone2' => ['bail', 'nullable', 'string', 'max:30', $phone, $other], 'address' => ['required', 'string', 'min:5', 'max:300'],
            'area' => ['required', Rule::in(['dhaka', 'outside'])], 'note' => ['nullable', 'string', 'max:300'],
            'delivery' => ['bail', 'nullable', 'string', 'max:20', $money], 'lowered' => ['bail', 'nullable', 'string', 'max:20', $money], 'total' => ['required', 'integer'],
            'lines' => ['required', 'array', 'list', 'max:'.Basket::MOST_LINES], 'lines.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.pieces' => ['required', 'integer', 'min:1', 'max:'.Basket::MOST_PIECES],
        ], ['area.required' => __('seller.choose_area'), 'lines.required' => __('seller.choose_goods')], ['address' => __('seller.the_address'), 'note' => __('ui.order.note'), 'lines' => __('ui.order.goods')]);

        return new StaffOrder(
            new Buyer($data['name'], (string) Phone::normalise($data['phone']), $data['address'], $data['area'] === 'dhaka' ? 'dhaka' : 'outside', $data['note'] ?? null, Phone::normalise($data['phone2'] ?? null)),
            Basket::of(array_column($data['lines'], 'pieces', 'id')), isset($data['delivery']) ? Money::read($data['delivery']) : null, isset($data['lowered']) ? (int) Money::read($data['lowered']) : 0, (int) $data['total'],
        );
    }

    /** @return Builder<Variant> */
    private function variants(): Builder
    {
        return Variant::query()->with(['level', 'product.photos']);
    }

    /** @return array{id: int, name: string, label: string, photo: string|null, price: int, free: int|null} */
    private static function good(Variant $variant): array
    {
        return [
            'id' => $variant->id, 'name' => $variant->product->name, 'label' => $variant->label(), 'photo' => $variant->product->photos->first()?->url(320),
            'price' => $variant->offer_price ?? $variant->price, 'free' => $variant->free(),
        ];
    }
}

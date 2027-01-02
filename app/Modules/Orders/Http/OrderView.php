<?php

namespace App\Modules\Orders\Http;

use App\Http\Middleware\QuietWords;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\TakePart;
use App\Modules\Orders\Advance;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\OrderList;
use App\Modules\Orders\Twins;
use App\Modules\Payments\Http\ClaimBox;
use App\Modules\Payments\Http\PayBox;
use App\Modules\Profit\Http\Earned;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Http\WooView;
use App\Support\Hosts;
use App\Support\Money;
use App\Support\Phone;

/** What one person may see of an order. What is not for them is not sent to the page at all. */
final class OrderView
{
    private ?ShopFront $front = null;

    /** @var array<string, BuyerHistory> phone => what is known of it, for the list and the order beside it */
    private array $known = [];

    public function __construct(private readonly Member $member) {}

    /** Asked for once, because a page needs it in many places. */
    public function front(): ShopFront
    {
        return $this->front ??= ShopFront::mine();
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, BuyerHistory>
     */
    private function known(array $phones): array
    {
        $new = array_values(array_diff(array_unique($phones), array_keys($this->known)));

        return $this->known += $new === [] ? [] : BuyerHistory::of($new);
    }

    /** @return array{sales: int, goods: int|null, charge: int|null, source: string|null, pay: int, left: int|null, sure: bool}|null */
    public function earned(Order $order): ?array
    {
        return Earned::of($order, $this->member);
    }

    public function all(): bool
    {
        return $this->member->may(Permission::Orders);
    }

    public function history(): bool
    {
        return $this->all() && $this->member->may(Permission::Customers);
    }

    public function books(): bool
    {
        return $this->member->may(Permission::Couriers);
    }

    /** @return list<OrderState> the next steps this person may take */
    public function steps(OrderState $from): array
    {
        return array_values(array_filter($from->next(), fn (OrderState $to) => match (true) {
            $from->corrects($to) => $this->all() && in_array($this->member->role, [Role::Owner, Role::Manager], true),
            $this->all() => true,
            default => [$from, $to] === [OrderState::Confirmed, OrderState::Packed] || [$from, $to] === [OrderState::Packed, OrderState::Confirmed],
        }));
    }

    /**
     * For a shop that uses this step, and whenever a courier speaks of it. After "delivered" it
     * changes what was sold, as every correction does.
     */
    public function mayPart(Order $order): bool
    {
        return $this->all() && $order->came_back === null && array_sum($order->pieces()) > 1
            && ($order->state === OrderState::Sent || $order->state === OrderState::Delivered && in_array($this->member->role, [Role::Owner, Role::Manager], true))
            && (in_array(Mark::Part->value, $this->front()->marks, true) || self::courierSaysPart($order));
    }

    private static function courierSaysPart(Order $order): bool
    {
        return Parcel::query()->alive()->where('order_id', $order->id)->where('phase', Phase::Part)->exists();
    }

    /** @return array{may: bool, told: bool, pieces: int, waits: bool, opens: bool, asked: int, over: int}|null */
    private function part(Order $order): ?array
    {
        $may = $this->mayPart($order);
        if (! $may && $order->came_back === null) {
            return null;
        }

        return [
            'may' => $may, 'told' => $may && self::courierSaysPart($order), 'pieces' => array_sum($order->came_back ?? []),
            // For the question what the rider was sent for, and afterwards what the buyer gave too much.
            'asked' => $may ? TakePart::asked($order) : 0, 'over' => $order->came_back === null ? 0 : max(0, $order->total - $order->dueWithout($order->came_back)),
            'waits' => $order->came_back !== null && ReturnCheck::query()->where('order_id', $order->id)->doesntExist(), 'opens' => $this->member->may(Permission::Packing),
        ];
    }

    /**
     * @param  list<Order>  $orders
     * @return list<array<string, mixed>>
     */
    public function rows(array $orders): array
    {
        $history = $this->history() ? $this->known(array_map(fn (Order $order) => $order->phone, $orders)) : [];
        $twins = $this->all() ? Twins::of(array_map(fn (Order $order) => $order->id, $orders)) : [];

        return array_map(fn (Order $order) => [
            'id' => $order->id, 'number' => $order->number, 'name' => $order->name, 'address' => $order->address,
            'state' => $order->state->value, 'at' => $order->created_at->toIso8601String(),
            'amount' => $this->all() ? $order->total : $order->toCollect(), 'mark' => $order->came_back === null ? $order->mark?->value : Mark::Part->value,
            ...($this->all() ? [
                'paid' => $order->paid > 0, 'twins' => count($twins[$order->id] ?? []),
                'returned' => ($history[$order->phone] ?? null)->returned ?? 0,
            ] : []),
        ], $orders);
    }

    /** @return array<string, mixed> */
    public function one(Order $order, Shop $shop): array
    {
        $order->load(['lines', ...($this->all() ? ['events', 'payments', 'tags', 'followUp'] : [])]);
        // What the buyer kept of a part stays sold, so such an order cannot come back as a whole.
        $next = array_filter($this->steps($order->state), fn (OrderState $to) => $order->came_back === null || $to !== OrderState::Returned);
        $steps = array_values(array_map(fn (OrderState $to) => $to->value, $next));

        $seen = [
            'id' => $order->id, 'number' => $order->number, 'state' => $order->state->value, 'version' => $order->version,
            'name' => $order->name, 'phone' => Phone::local($order->phone), 'phone2' => $order->phone2 === null ? null : Phone::local($order->phone2), 'mark' => $order->mark?->value, 'address' => $order->address, 'area' => $order->area, 'note' => $order->note,
            'at' => $order->created_at->toIso8601String(), 'collect' => $order->toCollect(), 'steps' => $steps,
        ];
        if (! $this->all()) {
            return [...$seen, 'lines' => $order->lines->map(fn (OrderLine $line) => $this->line($line))->all()];
        }

        $waits = in_array($order->state, [OrderState::New, OrderState::Confirmed, OrderState::Packed], true);
        $free = $order->state === OrderState::New ? $this->free($order) : [];
        $history = $this->known([$order->phone])[$order->phone];
        $around = OrderList::around($order);
        $ask = Advance::due($order, $this->front(), $history);

        return [
            ...$seen,
            'source' => $order->source, 'woo' => WooView::order($order), 'subtotal' => $order->subtotal, 'discount' => $order->discount, 'coupon' => $order->coupon_code,
            'lowered' => $order->lowered, 'delivery' => $order->delivery, 'total' => $order->total, 'paid' => $order->paid,
            'untaken' => $order->untaken, 'part' => $this->part($order),
            'may_bin' => in_array($order->state, [OrderState::New, OrderState::Cancelled], true) && $order->payments->isEmpty(),
            'open' => $order->state->isOpen(), 'may_pay' => $waits && $order->toCollect() > 0,
            'lines' => $order->lines->map(fn (OrderLine $line) => [
                ...$this->line($line), 'price' => $line->price, 'back' => $order->came_back[$line->variant_id] ?? 0,
                ...(array_key_exists($line->variant_id, $free) ? ['free' => $free[$line->variant_id]] : []),
            ])->all(),
            // What came through a payment company stands in "tries", with everything that belongs to it.
            'payments' => $order->payments->whereNull('try_id')->whereNull('back_id')->values()->map(fn (OrderPayment $pay) => [
                'id' => $pay->id, 'amount' => $pay->amount, 'how' => $pay->how, 'reference' => $pay->reference, 'by' => $pay->by_name, 'at' => $pay->created_at->toIso8601String(),
            ])->all(),
            'tries' => PayBox::of($order, $this->member), 'claims' => ClaimBox::of($order),
            'events' => $order->events->reverse()->values()->map(fn (OrderEvent $event) => [
                'id' => $event->id, 'kind' => $event->kind, 'by' => $event->by_name, 'note' => $event->note, 'at' => $event->created_at->toIso8601String(),
            ])->all(),
            'marks' => array_values(array_filter($this->front()->marks, fn (string $one) => $one !== Mark::Part->value && Mark::from($one)->fits($order->state))),
            'tags' => $order->tags->map(fn (Tag $tag) => $tag->name)->all(),
            'later' => $order->followUp === null ? null : ['day' => $order->followUp->due_on, 'note' => $order->followUp->note, 'by' => $order->followUp->by_name],
            'twins' => Twins::of([$order->id])[$order->id] ?? [],
            'around' => array_map(fn (array $one) => [
                'id' => $one['order']->id, 'number' => $one['order']->number, 'name' => $one['order']->name, 'state' => $one['order']->state->value,
                'at' => $one['order']->created_at->toIso8601String(), 'total' => $one['order']->total, 'why' => $one['why'],
            ], array_slice($around, 0, OrderList::AROUND)),
            'around_more' => count($around) > OrderList::AROUND ? QuietWords::seal(request(), $order->phone) : null,
            'campaign' => $order->campaign_id === null ? null : Campaign::query()->whereKey($order->campaign_id)->value('name'),
            'chat' => $this->member->may(Permission::Inbox) ? $order->chat_id : null,
            'track' => Hosts::url($shop->address(), "/o/$order->token"),
            'ask' => $ask,
            'ask_text' => $ask === 0 ? null : __('orders.ask_sms', ['shop' => $shop->name, 'number' => $order->number, 'amount' => Money::show($ask)]),
            ...($this->history() ? ['customer_id' => $order->customer_id, 'history' => $waits ? self::said($history, $this->front()) : null] : []),
        ];
    }

    /** @return array<string, mixed> */
    public static function said(BuyerHistory $history, ShopFront $front): array
    {
        return [
            'took' => $history->took, 'returned' => $history->returned, 'last' => $history->lastReturn?->toIso8601String(),
            'weak' => $history->isUnder($front->advance_under, min($front->advance_after, 3)),
        ];
    }

    /** @return array<string, mixed> */
    private function line(OrderLine $line): array
    {
        return [
            'id' => $line->id, 'name' => $line->name, 'label' => $line->label, 'quantity' => $line->quantity,
            'photo' => $line->photo === null ? null : PhotoStore::url($line->photo, 320),
        ];
    }

    /** @return array<int, int|null> variant id => pieces that can be sold now */
    private function free(Order $order): array
    {
        return Variant::query()->with('level')->whereKey(array_keys($order->pieces()))->get()
            ->mapWithKeys(fn (Variant $variant) => [$variant->id => $variant->free()])->all();
    }
}

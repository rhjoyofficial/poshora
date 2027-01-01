<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Ads\Actions\KeepVisit;
use App\Modules\Ads\FromAd;
use App\Modules\Ads\Sale;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Orders\Actions\KeepUnfinished;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\Quote;
use App\Modules\Payments\Http\BuyerPay;
use App\Modules\Plans\Room;
use App\Modules\Returns\Actions\AskReturn;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Reviews\Review;
use App\Modules\Reviews\WriteReview;
use App\Modules\Shopfront\ShopPage;
use App\Support\Counter;
use App\Support\Network;
use App\Support\Phone;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class CheckoutController extends Controller
{
    private const KEEPS_AN_HOUR = 60;

    /** Holds the secret of the order just made. Scripts cannot read it. */
    private const PLACED = 'placed';

    public function show(ShopPage $page): Response|RedirectResponse
    {
        // Said before the buyer types anything.
        if (! $page->preview && Room::shut()) {
            return $page->show('shut', ['hidden' => true]);
        }

        // The bag says what is wrong when something was sold out or taken down.
        return Quote::make($page->basket(), $page->front)->hasProblem()
            ? redirect('/basket')
            : $this->form($page, ['key' => (string) Str::uuid()]);
    }

    public function send(Request $request, ShopPage $page, PlaceOrder $place, KeepVisit $keepVisit): Response|RedirectResponse
    {
        $typed = $this->typed($request);
        $basket = $page->basket();

        // The bag says what is wrong when something was sold out or taken down.
        $toBag = Quote::make($basket, $page->front)->hasProblem();

        // The order may be made already, and the bag emptied, when the answer got lost on the way.
        $made = Order::withBinned()->with('lines')->where('once_key', $typed['key'])->where('source', '<>', 'woo')->first();
        $away = redirect($made === null ? '/basket' : "/o/$made->token", 303);

        // Changing the language here keeps what was typed.
        if ($request->input('do') === 'language') {
            app()->setLocale(app()->getLocale() === 'bn' ? 'en' : 'bn');

            return ($toBag ? $away : $this->form($page, $typed))
                ->withCookie(ShopPage::cookie('lang', app()->getLocale(), ShopPage::A_YEAR));
        }
        if ($made !== null) {
            // An old page sent again. Things put in the bag since then stay there.
            $same = $made->lines->pluck('quantity', 'variant_id')->all() == $basket->lines;

            return $same ? $this->thanks($page, $made) : $away;
        }
        if ($toBag) {
            return $away;
        }
        if ($page->preview) {
            return $this->form($page, $typed, ['top' => __('shopfront.no_order_in_preview')], 422);
        }
        if ($request->input('do') === 'code') {
            return $this->form($page, $typed);
        }

        $problems = $this->problems($typed, $page->front->ask_phone2);
        if ($problems !== []) {
            return $this->form($page, $typed, $problems, 422);
        }

        $landing = $request->cookies->get(BasketController::FROM);

        try {
            $order = $place(
                $basket,
                new Buyer($typed['name'], (string) Phone::normalise($typed['phone']), $typed['address'], $typed['area'] === 'dhaka' ? 'dhaka' : 'outside', $typed['note'] ?: null, $page->front->ask_phone2 ? Phone::normalise($typed['phone2']) : null),
                $typed['key'], $request->integer("seen_$typed[area]"), $typed['code'] ?: null,
                is_string($landing) && preg_match('/^[1-9]\d{0,17}$/D', $landing) === 1 ? (int) $landing : null,
            );
        } catch (OrderRefused $e) {
            return match ($e->reason) {
                'basket' => redirect('/basket', 303),
                'coupon' => $this->form($page, $typed, ['code' => __('shopfront.refused.coupon')], 422),
                // A code that was typed or taken out since the page was made changes the sum too.
                'changed' => $this->form($page, $typed, ['top' => __('shopfront.refused.'.match (true) {
                    $typed['code'] === $this->code($request, 'seen_code') => 'changed',
                    $typed['code'] === '' => 'no_code',
                    default => 'new_code',
                })], 422),
                default => $this->form($page, $typed, ['top' => __("shopfront.refused.$e->reason")], 422),
            };
        }

        // The order is made. Nothing about ads may turn that into an error.
        if ($page->ads() !== null) {
            rescue(fn () => $keepVisit($order, $page->front, $request));
        }
        rescue(fn () => FromAd::inCookie($request)?->keep($order));

        return $this->thanks($page, $order);
    }

    /** Called when the phone field is left with a full number. The page says so above the field. */
    public function keep(Request $request, ShopPage $page, KeepUnfinished $keep): Response
    {
        $typed = $this->typed($request);
        $phone = Phone::normalise($typed['phone']);
        $basket = $page->basket();
        $from = 'unfinished:'.$page->shop->id.':'.Network::of((string) $request->ip());

        if ($page->front->keep_unfinished && ! $page->preview && $phone !== null && ! $basket->isEmpty()
            && Counter::hit($from, 3600) <= self::KEEPS_AN_HOUR) {
            $keep($typed['key'], $phone, $typed['name'] ?: null, $typed['address'] ?: null, $basket);
        }

        return response()->noContent();
    }

    public function track(Request $request, ShopPage $page, string $token): Response
    {
        $order = Order::withBinned()->with('lines')->where('token', $token)->first() ?? abort(404);

        $parcel = Parcel::query()->with('account')->where('order_id', $order->id)->where('state', 'booked')->whereNotNull('code')->first();

        // Of a closed shop the order can be looked at. Nobody is there any more who would answer a wish.
        $open = $page->shop->status !== 'closed';

        return $page->show('track', ['order' => $order, 'pay' => BuyerPay::of($order, Typed::text($request, 'pay')), 'to_review' => $open ? WriteReview::open($order) : collect(), 'reviewed' => Review::query()->where('order_id', $order->id)->count(), 'asked' => ReturnRequest::query()->where('order_id', $order->id)->orderBy('id')->get(), 'may_ask' => $open && AskReturn::may($order, $page->front), 'parcel' => $parcel, 'follow' => $parcel?->follow(), 'steps' => $this->steps($order), 'hidden' => true, 'silent' => NoMessage::query()->where('phone', $order->phone)->exists(), 'undo' => NoMessage::justSaid($order->phone)->exists()]);
    }

    /** The buyer says no to messages from this shop, or takes that back at once. */
    public function sms(Request $request, string $token): RedirectResponse
    {
        $phone = Order::withBinned()->where('token', $token)->value('phone') ?? abort(404);

        Typed::text($request, 'sms') === 'on' ? NoMessage::justSaid((string) $phone)->delete() : NoMessage::stop((string) $phone, 'buyer');

        return redirect("/o/$token#sms", 303);
    }

    /**
     * What the buyer needs to know. Calls, notes and corrections stay in the shop.
     *
     * @return array<string, Carbon>
     */
    private function steps(Order $order): array
    {
        return array_filter([
            'placed' => $order->created_at,
            'confirmed' => $order->confirmed_at,
            'sent' => $order->sent_at,
            'delivered' => $order->state === OrderState::Delivered ? $order->delivered_at : null,
            'returned' => $order->state === OrderState::Returned ? $order->ended_at : null,
            'cancelled' => $order->state === OrderState::Cancelled ? $order->ended_at : null,
        ]);
    }

    /**
     * @param  array<string, string>  $typed
     * @param  array<string, string>  $problems
     */
    private function form(ShopPage $page, array $typed, array $problems = [], int $status = 200): Response
    {
        $typed += ['name' => '', 'phone' => '', 'phone2' => '', 'address' => '', 'area' => '', 'note' => '', 'code' => ''];
        $basket = $page->basket();
        $code = $typed['code'] ?: null;
        $dhaka = Quote::make($basket, $page->front, 'dhaka', $code);

        return $page->show('checkout', [
            'typed' => $typed, 'problems' => $problems, 'hidden' => true,
            'dhaka' => $dhaka,
            // The code is looked up once; the second sum differs only in the delivery charge.
            'outside' => $dhaka->to($page->front, 'outside'),
        ], $status);
    }

    private function thanks(ShopPage $page, Order $order): RedirectResponse
    {
        $answer = redirect($page->ads() === null ? "/o/$order->token" : '/thanks', 303)->withCookie(ShopPage::keepBasket(Basket::of([])))
            ->withCookie(ShopPage::cookie(BasketController::FROM, '', -1));

        return $page->ads() === null ? $answer : $answer->withCookie(ShopPage::cookie(self::PLACED, $order->token, 60));
    }

    /**
     * Where an order is counted for the ads. The page of the order itself has its secret
     * in the address, and that must not be seen by the programs of ad companies.
     */
    public function placed(Request $request, ShopPage $page): Response|RedirectResponse
    {
        $order = $this->justPlaced($request);

        return $order === null ? redirect('/') : $page->show('thanks', [
            'order' => $order, 'due' => BuyerPay::due($order), 'hidden' => true, 'event' => $page->front->ads_count_on === 'placed' ? Sale::of($order)->inBrowser() : null,
        ]);
    }

    public function toOrder(Request $request): RedirectResponse
    {
        $order = $this->justPlaced($request);

        return redirect($order === null ? '/' : "/o/$order->token", 303);
    }

    private function justPlaced(Request $request): ?Order
    {
        $token = $request->cookies->get(self::PLACED);

        return is_string($token) && preg_match('/^[0-9a-f]{32}$/D', $token) === 1 ? Order::withBinned()->where('token', $token)->first() : null;
    }

    /** @return array{key: string, name: string, phone: string, phone2: string, address: string, area: string, note: string, code: string} */
    private function typed(Request $request): array
    {
        $text = fn (string $name, int $most) => Str::limit(Typed::text($request, $name), $most, '');
        $key = $text('key', 36);

        return [
            'key' => Str::isUuid($key) ? strtolower($key) : (string) Str::uuid(),
            'name' => $text('name', 80), 'phone' => $text('phone', 30), 'phone2' => $text('phone2', 30), 'address' => $text('address', 300),
            'area' => in_array($request->input('area'), ['dhaka', 'outside'], true) ? (string) $request->input('area') : '',
            'note' => $text('note', 300),
            'code' => $this->code($request, 'code'),
        ];
    }

    private function code(Request $request, string $field): string
    {
        return Str::upper((string) preg_replace('/[^A-Za-z0-9]/', '', Phone::latinDigits(Str::limit(Typed::text($request, $field), 20, ''))));
    }

    /**
     * @param  array<string, string>  $typed
     * @return array<string, string>
     */
    private function problems(array $typed, bool $second): array
    {
        $digits = strlen((string) preg_replace('/^88/', '', (string) preg_replace('/\D/', '', Phone::latinDigits($typed['phone']))));

        return array_filter([
            'name' => mb_strlen($typed['name']) < 2 ? (string) __('shopfront.need.name') : null,
            'phone' => match (true) {
                Phone::normalise($typed['phone']) !== null => null,
                $digits > 0 && $digits < 11 => (string) __('shopfront.need.phone_short', ['count' => 11 - $digits]),
                default => (string) __('shopfront.need.phone'),
            },
            'phone2' => match (true) {
                ! $second || $typed['phone2'] === '' => null,
                Phone::normalise($typed['phone2']) === null => (string) __('shopfront.need.phone'),
                Phone::normalise($typed['phone2']) === Phone::normalise($typed['phone']) => (string) __('shopfront.need.phone_same'),
                default => null,
            },
            'address' => mb_strlen($typed['address']) < 8 ? (string) __('shopfront.need.address') : null,
            'area' => $typed['area'] === '' ? (string) __('shopfront.need.area') : null,
        ]);
    }
}

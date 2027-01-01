<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\ClaimPaid;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Taking;
use App\Modules\Payments\Trx;
use App\Modules\Shopfront\ShopPage;
use App\Support\Counter;
use App\Support\Money;
use App\Support\Network;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** The buyer sends money to the number of the shop and types the number of the transaction. */
final class SendController extends Controller
{
    private const TRIES_AN_HOUR = 20;

    private const FROM_ONE_PLACE = 120;

    public function show(Request $request, ShopPage $page, string $token): Response|RedirectResponse
    {
        $order = $this->order($token);
        $number = PayNumber::open()->where('how', Typed::text($request, 'how'))->first();
        $sums = BuyerPay::sums($order);
        $amount = $sums[Typed::text($request, 'what')] ?? null;
        if ($number === null || $amount === null) {
            return redirect("/o/$token#pay", 303);
        }

        return $this->page($page, $order, ['how' => $number->how, 'to' => $number->number, 'amount' => $amount, 'charge' => $number->chargeOn($amount), 'trx' => '', 'sender' => '', 'once' => (string) Str::uuid()], $number);
    }

    /**
     * The money may be gone already, so the sum, the charge and the number count as they stood on the page.
     * They are the word of the buyer: the shop sees all three before it says yes.
     */
    public function send(Request $request, ShopPage $page, string $token, ClaimPaid $claim): Response|RedirectResponse
    {
        $order = $this->order($token);
        abort_if(Counter::hit("send:$order->id", 3600) > self::TRIES_AN_HOUR || Counter::hit('send:'.$page->shop->id.':'.Network::of((string) $request->ip()), 3600) > self::FROM_ONE_PLACE, 429);

        $number = PayNumber::query()->where('how', Typed::text($request, 'how'))->first();
        $typed = ['how' => (string) $number?->how, 'to' => Typed::text($request, 'to'), 'amount' => $this->whole($request, 'amount'), 'charge' => $this->whole($request, 'charge'),
            'trx' => Str::limit(Typed::text($request, 'trx'), 60, ''), 'sender' => Str::limit(Typed::text($request, 'sender'), 30, ''), 'once' => strtolower(Typed::text($request, 'once'))];
        if ($number === null || ! Str::isUuid($typed['once']) || preg_match('/^[0-9A-Z -]{4,30}$/iD', $typed['to']) !== 1
            || $typed['amount'] < Taking::LEAST || $typed['charge'] % 100 !== 0 || $typed['charge'] > intdiv($typed['amount'] * PayNumber::MOST_CHARGE, 10_000) + 100) {
            return redirect("/o/$token?pay=call#pay", 303);
        }

        $trx = Trx::read($typed['how'], $typed['trx']);
        $sender = $typed['how'] === 'bank' ? ($typed['sender'] === '' ? null : Str::limit($typed['sender'], 20, '')) : Trx::wallet($typed['how'], $typed['sender']);
        $problems = array_filter(['trx' => $trx === null ? __('shopfront.by_hand.trx_wrong') : '', 'sender' => $typed['how'] !== 'bank' && $sender === null ? __('shopfront.by_hand.sender_wrong') : '']);
        if ($trx === null || $problems !== []) {
            return $this->page($page, $order, $typed, $number, $problems);
        }

        try {
            $claim($order->id, $typed['how'], $typed['to'], $typed['amount'], $typed['charge'], $trx, $sender, $typed['once']);
        } catch (PayRefused $e) {
            return match ($e->why) {
                'used' => $this->page($page, $order, $typed, $number, ['trx' => __('shopfront.by_hand.trx_used')]),
                // They have told it already, or it is being looked at.
                'open' => redirect("/o/$token#pay", 303),
                default => redirect("/o/$token?pay=call#pay", 303),
            };
        }

        return redirect("/o/$token#pay", 303);
    }

    private function order(string $token): Order
    {
        return Order::query()->where('token', $token)->first() ?? abort(404);
    }

    /** Whole poisha out of a hidden field. Anything else is under every limit. */
    private function whole(Request $request, string $name): int
    {
        return preg_match('/^\d{1,12}$/D', Typed::text($request, $name)) === 1 ? (int) Typed::text($request, $name) : 0;
    }

    /**
     * @param  array{how: string, to: string, amount: int, charge: int, trx: string, sender: string, once: string}  $typed
     * @param  array<string, string>  $problems
     */
    private function page(ShopPage $page, Order $order, array $typed, PayNumber $number, array $problems = []): Response
    {
        // Another number than the one that is ours now comes without its name: that one belongs to the new number.
        $ours = $typed['to'] === $number->number;

        return $page->show('send', ['order' => $order, 'typed' => $typed, 'number' => $number, 'ours' => $ours, 'problems' => $problems, 'wrong' => array_key_first($problems),
            'total' => Money::show($typed['amount'] + $typed['charge']), 'hidden' => true], $problems === [] ? 200 : 422);
    }
}

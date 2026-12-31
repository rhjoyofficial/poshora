<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\BeginPay;
use App\Modules\Payments\Actions\FinishPay;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Outside\PracticePay;
use App\Modules\Payments\PayRefused;
use App\Modules\Shopfront\ShopPage;
use App\Support\Hosts;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** The buyer goes to the payment page and comes back. Whoever has the link of the order may pay for it. */
final class BuyerPayController extends Controller
{
    public function begin(Request $request, ShopPage $page, string $token, BeginPay $begin): RedirectResponse
    {
        $order = Order::query()->where('token', $token)->first() ?? abort(404);
        $once = Typed::text($request, 'once');
        $sums = BuyerPay::sums($order);
        $amount = $sums[Typed::text($request, 'what')] ?? null;
        // The page is old: the sum was lowered or paid since. The new page says what is left.
        if ($amount === null || ! Str::isUuid($once) || $request->integer('amount') !== $amount) {
            return redirect("/o/$token?pay=changed#pay", 303);
        }

        try {
            $try = $begin($order->id, $amount, strtolower($once), fn (string $invoice) => Hosts::url($request->getHost(), "/pay/$invoice"));
        } catch (PayRefused $e) {
            return redirect("/o/$token?pay=$e->why#pay", 303);
        }

        return redirect((string) $try->link, 303);
    }

    /** What stands in this address is no proof of anything. It only says when to ask. */
    public function back(Request $request, string $invoice, FinishPay $finish): RedirectResponse
    {
        $try = PayTry::query()->with('account')->whereNotNull('order_id')->where('invoice', $invoice)->first() ?? abort(404);
        $token = Order::withBinned()->whereKey($try->order_id)->value('token');
        // Another payment of theirs in our address means that somebody put it together.
        $theirs = Typed::text($request, 'paymentID');
        if ($theirs === '' || $theirs === $try->payment_id) {
            $finish($try, Typed::text($request, 'status') === 'success');
        }

        return redirect("/o/$token#pay", 303);
    }

    public function practice(ShopPage $page, string $id): Response
    {
        $kept = $this->kept($id);

        return $page->show('practice-pay', ['amount' => $kept['amount'], 'id' => $id, 'hidden' => true]);
    }

    public function practiced(Request $request, string $id): RedirectResponse
    {
        $kept = $this->kept($id);
        $end = Typed::text($request, 'end');
        if (in_array($end, PracticePay::ENDS, true)) {
            PracticePay::put($id, ['end' => $end] + $kept);
        }

        return redirect($kept['back'].'?'.http_build_query(['paymentID' => $id, 'status' => $end === 'leave' ? 'cancel' : 'success', 'signature' => 'practice']), 303);
    }

    /** @return array{invoice: string, amount: int, back: string, end: string|null, given: array<string, int>} */
    private function kept(string $id): array
    {
        abort_if(config('poshora.pay.driver') !== 'practice' || app()->isProduction(), 404);

        return PracticePay::kept($id) ?? abort(404);
    }
}

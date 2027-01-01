<?php

namespace App\Modules\Balance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Balance\Wallet;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Design\Credits;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayRefused;
use App\Modules\Plans\Actions\OpenBill;
use App\Modules\Plans\Ours;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;

/** The money that SMS and the chat take from: how much is left, how to add to it, and where it went. */
final class BalanceController extends Controller
{
    public function show(Tenant $tenant, Credits $credits): Page
    {
        $open = PayTry::query()->whereNotNull('bill_id')->whereIn('state', ['paying', 'unsure'])->first();
        $moves = DB::table('wallet_moves as m')->where('m.shop_id', $tenant->requireShopId())
            ->leftJoin('sent_messages as s', fn ($on) => $on->on('s.id', '=', 'm.message_id')->on('s.shop_id', '=', 'm.shop_id'))
            ->leftJoin('orders as o', fn ($on) => $on->on('o.id', '=', 's.order_id')->on('o.shop_id', '=', 'm.shop_id'))
            ->leftJoin('bills as b', fn ($on) => $on->on('b.id', '=', 'm.bill_id')->on('b.shop_id', '=', 'm.shop_id'))
            ->orderByDesc('m.id')->select(['m.id', 'm.kind', 'm.what', 'm.units', 'm.amount', 'm.left_after', 'm.created_at as at', 'o.id as order', 'o.number', 'b.id as bill', 'b.number as bill_number', DB::raw("b.what in ('name', 'renew') as of_name")])->simplePaginate(40);

        return Inertia::render('balance/index', [
            'left' => Wallet::left(), 'sms' => Wallet::enoughFor('sms'), 'wishes' => Wallet::enoughFor('wish'), 'prices' => ['sms' => Wallet::price('sms'), 'wish' => Wallet::price('wish'), 'call' => CallLine::live() === null ? null : Wallet::price('call')],
            'free' => $free = $credits->free(), 'free_until' => $free > 0 ? $credits->freeUntil() : null,
            'choices' => DB::table('top_up_choices')->orderBy('amount')->get(['amount', 'bonus']), 'ready' => Ours::ready(),
            'open' => $open === null ? null : ['amount' => $open->amount, 'asks' => $open->next_ask_at !== null],
            'moves' => $moves->items(), 'before' => $moves->previousPageUrl(), 'after' => $moves->nextPageUrl(),
        ]);
    }

    public function pay(Request $request, Shop $shop, OpenBill $open): Response
    {
        $data = $request->validate(['key' => ['required', 'uuid'], 'amount' => ['required', 'integer', Rule::in(DB::table('top_up_choices')->pluck('amount'))]]);
        try {
            // Their page is another website, so the browser goes there as a whole.
            return Inertia::location($open($shop, ['what' => 'balance', 'price' => (int) $data['amount']], (int) $data['amount'], strtolower($data['key'])));
        } catch (PayRefused $e) {
            throw ValidationException::withMessages(['amount' => OpenBill::why($e)]);
        }
    }
}

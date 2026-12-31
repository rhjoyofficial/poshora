<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Actions\TakePart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The buyer kept only some of the pieces. */
final class PartController extends Controller
{
    public function __invoke(Request $request, Shop $shop, int $order, TakePart $take): RedirectResponse
    {
        $data = $request->validate([
            'seen' => ['required', 'integer'], 'took' => ['required', 'string', 'max:20'],
            'back' => ['required', 'array', 'max:100'], 'back.*' => ['nullable', 'integer', 'between:0,1000'],
        ], ['took.required' => __('products.money_wrong')]);
        $took = Money::read($data['took']) ?? throw ValidationException::withMessages(['took' => __('products.money_wrong')]);

        $found = Order::query()->with('lines')->findOrFail($order);
        try {
            if ((int) $data['seen'] !== $found->version) {
                throw new OrderRefused('old_page');
            }
            $member = $request->attributes->get('member');
            abort_unless($member instanceof Member && (new OrderView($member))->mayPart($found), 403);

            $lines = $found->lines->pluck('variant_id', 'id');
            $back = [];
            foreach ($data['back'] as $line => $pieces) {
                $back[(int) ($lines[$line] ?? throw new OrderRefused('part_pieces'))] = (int) $pieces;
            }
            $saved = $take($found->id, $back, $took, (int) $data['seen']);
        } catch (OrderRefused $e) {
            $at = ['part_pieces' => 'back', 'part_money' => 'took'][$e->reason] ?? 'seen';
            throw ValidationException::withMessages([$at => Refusal::text($e)]);
        }

        return OrderController::backTo($request, $shop, $saved)->with('note', __('orders.part_saved', ['number' => $saved->number]));
    }
}

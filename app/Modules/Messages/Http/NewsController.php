<?php

namespace App\Modules\Messages\Http;

use App\Http\Controllers\Controller;
use App\Modules\Balance\Wallet;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Letter;
use App\Modules\Messages\Letters;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** News for many buyers at once, after the seller has seen every text and what it costs. */
final class NewsController extends Controller
{
    /** News older than this is no news. */
    private const DAYS = 3;

    private const AT_ONCE = 50;

    /** Asking for money is decided order by order, so it is not here. */
    private const TABS = [News::Confirmed, News::Sent, News::Delivered];

    public function index(Request $request, Shop $shop): Response
    {
        $news = News::tryFrom(Typed::text($request, 'news'));
        $news = in_array($news, self::TABS, true) ? $news : News::Confirmed;
        $orders = self::waiting($news)->orderBy($news->moment())->orderBy('id')->limit(self::AT_ONCE)->get();
        $failed = SentMessage::query()->whereIn('order_id', $orders->pluck('id'))->where('news', $news)->whereIn('state', ['failed', 'unsure'])->orderByRaw("state = 'unsure'")->pluck('state', 'order_id');
        $counts = [];
        foreach (self::TABS as $tab) {
            $counts[$tab->value] = self::waiting($tab)->count();
        }

        return Inertia::render('messages/send', [
            'news' => $news->value, 'counts' => $counts, 'left' => SendNews::left(), 'enough' => Wallet::enoughFor('sms'), 'auto' => AutoNews::all()[$news->value],
            'rows' => Letters::for($orders, $news, $shop)->map(fn (Letter $letter) => [
                'id' => $letter->order->id, 'number' => $letter->order->number, 'name' => $letter->order->name,
                'text' => $letter->text, 'parts' => $letter->size->parts, 'why' => $letter->why === null ? null : __("messages.why.$letter->why"),
                'failed' => $failed->get($letter->order->id),
            ])->values(),
            'not_sent' => $request->session()->get('not_sent', []),
        ]);
    }

    public function send(Request $request, Shop $shop, SendNews $send): RedirectResponse
    {
        $data = $request->validate([
            'news' => ['required', Rule::enum(News::class)],
            'orders' => ['required', 'array', 'list', 'min:1', 'max:'.self::AT_ONCE], 'orders.*' => ['required', 'integer', 'min:1', 'max:999999999999999999', 'distinct'],
        ]);
        $ids = array_values(array_map(intval(...), $data['orders']));
        $told = $send($shop, $ids, News::from($data['news']));

        if (count($ids) === 1 && $told['not'] !== []) {
            throw ValidationException::withMessages(['sms' => __('messages.why.'.array_first($told['not']))]);
        }

        $known = Order::query()->whereKey(array_keys($told['not']))->get()->keyBy('id');
        $not = [];
        foreach ($told['not'] as $id => $why) {
            $order = $known->get($id);
            if ($order !== null) {
                $not[] = ['id' => $id, 'number' => $order->number, 'name' => $order->name, 'why' => __("messages.why.$why")];
            }
        }

        return back()->with('not_sent', $not)->with('note', $told['started'] === 0 ? __('messages.none_started') : __('messages.started', ['count' => $told['parts']]));
    }

    /** @return Builder<Order> orders whose buyer has not heard this yet and wants to */
    private static function waiting(News $news): Builder
    {
        return Order::query()->whereIn('state', $news->states())->where($news->moment(), '>=', now()->subDays(self::DAYS))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sent_messages')->whereColumn('sent_messages.order_id', 'orders.id')->where('news', $news->value)->whereIn('sent_messages.state', SentMessage::DONE))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('no_messages')->whereColumn('no_messages.shop_id', 'orders.shop_id')->whereColumn('no_messages.phone', 'orders.phone'));
    }
}

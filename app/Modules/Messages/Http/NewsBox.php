<?php

namespace App\Modules\Messages\Http;

use App\Modules\Balance\Wallet;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Letters;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use Illuminate\Support\Collection;

/** The SMS part of one order: what the buyer would get now, or has got. */
final class NewsBox
{
    /** @return array<string, mixed>|null */
    public static function of(Order $order, Shop $shop): ?array
    {
        $news = News::of($order->state);
        $letter = $news === null ? null : Letters::for(new Collection([$order]), $news, $shop)->first();

        if ($news === null || $letter === null || $letter->why === 'step') {
            return null;
        }
        $why = $letter->why ?? ($letter->size->parts > (Wallet::enoughFor('sms') ?? $letter->size->parts) ? 'money' : null);
        $last = SentMessage::query()->where('order_id', $order->id)->where('news', $news)
            // A clear "no" does not undo that an earlier one may have arrived.
            ->orderByRaw("state = 'failed'")->orderByDesc('id')->first();

        return [
            'news' => $news->value, 'text' => $letter->text, 'parts' => $letter->size->parts, 'signs' => $letter->size->signs,
            'why' => $why === null || $why === 'told' ? null : __("messages.why.$why"),
            'last' => $last === null ? null : ['state' => $last->state, 'at' => ($last->sent_at ?? $last->created_at)->toIso8601String()],
        ];
    }
}

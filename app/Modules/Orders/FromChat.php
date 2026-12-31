<?php

namespace App\Modules\Orders;

use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;

/** What a buyer wrote lately, as one text for the reader of messages. */
final class FromChat
{
    /** An order is agreed in a day or two. Older words belong to another one. */
    private const DAYS = 2;

    private const MESSAGES = 30;

    public static function words(Chat $chat): string
    {
        $all = [];
        $length = 0;
        // From the newest back, so the address at the end is never the part that is cut.
        foreach (ChatMessage::query()->where('chat_id', $chat->id)->where('from_us', false)->whereNotNull('body')->where('created_at', '>', ($chat->last_in ?? now())->copy()->subDays(self::DAYS))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MESSAGES)->pluck('body') as $body) {
            $room = ReadMessage::LONGEST - $length;
            $length += mb_strlen($body) + 1;
            if ($length > ReadMessage::LONGEST + 1) {
                // One that is too long by itself is still better than nothing.
                $all !== [] ?: $all = [mb_substr($body, 0, $room)];
                break;
            }
            array_unshift($all, $body);
        }

        return implode("\n", $all);
    }
}

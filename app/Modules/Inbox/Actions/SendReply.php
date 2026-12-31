<?php

namespace App\Modules\Inbox\Actions;

use App\Modules\Inbox\Jobs\SendMessage;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\ReplyRefused;
use App\Support\Day;
use Illuminate\Support\Facades\DB;

/** An answer of the shop. What cannot go is refused here, before anything is sent or charged. */
final class SendReply
{
    /** So many a month are free for each WhatsApp number. After that Meta charges the shop. */
    public const FREE = 1000;

    /** From here on the page shows how many are gone. */
    public const TELL_FROM = 800;

    public const LONGEST = 2000;

    /** @throws ReplyRefused */
    public function __invoke(int $chatId, string $text, string $key, ?string $by): ChatMessage
    {
        return DB::transaction(function () use ($chatId, $text, $key, $by): ChatMessage {
            $chat = Chat::query()->findOrFail($chatId);
            // One after the other, so two people cannot both send the last free one.
            $line = InboxLine::query()->lockForUpdate()->findOrFail($chat->line_id);
            $before = ChatMessage::query()->where('once_key', $key)->where('chat_id', $chatId)->first();
            if ($before !== null) {
                // Sent before, but the page never heard of it. Other words are another answer, and the person has to see that.
                return $before->body === $text ? $before : throw new ReplyRefused('twice');
            }
            if ($chat->openUntil() === null) {
                throw new ReplyRefused('closed');
            }
            if ($line->state !== 'ok') {
                throw new ReplyRefused('line');
            }
            if ($line->place === 'whatsapp' && ! $line->paid_ok && self::sentThisMonth($line) >= self::FREE) {
                throw new ReplyRefused('paid');
            }
            $message = ChatMessage::query()->create(['chat_id' => $chat->id, 'once_key' => $key, 'from_us' => true, 'by_name' => $by, 'kind' => 'text', 'body' => $text, 'state' => 'sending'])->refresh();
            SendMessage::dispatch($line->shop_id, $message->id)->afterCommit();

            return $message;
        });
    }

    /** Only what went from here. What the seller types in the WhatsApp app itself is not counted by Meta. */
    public static function sentThisMonth(InboxLine $line): int
    {
        // Kept by the database for the number. Counting the messages would forget those of a deleted chat.
        return (int) DB::table('inbox_sent')->where('number', $line->outside_id)->where('month', Day::monthStart()->timezone('Asia/Dhaka')->toDateString())->value('sent');
    }
}

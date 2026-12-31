<?php

namespace App\Modules\Inbox\Jobs;

use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Sends one answer. It runs once: a second try could write to the buyer twice. */
final class SendMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** After that the page says that nobody knows. Then it must not go any more: the seller may have written again. */
    private const LATE_MINUTES = 3;

    public function __construct(public readonly int $shopId, public readonly int $messageId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, Mailbox $mailbox): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->send($mailbox));
        }
    }

    /** The worker was stopped in the middle, so nobody knows. An echo may still tell. */
    public function failed(?Throwable $e): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null ?: app(Tenant::class)->run($shop, fn () => $this->mark('unsure'));
    }

    private function send(Mailbox $mailbox): void
    {
        $message = ChatMessage::query()->where('state', 'sending')->find($this->messageId);
        $chat = $message === null ? null : Chat::query()->find($message->chat_id);
        $line = $chat === null ? null : InboxLine::query()->find($chat->line_id);
        if ($message === null || $chat === null || $line === null) {
            return;
        }
        if ($message->created_at->diffInMinutes(now()) >= self::LATE_MINUTES) {
            $this->mark('failed', 'late');

            return;
        }
        try {
            $id = $mailbox->send($line, $chat, (string) $message->body, (string) $message->once_key);
        } catch (InboxFailed $e) {
            $this->mark($e->why === 'unsure' ? 'unsure' : 'failed', $e->why);
            // Another key may have been put in while they were answering.
            $e->why !== 'keys' ?: InboxLine::query()->whereKey($line->id)->where('updated_at', $line->getRawOriginal('updated_at'))->update(['state' => 'refused']);

            return;
        }
        ChatMessage::query()->whereKey($this->messageId)->whereNull('outside_id')->update(['outside_id' => $id]);
        $this->mark('sent');
    }

    private function mark(string $state, ?string $fault = null): void
    {
        ChatMessage::query()->whereKey($this->messageId)->where('state', 'sending')->update(['state' => $state, 'fault' => $fault]);
    }
}

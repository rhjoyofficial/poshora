<?php

namespace App\Modules\Messages\Jobs;

use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Messages\SmsRefused;
use App\Modules\Orders\Actions\History;
use App\Modules\Shops\Models\Shop;
use App\Modules\Watching\Outside;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends one message about an order. It goes out once at most, whatever the queue does. */
final class SendText implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $shopId, public readonly int $messageId)
    {
        $this->onQueue('messages');
    }

    public function handle(Tenant $tenant, SmsSender $sms): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->send($sms, $shop->status === 'closed'));
        }
    }

    private function send(SmsSender $sms, bool $closed): void
    {
        // After a standstill this worker may be the first to wake up, in the middle of the night. Old news goes back to a person.
        if (SentMessage::query()->whereKey($this->messageId)->where('state', 'waiting')->whereRaw("created_at < now() - interval '15 minutes'")->update(['state' => 'failed']) === 1) {
            return;
        }

        // Whoever turns "waiting" into "sending" may send. Nobody else.
        $mine = SentMessage::query()->whereKey($this->messageId)->where('state', 'waiting')->update(['state' => 'sending']) === 1;
        $message = $mine ? SentMessage::query()->with('order')->find($this->messageId) : null;

        if ($message === null) {
            return;
        }

        // Between the tap and this moment the shop may have closed, the buyer may have said stop, the order may have moved on or got another phone.
        if ($closed || $message->order->phone !== $message->phone || NoMessage::query()->where('phone', $message->phone)->exists() || ! in_array($message->order->state, $message->news->states(), true)) {
            $message->become('stopped');

            return;
        }

        try {
            $sms->send($message->phone, $message->text);
        } catch (Throwable $e) {
            // No text of the error: it can hold the phone.
            Log::error('An order message was not sent', ['message' => $message->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            // A "no" counts as well: with nothing left on our account there they refuse every one.
            Outside::failed('sms');
            // A silent sender may have taken it. Then the buyer has it, and it counts for the day.
            $message->become($e instanceof SmsRefused ? 'failed' : 'unsure');

            return;
        }

        Outside::worked('sms');
        $message->become('sent');
        History::add($message->order, 'sms_'.$message->news->value);
    }
}

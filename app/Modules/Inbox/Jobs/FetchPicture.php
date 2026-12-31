<?php

namespace App\Modules\Inbox\Jobs;

use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Throwable;

/** Takes our own copy of a picture, because the address of theirs dies after a few days. */
final class FetchPicture implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 90;

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 300, 1800];
    }

    public function __construct(public readonly int $shopId, public readonly int $messageId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, Mailbox $mailbox, PrivatePhotos $photos): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->fetch($mailbox, $photos));
        }
    }

    /** The page then says that a picture came, and where it can be seen. */
    public function failed(?Throwable $e): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null ?: app(Tenant::class)->run($shop, fn () => $this->open()->update(['photo_from' => null]));
    }

    private function fetch(Mailbox $mailbox, PrivatePhotos $photos): void
    {
        $message = $this->open()->first();
        $chat = $message === null ? null : Chat::query()->with('line')->find($message->chat_id);
        if ($message === null || $chat === null) {
            return;
        }
        try {
            $file = $mailbox->picture($chat->line, (string) $message->photo_from);
        } catch (InboxFailed $e) {
            $e->why === 'away' ? throw $e : $this->open()->update(['photo_from' => null]);

            return;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'chat');
        try {
            file_put_contents($path, $file);
            $photos->keep([new UploadedFile($path, 'picture', null, null, true)], function (array $names): void {
                // Somebody else was faster, or the chat is gone: then the file goes too.
                $this->open()->update(['photo' => $names[0], 'photo_from' => null]) === 1 ?: throw new ReturnRefused('photo');
            });
        } catch (ReturnRefused) {
            $this->open()->update(['photo_from' => null]);
        } finally {
            @unlink($path);
        }
    }

    /** @return Builder<ChatMessage> */
    private function open(): Builder
    {
        return ChatMessage::query()->whereKey($this->messageId)->whereNotNull('photo_from')->whereNull('photo');
    }
}

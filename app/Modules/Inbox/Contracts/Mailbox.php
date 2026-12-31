<?php

namespace App\Modules\Inbox\Contracts;

use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\InboxLine;

/** The way out to Messenger and WhatsApp. */
interface Mailbox
{
    /**
     * @param  string  $key  comes back with every news about this message
     * @return string their number of the message
     *
     * @throws InboxFailed
     */
    public function send(InboxLine $line, Chat $chat, string $text, string $key): string;

    /**
     * @param  string  $from  as it stood in the message
     * @return string the file, not looked at yet
     *
     * @throws InboxFailed
     */
    public function picture(InboxLine $line, string $from): string;

    /**
     * What the buyer is called there. WhatsApp says it with every message.
     *
     * @throws InboxFailed
     */
    public function nameOf(InboxLine $line, string $person): ?string;
}

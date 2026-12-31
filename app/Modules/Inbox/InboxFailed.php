<?php

namespace App\Modules\Inbox;

use RuntimeException;

/** Messenger or WhatsApp did not do what was asked. It never carries their text, because that can repeat a message. */
final class InboxFailed extends RuntimeException
{
    /**
     * keys: they do not know this key, or it may not do this
     * closed: the buyer has been silent for too long
     * money: the WhatsApp account has nothing to pay with
     * refused: they read it and said no
     * away: not reached or too busy; nothing was taken
     * unsure: it was sent and no clear answer came, so it may have gone
     *
     * @param  'keys'|'closed'|'money'|'refused'|'gone'|'away'|'unsure'  $why
     */
    public function __construct(public readonly string $why)
    {
        parent::__construct("inbox: $why");
    }
}

<?php

namespace App\Modules\Inbox;

/** A buyer wrote a message again in other words, or took it back. */
final readonly class Changed
{
    /**
     * @param  'messenger'|'whatsapp'  $place
     * @param  string  $id  their number of the message as it was
     * @param  string|null  $body  the new words; null when it was taken back
     */
    public function __construct(public string $place, public string $line, public string $id, public ?string $body) {}
}

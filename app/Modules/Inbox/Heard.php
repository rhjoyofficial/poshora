<?php

namespace App\Modules\Inbox;

use Illuminate\Support\Carbon;

/** One message as Messenger or WhatsApp told it, in our own words. */
final readonly class Heard
{
    /**
     * @param  'messenger'|'whatsapp'  $place
     * @param  string  $line  their number for the page or the phone
     * @param  string|null  $person  their number for the buyer; WhatsApp may leave it out where the phone is known
     * @param  string|null  $phone  as +880..., only from WhatsApp, and not when the buyer hides it
     * @param  bool  $fromUs  somebody answered, here or in their own app
     * @param  string|null  $photoFrom  where the picture can be fetched
     * @param  string|null  $key  our own mark, when the answer was sent from here
     * @param  string|null  $ad  the ad that opened the chat
     */
    public function __construct(
        public string $place, public string $line, public ?string $person, public ?string $phone, public ?string $name,
        public string $id, public bool $fromUs, public Carbon $at, public string $kind, public ?string $body,
        public ?string $photoFrom = null, public ?string $key = null, public ?string $ad = null,
    ) {}
}

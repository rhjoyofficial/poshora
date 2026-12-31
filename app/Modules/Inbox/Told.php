<?php

namespace App\Modules\Inbox;

use Illuminate\Support\Carbon;

/** What became of answers that went out. */
final readonly class Told
{
    /**
     * @param  'messenger'|'whatsapp'  $place
     * @param  'sent'|'delivered'|'read'|'failed'  $state
     * @param  list<string>  $ids  their numbers of the messages
     * @param  Carbon|null  $upTo  everything to this person until then
     */
    public function __construct(
        public string $place, public string $line, public string $state, public array $ids = [], public ?string $key = null,
        public ?string $person = null, public ?Carbon $upTo = null, public ?string $fault = null, public ?bool $charged = null,
    ) {}
}

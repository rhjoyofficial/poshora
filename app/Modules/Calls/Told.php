<?php

namespace App\Modules\Calls;

/** What the telephone company tells about one call. */
final readonly class Told
{
    /**
     * @param  string  $key  ours for a call we started, otherwise made from theirs, always the same for the same call
     * @param  'in'|'out'  $way
     * @param  string|null  $line  the number of the shop, for a call that comes in
     * @param  string|null  $phone  who calls, when it is shown
     * @param  'asks'|'ringing'|'talking'|'done'|'missed'|'failed'  $state  asks = whom shall we ring?
     * @param  string|null  $took  the phone of ours that took it
     * @param  string|null  $sound  what the company calls the recording, often told later than the end
     * @param  bool  $noticed  both heard that the call is recorded, before it was
     */
    public function __construct(
        public string $key, public string $way, public string $state, public ?string $line = null,
        public ?string $phone = null, public int $seconds = 0, public ?string $took = null, public ?string $sound = null, public bool $noticed = false,
    ) {}
}

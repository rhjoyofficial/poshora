<?php

namespace App\Modules\Domains\Outside;

/** What one name server said: the answer itself, or who to ask instead. */
final class Reply
{
    /**
     * @param  string|null  $cname  where the name points, null for no such record
     * @param  string|null  $zone  set when this server only names the ones in charge of a smaller part
     * @param  list<string>  $servers  their names
     */
    public function __construct(
        public readonly ?string $cname,
        public readonly ?string $zone = null,
        public readonly array $servers = [],
    ) {}
}

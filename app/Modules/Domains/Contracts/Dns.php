<?php

namespace App\Modules\Domains\Contracts;

use App\Modules\Domains\LookupFailed;

interface Dns
{
    /**
     * Where the name points, or null if it has no such record.
     *
     * @throws LookupFailed when nobody answered. That is not the same as "no record".
     */
    public function cname(string $host): ?string;

    /**
     * The same question, asked of all the domain's own name servers. Who they are
     * is asked from the top down, so no cache can give the old ones. Null if they do not all say the same. Slower, so only for a name
     * that would be taken from another shop.
     *
     * @throws LookupFailed
     */
    public function settled(string $host): ?string;

    /**
     * @return list<string>
     *
     * @throws LookupFailed
     */
    public function addresses(string $host): array;
}

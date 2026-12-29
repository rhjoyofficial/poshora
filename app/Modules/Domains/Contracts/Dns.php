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
     * @return list<string>
     *
     * @throws LookupFailed
     */
    public function addresses(string $host): array;
}

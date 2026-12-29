<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\Contracts\DomainHost;

/** Local work only: says yes to everything and calls nobody. */
final class LocalDomainHost implements DomainHost
{
    public function open(string $host): string
    {
        return substr("local-$host", 0, 64);
    }

    public function isReady(string $id): bool
    {
        return true;
    }

    public function close(string $id): void {}
}

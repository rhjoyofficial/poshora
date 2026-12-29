<?php

namespace Tests;

use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\LookupFailed;

final class FakeDns implements Dns
{
    /** @var array<string, string> */
    public array $names = [];

    /** @var array<string, list<string>> */
    public array $addresses = [];

    public bool $silent = false;

    public function cname(string $host): ?string
    {
        return $this->silent ? throw new LookupFailed : $this->names[$host] ?? null;
    }

    public function addresses(string $host): array
    {
        return $this->silent ? throw new LookupFailed : $this->addresses[$host] ?? [];
    }
}

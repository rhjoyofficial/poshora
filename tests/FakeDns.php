<?php

namespace Tests;

use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\LookupFailed;
use Closure;

final class FakeDns implements Dns
{
    /** @var array<string, string> */
    public array $names = [];

    /** @var array<string, list<string>> */
    public array $addresses = [];

    public bool $silent = false;

    /** @var array<string, string|null> what the domain's own servers say, if a cache says something else */
    public array $settled = [];

    /** Runs once, after the next answer: something changes while a check is on its way. */
    public ?Closure $then = null;

    public function cname(string $host): ?string
    {
        $answer = $this->silent ? throw new LookupFailed : $this->names[$host] ?? null;
        [$then, $this->then] = [$this->then, null];
        $then?->__invoke();

        return $answer;
    }

    public function settled(string $host): ?string
    {
        return array_key_exists($host, $this->settled) ? $this->settled[$host] : $this->cname($host);
    }

    public function addresses(string $host): array
    {
        return $this->silent ? throw new LookupFailed : $this->addresses[$host] ?? [];
    }
}

<?php

namespace Tests;

use App\Modules\Domains\Contracts\DomainHost;
use RuntimeException;

final class FakeDomainHost implements DomainHost
{
    /** @var array<string, string> id => host */
    public array $open = [];

    public bool $ready = true;

    public bool $down = false;

    public function open(string $host): string
    {
        if ($this->down) {
            throw new RuntimeException('down');
        }
        $this->open["id-$host"] = $host;

        return "id-$host";
    }

    public function isReady(string $id): bool
    {
        return $this->ready && isset($this->open[$id]);
    }

    public function close(string $id): void
    {
        unset($this->open[$id]);
    }
}

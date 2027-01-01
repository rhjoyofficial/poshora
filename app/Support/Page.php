<?php

namespace App\Support;

/** What a stranger's site answered. */
final readonly class Page
{
    public function __construct(public string $url, public int $status, public string $body, public string $kind, public ?int $total = null) {}

    public function isGood(): bool
    {
        return $this->status === 200;
    }
}

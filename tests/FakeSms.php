<?php

namespace Tests;

use App\Modules\Messages\Contracts\SmsSender;
use RuntimeException;

final class FakeSms implements SmsSender
{
    /** @var list<array{phone: string, text: string}> */
    public array $sent = [];

    public bool $broken = false;

    /** Also the ones that ended in an error. */
    public int $tried = 0;

    public function send(string $phone, string $text): void
    {
        $this->tried++;

        if ($this->broken) {
            throw new RuntimeException('The gateway is down.');
        }

        $this->sent[] = compact('phone', 'text');
    }

    public function lastCode(): string
    {
        preg_match('/\d{6,10}/', end($this->sent)['text'] ?? '', $found);

        return $found[0] ?? '';
    }
}

<?php

namespace Tests;

use App\Modules\Messages\Contracts\SmsSender;
use RuntimeException;

final class FakeSms implements SmsSender
{
    /** @var list<array{phone: string, text: string}> */
    public array $sent = [];

    public bool $broken = false;

    public function send(string $phone, string $text): void
    {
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

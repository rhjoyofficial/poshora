<?php

namespace Tests;

use App\Modules\Messages\Contracts\SmsSender;

final class FakeSms implements SmsSender
{
    /** @var list<array{phone: string, text: string}> */
    public array $sent = [];

    public function send(string $phone, string $text): void
    {
        $this->sent[] = compact('phone', 'text');
    }

    public function lastCode(): string
    {
        preg_match('/\d{6,10}/', end($this->sent)['text'] ?? '', $found);

        return $found[0] ?? '';
    }
}

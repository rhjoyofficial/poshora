<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** The line to another company: fixed address, short time, small answer, no forwarding. */
final class Outgoing
{
    private const MOST_BYTES = 1_048_576;

    /** @param array<string, string> $headers */
    public static function to(string $address, #[\SensitiveParameter] array $headers = []): PendingRequest
    {
        return Http::baseUrl($address)->withHeaders($headers)->acceptJson()->asJson()
            ->connectTimeout(5)->timeout(20)
            ->withOptions(['allow_redirects' => false, 'progress' => fn (int $whole, int $come): int => max($whole, $come) > self::MOST_BYTES ? 1 : 0]);
    }
}

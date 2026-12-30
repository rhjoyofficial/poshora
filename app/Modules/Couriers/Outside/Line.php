<?php

namespace App\Modules\Couriers\Outside;

use App\Modules\Couriers\CourierFailed;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The telephone line to a courier: fixed address, short time, small answer, no forwarding. */
final class Line
{
    private const MOST_BYTES = 1_048_576;

    /** @param array<string, string> $headers */
    public static function to(string $address, #[\SensitiveParameter] array $headers = []): PendingRequest
    {
        return Http::baseUrl($address)->withHeaders($headers)->acceptJson()->asJson()
            ->connectTimeout(5)->timeout(20)
            ->withOptions(['allow_redirects' => false, 'progress' => fn (int $whole, int $come): int => max($whole, $come) > self::MOST_BYTES ? 1 : 0]);
    }

    /**
     * @param  Closure(): Response  $call
     * @param  bool  $takes  the call makes something there, so silence is not a no
     * @param  array<string, string>  $names  their field name => ours
     * @param  bool  $aboutKeys  nothing but the keys was sent
     * @return array<mixed>|null null when they do not know it
     *
     * @throws CourierFailed
     */
    public static function answer(Closure $call, bool $takes = false, array $names = [], bool $aboutKeys = false): ?array
    {
        try {
            $answer = $call();
        } catch (HttpClientException $e) {
            // Only when no connection was ever made do we know that nothing was taken.
            throw new CourierFailed($takes && ! $e->getPrevious() instanceof ConnectException ? 'unsure' : 'away');
        }

        $body = $answer->json();
        $body = is_array($body) ? $body : null;
        // Some of them say "all well" in the header and the real number inside.
        $inside = $body['status'] ?? $body['status_code'] ?? $body['code'] ?? null;
        $code = $answer->successful() && is_int($inside) && $inside >= 400 && $inside < 600 ? $inside : $answer->status();

        return match (true) {
            $code === 401 || $code === 403 && $aboutKeys => throw new CourierFailed('keys'),
            // Often a guard in front of them that dislikes a word in the address. The desk finds
            // out which it is, so that one buyer cannot switch off the account of the shop.
            $code === 403 => throw new CourierFailed($takes ? 'refused' : 'away', barred: true),
            $code === 404 && ! $takes => null,
            $code === 429 => throw new CourierFailed('busy'),
            $code >= 400 && $code < 500 && $code !== 408 => throw new CourierFailed('refused', self::fields($body, $names)),
            $code >= 200 && $code < 300 && $body !== null => $body,
            default => throw new CourierFailed($takes ? 'unsure' : 'away'),
        };
    }

    /**
     * @param  array<mixed>|null  $body
     * @param  array<string, string>  $names
     * @return list<string>
     */
    private static function fields(?array $body, array $names): array
    {
        $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];

        return array_values(array_unique(array_intersect_key($names, $errors)));
    }

    /** A short sign from an answer: an id or a word, never a text. */
    public static function sign(mixed $value): ?string
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return preg_match('/^[\w .:\-\/]{1,60}$/uD', $text) === 1 ? $text : null;
    }

    /** "At_the_Sorting-HUB" and "at the sorting hub" are the same word. */
    public static function word(string $said): string
    {
        return trim((string) preg_replace('/[\s_\-.]+/', ' ', strtolower($said)));
    }

    public static function poisha(mixed $taka): ?int
    {
        return is_numeric($taka) && $taka >= 0 && $taka < 1_000_000 ? (int) round((float) $taka * 100) : null;
    }
}

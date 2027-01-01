<?php

namespace App\Modules\Calls\Outside;

use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Told;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** A telephone company that exists only in this program. It rings nobody. */
final class PracticePhones implements PhoneCompany
{
    private const DAY = 86400;

    public function isThere(): bool
    {
        return true;
    }

    public function start(string $key, string $line, string $first, string $then, int $minutes, bool $record): void
    {
        self::keep($key, ['way' => 'out', 'state' => 'ringing', 'line' => $line, 'phone' => $then, 'seconds' => 0, 'took' => $first]);
    }

    public function look(string $key): ?Told
    {
        $kept = Cache::get("practice-call $key");

        return is_array($kept) ? $this->read(['key' => $key] + $kept) : null;
    }

    public function hear(Request $request): ?Told
    {
        $text = (string) $request->getContent();
        $body = json_decode($text, true, 4);

        return is_array($body) && hash_equals(self::sign($text), (string) $request->header('X-Practice-Sign')) ? $this->read($body) : null;
    }

    public function answer(array $phones, int $minutes, bool $record): JsonResponse
    {
        return response()->json(['ring' => $phones, 'minutes' => $minutes, 'record' => $record]);
    }

    /** Three soft tones, so that there is something to hear. */
    public function sound(string $ref): string
    {
        $rate = 8000;
        $waves = '';
        foreach ([440, 550, 660] as $tone) {
            for ($at = 0; $at < $rate; $at++) {
                $waves .= pack('v', (int) (6000 * sin(2 * M_PI * $tone * $at / $rate) * (1 - $at / $rate)) & 0xFFFF);
            }
        }

        return 'RIFF'.pack('V', 36 + strlen($waves)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($waves)).$waves;
    }

    public static function sign(string $text): string
    {
        return hash_hmac('sha256', $text, 'practice'.config('app.key'));
    }

    /** @param array<string, mixed> $call */
    public static function keep(string $key, array $call): void
    {
        Cache::put("practice-call $key", $call, self::DAY);
    }

    /** @param array<mixed> $body */
    private function read(array $body): ?Told
    {
        [$key, $way, $state] = [$body['key'] ?? null, $body['way'] ?? null, $body['state'] ?? null];
        $word = fn (string $name): ?string => is_string($body[$name] ?? null) ? $body[$name] : null;

        return is_string($key) && in_array($way, ['in', 'out'], true) && in_array($state, ['asks', 'ringing', 'talking', 'done', 'missed', 'failed'], true)
            ? new Told($key, $way, $state, $word('line'), $word('phone'), is_int($body['seconds'] ?? null) ? $body['seconds'] : 0, $word('took'), $word('sound'), ($body['noticed'] ?? null) === true) : null;
    }
}

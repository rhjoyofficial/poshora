<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\SignInCode;
use App\Modules\Messages\Contracts\SmsSender;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Sends a code and returns its id. The browser that asked keeps the id, so a
 * stranger who asks for the same phone can neither use up the tries nor
 * replace the code of its real owner.
 */
final class SendSignInCode
{
    public const MINUTES = 5;

    public function __construct(private readonly SmsSender $sms) {}

    /** @param bool $known this browser has signed in with this phone before */
    public function __invoke(string $phone, string $ip, bool $known = false): int
    {
        // Every SMS costs money, so the limits also protect the balance.
        if ($known) {
            // Its own counters: strangers cannot lock out a returning owner.
            $this->limit("code:known-wait:$phone", 1, 60);
            $this->limit("code:known:$phone", 5, 3600);
        } else {
            $this->limit("code:wait:$phone|$ip", 1, 60);
            $this->limit("code:pair:$phone|$ip", 5, 3600);
            $this->limit("code:phone:$phone", 10, 3600);
            // High on purpose: mobile networks put many people behind one address.
            $this->limit("code:ip:$ip", 100, 3600);
        }

        $code = (string) random_int(100000, 999999);

        SignInCode::query()->where('phone', $phone)->where('ends_at', '<', now())->delete();
        $row = SignInCode::query()->create([
            'phone' => $phone,
            'code_hash' => self::hash($phone, $code),
            'ends_at' => now()->addMinutes(self::MINUTES),
        ]);

        $this->sms->send($phone, __('sms.sign_in_code', ['code' => $code, 'minutes' => self::MINUTES]));

        return $row->id;
    }

    public static function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "$phone|$code", (string) config('app.key'));
    }

    /** Counts first and asks after, so requests sent together cannot slip past. */
    private function limit(string $key, int $times, int $seconds): void
    {
        if (RateLimiter::hit($key, $seconds) > $times) {
            throw ValidationException::withMessages([
                'phone' => __('auth.wait', ['seconds' => max(1, RateLimiter::availableIn($key))]),
            ]);
        }
    }
}

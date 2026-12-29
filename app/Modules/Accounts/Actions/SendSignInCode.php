<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\SignInCode;
use App\Modules\Messages\Contracts\SmsSender;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class SendSignInCode
{
    public const MINUTES = 5;

    public function __construct(private readonly SmsSender $sms) {}

    public function __invoke(string $phone, string $ip): void
    {
        // Every SMS costs money, so the limits also protect the balance.
        $this->limit("code:wait:$phone", 1, 60);
        $this->limit("code:phone:$phone", 5, 3600);
        $this->limit("code:ip:$ip", 20, 3600);

        $code = (string) random_int(100000, 999999);

        SignInCode::query()->where('phone', $phone)->delete();
        SignInCode::query()->create([
            'phone' => $phone,
            'code_hash' => self::hash($phone, $code),
            'ends_at' => now()->addMinutes(self::MINUTES),
        ]);

        $this->sms->send($phone, __('sms.sign_in_code', ['code' => $code, 'minutes' => self::MINUTES]));
    }

    public static function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "$phone|$code", (string) config('app.key'));
    }

    private function limit(string $key, int $times, int $seconds): void
    {
        if (! RateLimiter::attempt($key, $times, fn () => true, $seconds)) {
            throw ValidationException::withMessages([
                'phone' => __('auth.wait', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }
    }
}

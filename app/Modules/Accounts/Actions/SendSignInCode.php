<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\SignInCode;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Watching\Outside;
use App\Support\Counter;
use App\Support\Network;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sends a code by SMS.
 *
 * Normally a code belongs to the browser that asked, so a stranger who asks for
 * the same phone can neither use up its tries nor replace it. A stranger can
 * still use up the number of codes a phone gets. From then on the phone gets
 * one long code now and then, and every browser may use the newest one. It is
 * too long to guess, so it needs no limit on tries, and whoever holds the phone
 * can always sign in.
 */
final class SendSignInCode
{
    public const MINUTES = 5;

    public const LONG_MINUTES = 15;

    /** A new long code is sent when the old one has less than this left. */
    private const LONG_LEFT = 5;

    private const CODES_AN_HOUR = 5;

    /** More than a phone can need while messages arrive. Reached only when they do not. */
    private const LONG_AN_HOUR = 8;

    /** After that many, one more each time these minutes pass, so a sender that broke down for a while shuts nobody out for an hour. */
    private const THEN_EVERY = 5;

    public function __construct(private readonly SmsSender $sms) {}

    /**
     * @param  string  $browser  something that stays the same in one browser
     * @param  bool  $known  this browser has signed in with this phone before
     */
    public function __invoke(string $phone, string $ip, string $browser, bool $known = false): SignInCode
    {
        $this->limit('code:wait:'.hash('sha256', "$phone|$browser"), 1, 60, 'auth.wait');

        [$row, $code] = DB::transaction(function () use ($phone, $ip, $known): array {
            // One at a time for each phone, so codes asked for together are counted right.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["sign-in $phone"]);

            SignInCode::query()->where('phone', $phone)->where('created_at', '<', now()->subHour())->delete();
            $kind = $known ? 'known' : 'browser';

            if (SignInCode::query()->where('phone', $phone)->where('kind', $kind)->count() < self::CODES_AN_HOUR) {
                $this->countSms($ip, $known);

                return $this->make($phone, $kind, 6, self::MINUTES);
            }

            // One that is still on its way counts for a minute. After that the server
            // must have stopped before it was sent.
            $newest = SignInCode::query()->where('phone', $phone)->where('kind', 'long')->whereNull('used_at')
                ->where('ends_at', '>', now()->addMinutes(self::LONG_LEFT))
                ->where(fn (Builder $q) => $q->whereNotNull('sent_at')->orWhere('created_at', '>', now()->subMinute()))
                ->latest('id')->first();

            // No SMS goes out for this one, so it works even when no more may be sent.
            if ($newest !== null) {
                return [$newest, null];
            }

            $long = SignInCode::query()->where('phone', $phone)->where('kind', 'long');
            $next = $long->max('created_at');
            $next = is_string($next) ? CarbonImmutable::parse($next)->addMinutes(self::THEN_EVERY) : now();

            if ($next->isFuture() && $long->count() >= self::LONG_AN_HOUR) {
                throw ValidationException::withMessages(['phone' => __('auth.sms_down', ['minutes' => max(1, (int) ceil(now()->diffInSeconds($next) / 60))])]);
            }
            $this->countSms($ip, $known);

            return $this->make($phone, 'long', 10, self::LONG_MINUTES);
        });

        if ($code !== null) {
            $this->deliver($row, $code);
        }

        return $row;
    }

    private function deliver(SignInCode $row, string $code): void
    {
        try {
            $this->sms->send($row->phone, __('sms.sign_in_code', [
                'code' => $code,
                'minutes' => $row->kind === 'long' ? self::LONG_MINUTES : self::MINUTES,
            ]));
            $row->update(['sent_at' => now()]);
            Outside::worked('sms');
        } catch (Throwable $e) {
            // Nobody is told to look for this one. The row stays, because the message
            // may have gone out and cost money all the same, so it must be counted.
            $row->update(['used_at' => now()]);
            report($e);
            Outside::failed('sms');

            throw ValidationException::withMessages(['phone' => __('auth.sms_failed')]);
        }
    }

    public static function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "$phone|$code", (string) config('app.key'));
    }

    /** @return array{SignInCode, string} */
    private function make(string $phone, string $kind, int $digits, int $minutes): array
    {
        $code = (string) random_int(10 ** ($digits - 1), 10 ** $digits - 1);

        return [SignInCode::query()->create([
            'phone' => $phone,
            'kind' => $kind,
            'code_hash' => self::hash($phone, $code),
            'ends_at' => now()->addMinutes($minutes),
        ])->refresh(), $code];
    }

    /**
     * Every SMS costs money. A known browser has its own small number per phone,
     * so it does not have to share these two limits with strangers.
     */
    private function countSms(string $ip, bool $known): void
    {
        if ($known) {
            return;
        }

        $this->limit('code:from:'.Network::of($ip), (int) config('poshora.sms_limits.address'), 3600, 'auth.busy');
        $this->limit('code:all', (int) config('poshora.sms_limits.all'), 3600, 'auth.busy', fn () => Log::critical('The hourly limit for sign-in SMS is reached.'));
    }

    /** Counts first and asks after, so requests sent together cannot slip past. */
    private function limit(string $key, int $times, int $seconds, string $text, ?callable $reached = null): void
    {
        $count = Counter::hit($key, $seconds);

        if ($count <= $times) {
            return;
        }

        if ($count === $times + 1 && $reached !== null) {
            $reached();
        }

        $left = Counter::secondsLeft($key, $seconds);

        throw ValidationException::withMessages([
            'phone' => __($text, ['seconds' => $left, 'minutes' => (int) ceil($left / 60)]),
        ]);
    }
}

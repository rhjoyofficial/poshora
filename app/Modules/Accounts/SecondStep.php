<?php

namespace App\Modules\Accounts;

use App\Modules\Accounts\Jobs\WarnOfLoss;
use App\Modules\Accounts\Models\RecoveryCode;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserKey;
use App\Support\Audit\AuditLog;
use App\Support\Counter;
use App\Support\Phone;
use App\Support\Totp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The second proof of a person, after the phone.
 *
 * Whoever calls has told the database who the person is. The row rules show
 * nobody the key of somebody else.
 */
final class SecondStep
{
    /** How long a proof is good for things that touch money. */
    public const FRESH = 600;

    /** Whoever lost everything waits this long, so the real owner can still say no. */
    public const WAIT_HOURS = 72;

    /** After that time an old question about a lost key counts no more. */
    private const WAIT_ENDS_DAYS = 14;

    /** A key that was begun and not finished is good for this long. */
    private const BEGUN_MINUTES = 30;

    /** The way of a person who is signed in already. */
    public const INSIDE = 'inside';

    private const TRIES = 5;

    private const TRIES_A_DAY = 30;

    private const CODES = 10;

    /** Without letters and digits that look alike on paper. */
    private const LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private readonly AuditLog $audit) {}

    public function isOn(User $user): bool
    {
        return UserKey::query()->whereKey($user->id)->whereNotNull('confirmed_at')->exists();
    }

    /** The key that waits for its first code. It is shown until then and never again. */
    public function waiting(User $user): ?string
    {
        return self::unfinished()->whereKey($user->id)->first()?->secret;
    }

    public function begin(User $user): void
    {
        DB::transaction(function () use ($user): void {
            UserKey::query()->whereKey($user->id)->whereNull('confirmed_at')->delete();
            // One that is on stays as it is.
            $this->isOn($user) || UserKey::query()->create(['user_id' => $user->id, 'secret' => Totp::newSecret()]);
        });
    }

    /** @return list<string> the codes for paper, shown this one time */
    public function confirm(User $user, string $typed): array
    {
        $this->slowDown($user, self::INSIDE);

        $codes = DB::transaction(function () use ($user, $typed): ?array {
            $key = self::unfinished()->lockForUpdate()->find($user->id);
            $step = $key === null ? null : Totp::step($key->secret, self::clean($typed), now()->getTimestamp(), 0);

            if ($key === null || $step === null) {
                return null;
            }

            $key->update(['confirmed_at' => now(), 'last_step' => $step]);
            $this->audit->write('person.second_on', $user);

            return $this->makeCodes($user);
        });

        $codes ?? $this->wrong();
        $this->forgiveTries($user, self::INSIDE);

        return $codes;
    }

    /**
     * @param  string  $way  what the person proved before this: the phone, Google, or that they are signed in
     *
     * @throws ValidationException
     */
    public function check(User $user, string $typed, string $way): void
    {
        $this->slowDown($user, $way);
        $typed = self::clean($typed);

        $right = DB::transaction(function () use ($user, $typed): bool {
            // Locked, so one code sent twice at the same moment opens one door.
            $key = UserKey::query()->whereNotNull('confirmed_at')->lockForUpdate()->find($user->id);

            if ($key === null) {
                return false;
            }

            if (preg_match('/^\d{6}$/', $typed) === 1) {
                $step = Totp::step($key->secret, $typed, now()->getTimestamp(), $key->last_step);

                if ($step === null) {
                    return false;
                }
                $key->last_step = $step;
            } elseif (RecoveryCode::query()->where('user_id', $user->id)->where('code_hash', self::hash($typed))->whereNull('used_at')->update(['used_at' => now()]) === 1) {
                $this->audit->write('person.recovery_code_used', $user);
            } else {
                return false;
            }

            // Whoever has the key has not lost it.
            $key->lost_at = null;

            return $key->save();
        });

        $right || $this->wrong();
        $this->forgiveTries($user, $way);
    }

    public function codesLeft(User $user): int
    {
        return RecoveryCode::query()->where('user_id', $user->id)->whereNull('used_at')->count();
    }

    /** @return list<string> */
    public function newCodes(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            UserKey::query()->whereNotNull('confirmed_at')->lockForUpdate()->findOrFail($user->id);
            $this->audit->write('person.recovery_codes_new', $user);

            return $this->makeCodes($user);
        });
    }

    public function off(User $user, string $why = 'person.second_off'): void
    {
        DB::transaction(function () use ($user, $why): void {
            UserKey::query()->whereKey($user->id)->delete() === 0 || $this->audit->write($why, $user);
        });
    }

    /** The phone with the app is gone and so is the paper. */
    public function lose(User $user): void
    {
        $since = DB::transaction(function () use ($user): ?CarbonImmutable {
            $key = UserKey::query()->whereNotNull('confirmed_at')->lockForUpdate()->find($user->id);

            if ($key === null || self::counts($key->lost_at)) {
                return null;
            }

            $key->update(['lost_at' => $now = CarbonImmutable::now()->startOfSecond()]);
            $this->audit->write('person.second_losing', $user);

            return $now;
        });

        if ($since === null) {
            return;
        }
        foreach ([0, 24, 48] as $hours) {
            WarnOfLoss::dispatch($user->id, $since->getTimestamp())->delay($since->addHours($hours));
        }
    }

    public function notLost(User $user): void
    {
        UserKey::query()->whereKey($user->id)->whereNotNull('lost_at')->update(['lost_at' => null]) === 0
            || $this->audit->write('person.second_kept', $user);
    }

    /** When the second step goes away because somebody said it is lost. */
    public function losesAt(User $user): ?CarbonImmutable
    {
        $since = UserKey::query()->find($user->id)?->lost_at;

        return self::counts($since) ? $since->addHours(self::WAIT_HOURS) : null;
    }

    /** The wait is over and nobody said no. */
    public function goOnWithout(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            UserKey::query()->lockForUpdate()->find($user->id);

            if (! $this->losesAt($user)?->isPast()) {
                return false;
            }
            $this->off($user, 'person.second_lost');

            return true;
        });
    }

    /** Ends every visit of this person on every other device. */
    public function signOutOthers(User $user, Request $request): void
    {
        $user->forceFill(['signed_out_at' => now()->startOfSecond(), 'remember_token' => Str::random(60)])->save();
        Auth::login($user, remember: true);
        $request->session()->put('signed_in_at', now()->getTimestamp());
        $this->audit->write('person.signed_out_others', $user);
    }

    /**
     * Begun and not left lying for long.
     *
     * @return Builder<UserKey>
     */
    private static function unfinished(): Builder
    {
        return UserKey::query()->whereNull('confirmed_at')->where('created_at', '>', now()->subMinutes(self::BEGUN_MINUTES));
    }

    /** @phpstan-assert-if-true CarbonImmutable $since */
    private static function counts(?CarbonImmutable $since): bool
    {
        return $since !== null && $since->addDays(self::WAIT_ENDS_DAYS)->isFuture();
    }

    /** @return list<string> */
    private function makeCodes(User $user): array
    {
        RecoveryCode::query()->where('user_id', $user->id)->delete();
        $codes = [];

        while (count($codes) < self::CODES) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }
            $codes[$code] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        foreach (array_keys($codes) as $code) {
            RecoveryCode::query()->create(['user_id' => $user->id, 'code_hash' => self::hash((string) $code)]);
        }

        return array_values($codes);
    }

    private static function clean(string $typed): string
    {
        return Str::upper((string) preg_replace('/[^0-9A-Za-z]/', '', Phone::latinDigits($typed)));
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', "recovery|$code", (string) config('app.key'));
    }

    /**
     * Counted before looking, so many guesses at one moment are counted one by one. Each way to this door
     * has a count of its own: whoever stole the phone number guesses it full, and the owner still comes in with Google.
     */
    private function slowDown(User $user, string $way): void
    {
        foreach ([[self::TRIES, 900, 'soon'], [self::TRIES_A_DAY, 86400, 'day']] as [$most, $seconds, $name]) {
            /** @var object{tries: int, ends_at: string} $count */
            $count = DB::selectOne('
                insert into second_tries as t (user_id, way, span, tries, ends_at) values (?, ?, ?, 1, ?)
                on conflict (user_id, way, span) do update set
                    tries = case when t.ends_at <= ? then 1 else t.tries + 1 end, ends_at = case when t.ends_at <= ? then excluded.ends_at else t.ends_at end
                returning tries, ends_at', [$user->id, $way, $name, now()->addSeconds($seconds)->toIso8601String(), $now = now()->toIso8601String(), $now]);
            if ($count->tries > $most) {
                throw ValidationException::withMessages(['code' => __('auth.second_slow', ['minutes' => max(1, (int) ceil(now()->diffInSeconds(CarbonImmutable::parse($count->ends_at)) / 60))])]);
            }
        }
    }

    private function forgiveTries(User $user, string $way): void
    {
        DB::table('second_tries')->where('user_id', $user->id)->where('way', $way)->delete();
    }

    private function wrong(): never
    {
        Counter::hit('watch:wrong-codes', 3600);

        throw ValidationException::withMessages(['code' => __('auth.second_wrong')]);
    }
}

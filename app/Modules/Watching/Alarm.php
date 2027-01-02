<?php

namespace App\Modules\Watching;

use App\Modules\Messages\Contracts\SmsSender;
use App\Support\Counter;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** Reaches our own people. Sent at once and not through a queue: that may be what stands still. */
final class Alarm
{
    /** Two parts of an SMS in plain letters. */
    private const LONGEST = 300;

    /**
     * For all phones together. A fault of this watch must not cost a fortune. Strangers can set off only a few
     * kinds of fault, and each kind has its own share (see Watch), so they never come near this number.
     */
    public const SMS_A_DAY = 200;

    /** With those that ended in an error. Such a one may have gone out and cost money all the same. */
    public const TRIES_A_DAY = 500;

    /** @return bool whether at least one way took it */
    public function send(string $text): bool
    {
        $text = Str::limit(Str::ascii("Poshora: $text"), self::LONGEST);
        $reached = false;
        foreach (self::phones() as $phone) {
            $left = self::SMS_A_DAY - Counter::now('watch:sms');
            if ($left <= 0 || Counter::hit('watch:sms-tries', 86400) > self::TRIES_A_DAY) {
                break;
            }
            $last = $left <= count(self::phones()) ? ' This is the last SMS of this day.' : '';
            if ($this->try('sms', fn () => app(SmsSender::class)->send($phone, $text.$last))) {
                Counter::hit('watch:sms', 86400);
                $reached = true;
            }
        }
        $mail = (string) config('poshora.watch.mail');

        return ($mail !== '' && $this->try('mail', fn () => Mail::raw($text, fn ($letter) => $letter->to($mail)->subject('Poshora needs somebody')))) || $reached;
    }

    /** @return list<string> */
    public static function phones(): array
    {
        return array_values(array_filter(array_map(Phone::normalise(...), explode(',', (string) config('poshora.watch.phones')))));
    }

    private function try(string $way, callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            // Not as an error: that would be one more fault to tell of.
            Log::warning('An alarm did not go out', ['way' => $way, 'fault' => $e::class]);

            return false;
        }
    }
}

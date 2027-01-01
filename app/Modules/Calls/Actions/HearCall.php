<?php

namespace App\Modules\Calls\Actions;

use App\Modules\Calls\Http\CallDoorController;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Models\CallSound;
use App\Modules\Calls\OrderOfCall;
use App\Modules\Calls\Told;
use App\Support\Phone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Writes down what the company tells. The same news may come twice, late or in the wrong order. */
final class HearCall
{
    /** More at once do not come to a small shop. Whoever sends them wants to empty its balance. */
    private const AT_ONCE = 5;

    /** Of the same number. Somebody who calls again at once may be faster than the news that the first call ended. */
    private const ONE_AT_ONCE = 2;

    /** They are not one person. But they must not take every place, so that somebody with a number still gets through. */
    private const HIDDEN_AT_ONCE = 3;

    private const ONE_AN_HOUR = 10;

    /** A recording that is told of later than this is not fetched any more. */
    private const SOUND_DAYS = 90;

    /**
     * Whom to ring and for how long. Nobody, when nobody can or the balance is empty.
     *
     * @return array{phones: list<string>, minutes: int, record: bool}
     */
    public function ask(Told $told, bool $closed): array
    {
        $nobody = ['phones' => [], 'minutes' => 0, 'record' => false];
        $call = $this->comeIn($told);
        if ($call === null) {
            return $nobody;
        }
        $ring = CallLine::mine()?->toRing() ?? [];
        if ($call->ended_at !== null) {
            return $nobody;
        }
        if ($closed) {
            $call->minutes > 0 || $call->become('missed');

            return $nobody;
        }
        // Asked once more: the same answer, and the money is not held again.
        if ($call->minutes > 0) {
            return ['phones' => array_column($ring, 'phone'), 'minutes' => $call->minutes, 'record' => $call->record];
        }
        if ($ring === [] || self::tooMany($call)) {
            $call->become('missed');

            return $nobody;
        }
        try {
            $minutes = (int) DB::transaction(fn () => DB::scalar('select hold_call(?, ?)', [$call->id, Call::MOST]));
        } catch (QueryException $e) {
            if ($e->getCode() === 'PS006') {
                // Asked twice in the same moment, and the other one was faster. Both get the same answer.
                $call->refresh();

                return $call->ended_at !== null || $call->minutes < 1 ? $nobody : ['phones' => array_column($ring, 'phone'), 'minutes' => $call->minutes, 'record' => $call->record];
            }
            $e->getCode() === 'PS013' || throw $e;
            $call->become('missed');

            return $nobody;
        }
        $call->update(['ask_at' => now()->addMinutes($minutes + 5)]);

        return ['phones' => array_column($ring, 'phone'), 'minutes' => $minutes, 'record' => $call->record];
    }

    public function tell(Told $told): void
    {
        $call = $told->way === 'in' ? $this->comeIn($told) : Call::query()->where('key', $told->key)->first();
        if ($call === null || $told->state === 'asks') {
            return;
        }
        // Whoever took it. Only somebody of this shop can have been rung.
        if ($told->way === 'in' && $told->took !== null && $call->user_id === null) {
            $took = array_find(CallLine::mine()?->toRing() ?? [], fn (array $one) => $one['phone'] === Phone::normalise($told->took));
            $took === null || $call->update(['user_id' => $took['user']]);
        }
        // They talked, so a call of the same number that nobody took needs nobody any more.
        if ($call->become($told->state, $told->seconds) && $told->state === 'done' && $call->phone !== null) {
            Call::missed()->where('phone', $call->phone)->where('id', '<', $call->id)->update(['seen_at' => now()]);
        }
        // Only when we asked for it and both were told. Anything else is never fetched.
        if ($told->noticed && preg_match('/^[\x21-\x7E]{1,500}$/D', (string) $told->sound) === 1) {
            $this->keep($call, (string) $told->sound);
        }
    }

    /** What was deleted once stays deleted, however often the company tells of it. */
    private function keep(Call $call, string $ref): void
    {
        DB::transaction(function () use ($call, $ref): void {
            $now = Call::query()->lockForUpdate()->findOrFail($call->id);
            if ($now->record && ! $now->sound_gone && $now->created_at->gt(now()->subDays(self::SOUND_DAYS)) && $now->sound()->doesntExist()) {
                CallSound::query()->insertOrIgnore(['shop_id' => $now->shop_id, 'call_id' => $now->id, 'ref' => $ref]);
            }
        });
    }

    /** Calls whose end was never told do not count for longer than a call can last. */
    private static function tooMany(Call $call): bool
    {
        $open = Call::query()->where('way', 'in')->whereNull('ended_at')->where('created_at', '>', DB::raw('now() - make_interval(mins => '.(Call::MOST + 5).')'))->pluck('phone');

        return $open->count() > self::AT_ONCE || $open->filter(fn (?string $phone) => $phone === $call->phone)->count() > ($call->phone === null ? self::HIDDEN_AT_ONCE : self::ONE_AT_ONCE)
            || Call::query()->where('way', 'in')->where('phone', $call->phone)->where('created_at', '>', DB::raw("now() - interval '1 hour'"))->count() > self::ONE_AN_HOUR;
    }

    /** Null for a call that was forgotten together with its buyer. */
    private function comeIn(Told $told): ?Call
    {
        $there = Call::query()->where('key', $told->key)->first();
        if ($there !== null) {
            return $there;
        }
        if (DB::table('gone_calls')->where('key', $told->key)->exists()) {
            return null;
        }
        $phone = self::caller($told->phone);
        $line = CallLine::query()->firstOrFail();
        Call::query()->insertOrIgnore([
            'shop_id' => $line->shop_id, 'record' => $line->record, 'key' => $told->key, 'way' => 'in', 'phone' => $phone, 'order_id' => OrderOfCall::find($phone), 'ask_at' => now()->addMinutes(Call::MOST + 5),
        ]);

        return Call::query()->where('key', $told->key)->firstOrFail();
    }

    /** From abroad or from a desk as well. Anything else counts as hidden. */
    private static function caller(?string $typed): ?string
    {
        $plain = preg_replace('/[\s\-().]/', '', $typed ?? '');

        // 02 55012345 and +88 02 55012345 are the same desk.
        return Phone::normalise($typed) ?? CallDoorController::line($typed) ?? (preg_match('/^\+?[0-9]{3,15}$/D', (string) $plain) === 1 ? (string) $plain : null);
    }
}

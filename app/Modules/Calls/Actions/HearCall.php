<?php

namespace App\Modules\Calls\Actions;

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

    /**
     * Whom to ring and for how long. Nobody, when nobody can or the balance is empty.
     *
     * @return array{phones: list<string>, minutes: int, record: bool}
     */
    public function ask(Told $told, bool $closed): array
    {
        $call = $this->comeIn($told);
        $nobody = ['phones' => [], 'minutes' => 0, 'record' => false];
        $ring = CallLine::mine()?->toRing() ?? [];
        if ($closed || $call->ended_at !== null) {
            return $nobody;
        }
        // Asked once more: the same answer, and the money is not held again.
        if ($call->minutes > 0) {
            return ['phones' => array_column($ring, 'phone'), 'minutes' => $call->minutes, 'record' => $call->record];
        }
        if ($ring === [] || Call::query()->where('way', 'in')->whereNull('ended_at')->count() > self::AT_ONCE) {
            $call->become('missed');

            return $nobody;
        }
        try {
            $minutes = (int) DB::transaction(fn () => DB::scalar('select hold_call(?, ?)', [$call->id, Call::MOST]));
        } catch (QueryException $e) {
            if ($e->getCode() === 'PS006') {
                // Asked twice in the same moment, and the other one was faster. Both get the same answer.
                $call->refresh();

                return $call->ended_at !== null ? $nobody : ['phones' => array_column($ring, 'phone'), 'minutes' => $call->minutes, 'record' => $call->record];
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
        // Only when we asked for it and both were told. Anything else is never fetched.
        if ($told->sound !== null && $told->sound !== '' && strlen($told->sound) <= 500 && $told->noticed && $call->record) {
            CallSound::query()->insertOrIgnore(['shop_id' => $call->shop_id, 'call_id' => $call->id, 'ref' => $told->sound]);
        }
        // They talked, so a call of the same number that nobody took needs nobody any more.
        if ($call->become($told->state, $told->seconds) && $told->state === 'done' && $call->phone !== null) {
            Call::missed()->where('phone', $call->phone)->where('id', '<', $call->id)->update(['seen_at' => now()]);
        }
    }

    private function comeIn(Told $told): Call
    {
        $there = Call::query()->where('key', $told->key)->first();
        if ($there !== null) {
            return $there;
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

        return Phone::normalise($typed) ?? (preg_match('/^\+?[0-9]{3,15}$/D', (string) $plain) === 1 ? (string) $plain : null);
    }
}

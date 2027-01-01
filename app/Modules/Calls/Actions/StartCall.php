<?php

namespace App\Modules\Calls\Actions;

use App\Modules\Accounts\Models\User;
use App\Modules\Calls\CallFailed;
use App\Modules\Calls\CallRefused;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\OrderOfCall;
use App\Modules\Orders\Models\Order;
use App\Support\Counter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The phone of the person rings, and after it the buyer. The money for the longest length is held before anything rings. */
final class StartCall
{
    private const IN_TEN_MINUTES = 10;

    /** To the same number from one shop. Whoever is called more often is being troubled. */
    private const A_BUYER_A_DAY = 5;

    private const A_SHOP_A_DAY = 200;

    public function __construct(private readonly PhoneCompany $company) {}

    /** @throws CallRefused */
    public function __invoke(User $person, string $phone, ?Order $order = null): Call
    {
        $line = CallLine::mine() ?? throw new CallRefused('line');
        $person->phone !== $phone && $phone !== $line->number || throw new CallRefused('self');
        Counter::hit("calls person $person->id", 600) <= self::IN_TEN_MINUTES || throw new CallRefused('often');

        try {
            $call = DB::transaction(function () use ($person, $phone, $order, $line): Call {
                // One after the other, so that two people do not pass a limit together. Calls that never rang do not count.
                CallLine::query()->lockForUpdate()->findOrFail($line->id);
                $today = fn (): Builder => Call::query()->where('way', 'out')->where(fn (Builder $any) => $any->where('state', '<>', 'failed')->orWhere('rang', true))->where('created_at', '>', DB::raw("now() - interval '1 day'"));
                $today()->where('phone', $phone)->count() < self::A_BUYER_A_DAY || throw new CallRefused('buyer');
                $today()->count() < self::A_SHOP_A_DAY || throw new CallRefused('day');
                $call = Call::query()->create([
                    'key' => (string) Str::uuid(), 'way' => 'out', 'phone' => $phone, 'order_id' => $order->id ?? OrderOfCall::find($phone), 'user_id' => $person->id, 'record' => $line->record, 'ask_at' => now()->addMinutes(3),
                ]);
                DB::select('select hold_call(?, ?)', [$call->id, Call::MOST]);

                return $call->refresh();
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'PS013' => new CallRefused(Call::query()->whereNull('ended_at')->exists() ? 'held' : 'money'), '23505' => new CallRefused('busy'), default => $e,
            };
        }

        try {
            $this->company->start($call->key, $line->number, $person->phone, $phone, $call->minutes, $call->record);
        } catch (CallFailed $e) {
            // Without a sure answer it may be ringing. Then we ask in a minute.
            if ($e->sure) {
                $call->become('failed');
                throw new CallRefused('company');
            }
            $call->update(['ask_at' => now()->addMinute()]);

            return $call;
        }
        $call->become('ringing');
        $call->update(['ask_at' => now()->addMinutes($call->minutes + 5)]);

        return $call->refresh();
    }
}

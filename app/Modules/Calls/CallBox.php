<?php

namespace App\Modules\Calls;

use App\Modules\Accounts\Models\User;
use App\Modules\Balance\Wallet;
use App\Modules\Calls\Http\SoundController;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Models\CallSound;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Stamp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** The calls with one buyer, as they stand beside an order or a customer. */
final class CallBox
{
    private const LAST = 10;

    /**
     * @param  list<string>  $phones
     * @return array<string, mixed>|null null when this shop has no number, or this person does not call buyers
     */
    public static function of(Request $request, array $phones, ?int $order = null): ?array
    {
        $member = $request->attributes->get('member');
        $line = CallLine::live();
        if ($line === null || ! $member instanceof Member || $member->role === Role::Support || ! $member->may(Permission::Orders)) {
            return null;
        }
        $calls = Call::query()->where(fn (Builder $any) => $any->whereIn('phone', $phones)->when($order !== null, fn (Builder $more) => $more->orWhere('order_id', $order)))
            ->orderByDesc('id')->limit(self::LAST)->get();

        return self::start($line, $request) + ['rows' => self::rows(array_values($calls->all()), SoundController::mayHear($member)), 'missed' => Call::missed()->whereIn('phone', $phones)->count()];
    }

    /** @return array{line: string, mine: string, price: string|null, minutes: int, comes: int, record: bool} what somebody has to know before calling */
    public static function start(CallLine $line, Request $request): array
    {
        $user = $request->user();
        $price = Wallet::price('call');
        $enough = Wallet::enoughFor('call');

        return ['line' => Phone::local($line->number), 'mine' => $user instanceof User ? Phone::local($user->phone) : '', 'price' => $price === 0 ? null : Money::show($price), 'minutes' => min(Call::MOST, $enough ?? Call::MOST), 'comes' => $enough === null ? Call::MOST : min(Call::MOST, $enough, max(1, intdiv($enough, 2))), 'record' => $line->record];
    }

    /**
     * @param  list<Call>  $calls
     * @return list<array<string, mixed>>
     */
    public static function rows(array $calls, bool $hears): array
    {
        $sounds = $hears ? CallSound::query()->whereIn('call_id', array_map(fn (Call $call) => $call->id, $calls))->get()->keyBy('call_id') : collect();
        $people = Member::query()->whereIn('user_id', array_filter(array_map(fn (Call $call) => $call->user_id, $calls)))->pluck('name', 'user_id');

        return array_map(fn (Call $call) => [
            'id' => $call->id, 'way' => $call->way, 'phone' => $call->phone === null ? null : Phone::local($call->phone), 'can' => Phone::normalise($call->phone) !== null, 'state' => $call->state, 'seconds' => $call->seconds,
            'who' => $call->user_id === null ? null : $people->get($call->user_id), 'note' => $call->note, 'at' => $call->created_at->toIso8601String(),
            'waits' => $call->way === 'in' && $call->state === 'missed' && $call->seen_at === null, 'open' => $call->ended_at === null, 'seen' => Stamp::of($call, ['note']), 'sound' => $sounds->get($call->id)?->state(),
        ], $calls);
    }
}

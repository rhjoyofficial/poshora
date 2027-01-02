<?php

namespace App\Modules\Payouts\Http;

use App\Modules\Payouts\Books;
use App\Modules\Payouts\Dues;
use App\Modules\Payouts\Known;
use App\Modules\Payouts\Looked;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutLine;
use App\Modules\Payouts\Pair;
use App\Modules\Payouts\Row;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Support\Day;
use App\Support\Money;
use Illuminate\Http\Request;

/** What the pages of the courier's money show. */
final class PayoutView
{
    /** More would only make the page slow. How many there are is always said. */
    private const MOST = 300;

    private const MOST_CLAIMED = 100;

    /** @return array<string, mixed> */
    public static function open(Looked $look, Payout $payout, Request $request): array
    {
        $about = ['headings' => array_column($look->reading->headings, 'heading'), 'columns' => array_map(fn (int $at) => array_column($look->reading->headings, 'heading', 'place')[$at] ?? '', $look->reading->where)];
        if (! $look->enough) {
            return [...$about, 'enough' => false];
        }

        return [...$about, 'enough' => true, 'seen' => $look->sign(), 'said' => $look->said, 'unread' => $look->has('unread'), ...self::rows($look->pairs, $look->missing, $look->sums(), $payout, $request)];
    }

    /** @return array<string, mixed> */
    public static function closed(Payout $payout, Books $books, Request $request): array
    {
        $lines = $payout->lines()->get()->all();
        $known = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map(fn (PayoutLine $line) => $line->parcel_id, $lines)))), 1000) as $some) {
            $known += $books->ask('and k.id in ('.implode(',', array_fill(0, count($some), '?')).')', $some);
        }
        $pairs = $sums = [];
        $seen = [];
        foreach ($lines as $line) {
            $pair = new Pair(new Row($line->place, (string) $line->code, (string) $line->about, $line->collected, $line->charge, $line->fee, $line->paid), $known[$line->parcel_id ?? 0] ?? null, $line->faults);
            // What is still open today, not on the day it was closed.
            if ($pair->parcel !== null && ! isset($seen[$pair->parcel->id]) && $payout->state === 'closed') {
                $pair->short = $pair->parcel->owed();
                $pair->due = $pair->parcel->due();
                $seen[$pair->parcel->id] = true;
            }
            $pairs[] = $pair;
        }
        foreach (['collected' => fn (Row $row) => $row->collected, 'charge' => fn (Row $row) => $row->charge + $row->fee, 'paid' => fn (Row $row) => $row->paid] as $name => $of) {
            $sums[$name] = array_sum(array_map(fn (Pair $pair) => $of($pair->row), $pairs));
        }

        return ['enough' => true, 'said' => null, 'unread' => false, ...self::rows($pairs, [], $sums, $payout, $request)];
    }

    /**
     * Sums of all, and the longest waiting ones one by one.
     *
     * @return array<string, mixed>
     */
    public static function owed(Books $books, string $courier, Request $request): array
    {
        $opens = self::opens($request);
        $touched = $books->touched($courier);
        $sum = $books->untouched($courier)[0] ?? ['owed' => 0, 'rows' => 0];
        $some = [...array_values($touched), ...array_values($books->firstUntouched($courier, self::MOST))];
        usort($some, fn (Known $a, Known $b) => [$a->endedAt?->getTimestamp(), $a->id] <=> [$b->endedAt?->getTimestamp(), $b->id]);

        return [
            'owed' => $sum['owed'] + array_sum(array_map(fn (Known $one) => $one->owed(), $touched)), 'more' => max(0, $sum['rows'] + count($touched) - self::MOST),
            'rows' => array_map(fn (Known $one) => [...self::parcel($one, $opens), 'owed' => $one->owed(), 'collect' => $one->collect, 'charge' => self::charge($one), 'paid' => $one->paid, 'refused' => $one->refused, 'days' => $one->reached ? Dues::days($one) : null], array_slice($some, 0, self::MOST)),
        ];
    }

    /**
     * @param  list<Pair>  $pairs
     * @param  list<Known>  $missing
     * @param  array<string, int>  $sums
     * @return array<string, mixed>
     */
    private static function rows(array $pairs, array $missing, array $sums, Payout $payout, Request $request): array
    {
        $opens = self::opens($request);
        $wrong = array_values(array_filter($pairs, fn (Pair $pair) => $pair->faults !== []));
        $right = array_values(array_filter($pairs, fn (Pair $pair) => $pair->faults === []));
        $row = fn (Pair $pair) => [
            'place' => $pair->row->place, 'code' => $pair->row->code ?: null, 'about' => $pair->row->about ?: null,
            'collected' => $pair->row->collected, 'charge' => $pair->row->charge + $pair->row->fee, 'paid' => $pair->row->paid, 'faults' => $pair->faults, 'short' => $pair->short, 'due' => $pair->due ?? $pair->parcel?->due(),
            'parcel' => $pair->parcel === null ? null : [...self::parcel($pair->parcel, $opens), 'collect' => $pair->parcel->collect],
        ];

        return [
            'sums' => $sums,
            'wrong' => array_map($row, array_slice($wrong, 0, self::MOST)), 'wrong_count' => count($wrong),
            'right' => array_map($row, array_slice($right, 0, self::MOST)), 'right_count' => count($right),
            'missing' => array_map(fn (Known $one) => [...self::parcel($one, $opens), 'collect' => $one->collect, 'charge' => self::charge($one), 'owed' => $one->owed(), 'days' => Dues::days($one)], array_slice($missing, 0, self::MOST)),
            'missing_count' => count($missing),
            'claim' => self::claim($wrong, $missing, $payout),
        ];
    }

    private static function charge(Known $one): ?int
    {
        return $one->agreed === null && $one->lines === 0 ? null : $one->due();
    }

    /** @return array{id: int, order: int|null, number: int, name: string, code: string|null} */
    private static function parcel(Known $one, bool $opens): array
    {
        return ['id' => $one->id, 'order' => $opens ? $one->orderId : null, 'number' => $one->number, 'name' => $one->name, 'code' => $one->code];
    }

    /**
     * A message for the courier. It is only written here; the seller sends it.
     *
     * @param  list<Pair>  $wrong
     * @param  list<Known>  $missing
     * @return array{amount: int, text: string}|null
     */
    private static function claim(array $wrong, array $missing, Payout $payout): ?array
    {
        $lines = [];
        $amount = 0;
        foreach ($missing as $one) {
            $amount += $one->owed();
            $lines[] = __('payouts.claim.missing', ['code' => $one->code ?? $one->ref, 'number' => $one->number, 'amount' => Money::show($one->owed())]);
        }
        foreach ($wrong as $pair) {
            if ($pair->parcel !== null && $pair->short > 0) {
                $amount += $pair->short;
                $lines[] = __('payouts.claim.short', ['code' => $pair->parcel->code ?? $pair->parcel->ref, 'number' => $pair->parcel->number, 'due' => Money::show($pair->row->paid + $pair->short), 'paid' => Money::show($pair->row->paid), 'amount' => Money::show($pair->short)]);
            }
        }
        if ($amount <= 0) {
            return null;
        }
        $rest = count($lines) - self::MOST_CLAIMED;

        return ['amount' => $amount, 'text' => implode("\n", [
            __('payouts.claim.head', ['courier' => $payout->label(), 'reference' => $payout->reference, 'day' => Day::start($payout->day)?->setTimezone('Asia/Dhaka')->translatedFormat('j F Y')]), ...array_slice($lines, 0, self::MOST_CLAIMED),
            ...($rest > 0 ? [__('payouts.claim.more', ['count' => $rest])] : []), __('payouts.claim.sum', ['amount' => Money::show($amount)]),
        ])];
    }

    private static function opens(Request $request): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->may(Permission::Orders);
    }
}

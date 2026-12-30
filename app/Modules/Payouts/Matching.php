<?php

namespace App\Modules\Payouts;

use App\Support\Phone;

/**
 * Puts the lines of a payout beside our own parcels and names what is not right. A pair is
 * made only on a full equal name. A wrong pair would hide a payment that never came.
 */
final class Matching
{
    public function __construct(private readonly Books $books) {}

    /**
     * @param  list<Row>  $rows
     * @param  string  $day  of the payment. What was delivered later cannot be in it
     * @return array{pairs: list<Pair>, missing: list<Known>}
     */
    public function of(string $courier, array $rows, string $day): array
    {
        $known = $this->books->named($courier, $this->names($rows), array_values(array_filter(array_map(fn (Row $row) => self::number($row->about), $rows))));
        $byName = $byNumber = [];
        foreach ($known as $one) {
            foreach (array_unique(array_filter([self::plain((string) $one->code), self::plain((string) $one->outsideId), self::plain($one->ref)])) as $name) {
                $byName[$name][$one->id] = $one;
            }
            $byNumber[$one->number][$one->id] = $one;
        }

        $pairs = $of = [];
        foreach ($rows as $row) {
            [$parcel, $why] = $this->find($row, $byName, $byNumber);
            // Only what was taken before can be given back. Without that, the minus is a charge.
            $row = $row->other !== null && ($parcel === null || $parcel->took() <= 0) ? $row->other : $row;
            $faults = array_values(array_filter([$why, $row->unread ? 'unread' : null, ! $row->unread && $row->paid !== $row->collected - $row->charge - $row->fee ? 'sum' : null]));
            $pairs[] = $pair = new Pair($row, $parcel, $faults);
            if ($parcel !== null) {
                $of[$parcel->id][] = $pair;
            }
        }
        // One parcel can have a line for the money and another for the charge.
        foreach ($of as $some) {
            $this->judge($some);
        }

        $missing = array_filter($this->books->open($courier), fn (Known $one) => $one->reached && $one->lines === 0 && ! isset($of[$one->id])
            && $one->owed() > 0 && $one->deliveredAt?->clone()->setTimezone('Asia/Dhaka')->toDateString() <= $day);

        return ['pairs' => $pairs, 'missing' => array_values($missing)];
    }

    /** @param non-empty-list<Pair> $pairs all lines of one parcel */
    private function judge(array $pairs): void
    {
        $parcel = $pairs[0]->parcel;
        // Nothing can be said about money that could not be read.
        if ($parcel === null || array_filter($pairs, fn (Pair $pair) => $pair->row->unread) !== []) {
            return;
        }
        $rows = array_map(fn (Pair $pair) => $pair->row, $pairs);
        $now = $parcel->with($rows);
        $collected = $now->collected - $parcel->collected;
        $times = count(array_filter($rows, fn (Row $row) => $row->collected > 0));
        // A rest that comes later is no second payment.
        $twice = ($times > 1 || $times > 0 && $parcel->collected > 0) && $now->collected > $parcel->collect;

        $faults = array_keys(array_filter([
            'twice' => $twice,
            'came_back' => $collected > 0 && $parcel->refused,
            'on_the_way' => $collected > 0 && ! $parcel->reached && ! $parcel->refused,
            'less' => $parcel->reached && $now->collected < $parcel->collect,
            'more' => ! $twice && $parcel->reached && $now->collected > $parcel->collect,
            // Nobody gives back more than was taken.
            'charge' => $now->took() > $now->due() || $now->took() < 0,
        ]));
        $pairs[0]->faults = [...$pairs[0]->faults, ...$faults];
        $pairs[0]->due = max(0, $now->due());
        $pairs[0]->short = $now->owed();
    }

    /**
     * @param  array<string, array<int, Known>>  $byName
     * @param  array<int, array<int, Known>>  $byNumber
     * @return array{Known|null, 'many'|'unknown'|null}
     */
    private function find(Row $row, array $byName, array $byNumber): array
    {
        $code = self::plain($row->code);
        $found = $code === '' ? [] : $byName[$code] ?? [];
        if ($found === []) {
            // Our order number is enough only when it does not go against the code of the parcel. A parcel
            // can carry a name that is also the number of another order: then a person has to say.
            $found = ($byName[self::plain($row->about)] ?? [])
                + array_filter($byNumber[self::number($row->about) ?? 0] ?? [], fn (Known $one) => $code === '' || $one->code === null && $one->outsideId === null);
        }
        // One that was taken off steps back for the parcel that went instead.
        $found = array_filter($found, fn (Known $one) => ! $one->off) ?: $found;

        return match (count($found)) {
            0 => [null, 'unknown'],
            1 => [array_values($found)[0], null],
            default => [null, 'many'],
        };
    }

    /**
     * @param  list<Row>  $rows
     * @return list<string>
     */
    private function names(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            array_push($names, self::plain($row->code), self::plain($row->about));
        }

        return array_values(array_unique(array_filter($names, fn (string $name) => $name !== '')));
    }

    private static function plain(string $name): string
    {
        return mb_strtoupper(trim(Phone::latinDigits($name), " \t#'"));
    }

    private static function number(string $about): ?int
    {
        $plain = self::plain($about);

        return preg_match('/^\d{1,9}$/D', $plain) === 1 ? (int) $plain : null;
    }
}

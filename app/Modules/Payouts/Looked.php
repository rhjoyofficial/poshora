<?php

namespace App\Modules\Payouts;

final readonly class Looked
{
    /**
     * @param  list<Pair>  $pairs
     * @param  list<Known>  $missing  reached the buyer and stand in no payment
     * @param  int|null  $said  what the file itself gives as its sum
     */
    public function __construct(public Reading $reading, public bool $enough, public array $pairs, public array $missing, public ?int $said) {}

    public function has(string $fault): bool
    {
        foreach ($this->pairs as $pair) {
            if (in_array($fault, $pair->faults, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{collected: int, charge: int, paid: int} */
    public function sums(): array
    {
        $sums = ['collected' => 0, 'charge' => 0, 'paid' => 0];
        foreach ($this->pairs as $pair) {
            $sums['collected'] += $pair->row->collected;
            $sums['charge'] += $pair->row->charge + $pair->row->fee;
            $sums['paid'] += $pair->row->paid;
        }

        return $sums;
    }

    /** Another sign means that something else stands on the page now: another column, an order that moved, a payment that was closed. */
    public function sign(): string
    {
        return substr(hash('sha256', serialize(array_map(fn (Pair $pair) => [$pair->row, $pair->parcel?->id, $pair->faults], $this->pairs))), 0, 20);
    }
}

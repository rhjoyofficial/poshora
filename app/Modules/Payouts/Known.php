<?php

namespace App\Modules\Payouts;

use Illuminate\Support\Carbon;
use stdClass;

/** One parcel in our own books, with what the courier has paid for it so far. */
final readonly class Known
{
    /**
     * @param  int  $collect  what the rider was to take at the door
     * @param  bool  $reached  the buyer has got it, also when it came back afterwards
     * @param  bool  $refused  it came back and never reached the buyer
     * @param  int|null  $agreed  what the courier was going to take; null when nobody has said
     * @param  int  $lines  how often it stands in closed payouts
     */
    public function __construct(
        public int $id, public ?string $code, public ?string $outsideId, public string $ref, public string $courier,
        public int $orderId, public int $number, public string $name, public ?Carbon $deliveredAt,
        public int $collect, public bool $reached, public bool $refused, public ?int $agreed,
        public int $lines, public int $collected, public int $took, public int $paid, public int $letGo,
    ) {}

    public static function of(stdClass $row): self
    {
        return new self(
            (int) $row->id, $row->code, $row->outside_id, (string) $row->ref, (string) $row->courier,
            (int) $row->order_id, (int) $row->number, (string) $row->name, $row->delivered_at === null ? null : Carbon::parse($row->delivered_at),
            (int) $row->collect, (bool) $row->reached, (bool) $row->refused, $row->agreed === null ? null : (int) $row->agreed,
            (int) $row->lines, (int) $row->collected, (int) $row->took, (int) $row->paid, (int) $row->let_go,
        );
    }

    /** What should come for it in all. A parcel on its way brings nothing yet. When nobody has said the charge, the payout's own word is taken. */
    public function expected(int $tookNow = 0): int
    {
        $charge = $this->agreed ?? $this->took + $tookNow;

        return match (true) {
            $this->reached => $this->collect - $charge,
            $this->refused => -$charge,
            default => 0,
        };
    }

    /** What the courier still has to give for it. Under zero: it gave too much, or will take it off next time. */
    public function owed(): int
    {
        return $this->expected() - $this->paid - $this->letGo;
    }
}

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
     * @param  bool  $whole  a person of the shop said it, so the fee for the cash is in it. The courier's own word at booking is without
     * @param  int  $lines  how often it stands in closed payouts
     */
    public function __construct(
        public int $id, public ?string $code, public ?string $outsideId, public string $ref, public string $courier,
        public int $orderId, public int $number, public string $name, public ?Carbon $deliveredAt,
        public int $collect, public bool $reached, public bool $refused, public ?int $agreed, public bool $whole,
        public int $lines, public int $collected, public int $charge, public int $fee, public int $paid, public int $letGo,
    ) {}

    public static function of(stdClass $row): self
    {
        return new self(
            (int) $row->id, $row->code, $row->outside_id, (string) $row->ref, (string) $row->courier,
            (int) $row->order_id, (int) $row->number, (string) $row->name, $row->delivered_at === null ? null : Carbon::parse($row->delivered_at),
            (int) $row->collect, (bool) $row->reached, (bool) $row->refused, $row->agreed === null ? null : (int) $row->agreed, (bool) $row->whole,
            (int) $row->lines, (int) $row->collected, (int) $row->charge, (int) $row->fee, (int) $row->paid, (int) $row->let_go,
        );
    }

    /** What the courier has taken for it, with the lines of a payment that does not count yet. */
    public function took(int $charge = 0, int $fee = 0): int
    {
        return $this->charge + $charge + $this->fee + $fee;
    }

    /**
     * What the courier may take for it in all. Its own word in the payment is taken when nobody has
     * said anything, when it takes less, and when only the usual fee for the cash came on top.
     */
    public function due(int $charge = 0, int $fee = 0, int $collected = 0): int
    {
        $took = $this->took($charge, $fee);
        if ($this->agreed === null || $took === 0) {
            return $this->agreed ?? $took;
        }
        $usual = min($this->fee + $fee, 100 * (int) ceil(max(0, $this->collected + $collected) * config()->integer('poshora.payouts.cash_fee') / 10_000));
        if ($took <= $this->agreed || $this->charge + $charge <= $this->agreed && $this->fee + $fee === $usual) {
            return $took;
        }

        return $this->agreed + ($this->whole ? 0 : $usual);
    }

    /** What should come for it in all. A parcel on its way brings nothing yet. */
    public function expected(int $chargeNow = 0, int $feeNow = 0, int $collectedNow = 0): int
    {
        $charge = $this->due($chargeNow, $feeNow, $collectedNow);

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

<?php

namespace App\Modules\Payouts;

use Illuminate\Support\Carbon;
use stdClass;

/** One parcel in our own books, with what the courier has paid for it so far. */
final readonly class Known
{
    /**
     * @param  bool  $off  it was taken off the order, and another parcel may have gone instead
     * @param  int  $collect  what the rider was to take at the door
     * @param  Carbon|null  $endedAt  when it reached the buyer, or else came back
     * @param  bool  $reached  the buyer has got it, also when it came back afterwards
     * @param  bool  $refused  it came back, or was taken off, and never reached the buyer
     * @param  int|null  $agreed  what the courier was going to take; null when nobody has said
     * @param  bool  $whole  a person of the shop said it, so the fee for the cash is in it. The courier's own word at booking is without
     * @param  int  $lines  how often it stands in closed payouts
     * @param  bool  $charged  one of those lines named a charge for the way. The fee for the cash alone is none
     */
    public function __construct(
        public int $id, public ?string $code, public ?string $outsideId, public string $ref, public string $courier, public bool $off,
        public int $orderId, public int $number, public string $name, public ?Carbon $deliveredAt, public ?Carbon $endedAt,
        public int $collect, public bool $reached, public bool $refused, public ?int $agreed, public bool $whole,
        public int $lines, public bool $charged, public int $collected, public int $charge, public int $fee, public int $paid, public int $letGo,
    ) {}

    public static function of(stdClass $row): self
    {
        return new self(
            (int) $row->id, $row->code, $row->outside_id, (string) $row->ref, (string) $row->courier, $row->parcel_state === 'cancelled',
            (int) $row->order_id, (int) $row->number, (string) $row->name, $row->delivered_at === null ? null : Carbon::parse($row->delivered_at),
            $row->delivered_at === null && $row->ended_at === null ? null : Carbon::parse($row->delivered_at ?? $row->ended_at),
            (int) $row->collect, (bool) $row->reached, (bool) $row->refused, $row->agreed === null ? null : (int) $row->agreed, (bool) $row->whole,
            (int) $row->lines, (bool) $row->charged, (int) $row->collected, (int) $row->charge, (int) $row->fee, (int) $row->paid, (int) $row->let_go,
        );
    }

    /**
     * The same parcel, as if these lines were counted already.
     *
     * @param  list<Row>  $rows
     */
    public function with(array $rows): self
    {
        $sum = fn (string $of): int => array_sum(array_map(fn (Row $row): int => (int) $row->$of, $rows));

        return new self(
            $this->id, $this->code, $this->outsideId, $this->ref, $this->courier, $this->off, $this->orderId, $this->number, $this->name, $this->deliveredAt, $this->endedAt,
            $this->collect, $this->reached, $this->refused, $this->agreed, $this->whole,
            $this->lines + count($rows), $this->charged || array_filter($rows, fn (Row $row) => $row->charge !== 0) !== [],
            $this->collected + $sum('collected'), $this->charge + $sum('charge'), $this->fee + $sum('fee'), $this->paid + $sum('paid'), $this->letGo,
        );
    }

    /** What the courier has named as its charge. What it gave back again is off. */
    public function took(): int
    {
        return $this->charge + $this->fee;
    }

    /**
     * What the courier may take for it in all. Its own word in the payment is taken when nobody has
     * said anything, when it takes less, and when only the usual fee for the cash came on top. A
     * payment that names no charge for the way leaves the agreed one open, for it can come later.
     */
    public function due(): int
    {
        if ($this->agreed === null) {
            return $this->took();
        }
        $usual = max(0, min($this->fee, self::usual($this->collected)));
        if ($this->charged && $this->charge <= $this->agreed && $this->fee === $usual) {
            return $this->took();
        }

        $most = $this->agreed + ($this->whole ? 0 : $usual);

        return $this->charged ? min($this->took(), $most) : $most;
    }

    /** What couriers keep of the cash they carry, up to a whole taka. */
    private static function usual(int $collected): int
    {
        return 100 * (int) ceil(max(0, $collected) * config()->integer('poshora.payouts.cash_fee') / 10_000);
    }

    /** What the courier still has to give for it. Under zero: it gave too much, or will take it off next time. */
    public function owed(): int
    {
        return $this->rest() - $this->gone();
    }

    /** What the courier has cost for it. What it still has to give is no cost, but a charge above the agreed one is gone until it comes back. */
    public function cost(): int
    {
        $above = max(0, $this->took() - $this->due());

        return max(0, $this->due() + $this->gone() + min($above, max(0, $this->owed())));
    }

    /** What should have come, less what came. A parcel on its way brings nothing yet. */
    private function rest(): int
    {
        return match (true) {
            $this->reached => $this->collect - $this->due(),
            $this->refused => -$this->due(),
            default => 0,
        } - $this->paid;
    }

    /** What was let go counts only for what is still missing. It may come after all. */
    private function gone(): int
    {
        return min($this->letGo, max(0, $this->rest()));
    }
}

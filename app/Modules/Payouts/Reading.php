<?php

namespace App\Modules\Payouts;

use App\Support\Phone;

/**
 * Turns the lines of a file into rows. No courier says in public what its headings are, so
 * the usual words are known here and a person tells the rest.
 */
final class Reading
{
    /** Our word => what the heading may be, in small letters without signs. */
    private const NAMES = [
        'code' => ['consignment id', 'consignment', 'consignment no', 'consignment number', 'cid', 'tracking id', 'tracking code', 'tracking number', 'tracking no', 'tracking', 'parcel id', 'parcel no', 'কনসাইনমেন্ট', 'কনসাইনমেন্ট আইডি', 'ট্র্যাকিং আইডি', 'ট্র্যাকিং কোড', 'পার্সেল আইডি', 'কোড'],
        'about' => ['merchant order id', 'merchant invoice id', 'merchant invoice', 'invoice', 'invoice id', 'invoice no', 'invoice number', 'order id', 'order no', 'order number', 'order', 'reference', 'reference id', 'অর্ডার', 'অর্ডার আইডি', 'অর্ডার নম্বর', 'ইনভয়েস'],
        'collected' => ['collected amount', 'collected', 'collection', 'collection amount', 'cash collection', 'cash collected', 'collected cod', 'cod collected', 'cod amount', 'cod', 'amount collected', 'সংগ্রহ', 'আদায়', 'ক্যাশ কালেকশন'],
        'charge' => ['delivery fee', 'delivery charge', 'shipping charge', 'shipping fee', 'charge', 'charges', 'total charge', 'total fee', 'delivery cost', 'ডেলিভারি চার্জ', 'ডেলিভারি ফি', 'চার্জ'],
        'fee' => ['cod fee', 'cod charge', 'cash handling fee', 'cash handling charge', 'ক্যাশ চার্জ', 'সিওডি চার্জ'],
        'return' => ['return charge', 'return fee', 'return cost', 'রিটার্ন চার্জ', 'ফেরত চার্জ'],
        'paid' => ['payout', 'payout amount', 'paid', 'paid amount', 'paid out', 'payable', 'payable amount', 'merchant payable', 'merchant amount', 'net', 'net amount', 'net payable', 'net payout', 'disbursed', 'disbursed amount', 'final amount', 'পরিশোধ', 'প্রদেয়', 'পেমেন্ট'],
    ];

    /** Lines of help or a letterhead can stand above the headings. */
    private const HEADINGS_WITHIN = 15;

    /** @return list<string> */
    public static function words(): array
    {
        return array_keys(self::NAMES);
    }

    /**
     * @param  list<list<string>>  $sheet
     * @param  list<array{place: int, heading: string}>  $headings
     * @param  array<string, int>  $where  our word => column
     */
    private function __construct(private readonly array $sheet, private readonly int $top, public readonly array $headings, public readonly array $where) {}

    /**
     * @param  list<list<string>>  $sheet
     * @param  array<string, string>  $said  our word => heading, from a person
     */
    public static function of(array $sheet, array $said = []): self
    {
        $best = null;
        foreach (array_slice($sheet, 0, self::HEADINGS_WITHIN, true) as $i => $line) {
            $found = self::find($line, $said);
            $score = count($found) + (self::enough($found) ? 10 : 0);
            // With nothing known, the first line with a few words is taken for the headings.
            $filled = count(array_filter($line, fn (string $cell) => $cell !== ''));
            if ($filled >= 2 && ($best === null || $score > $best[0])) {
                $best = [$score, $i, $line, $found];
            }
        }
        if ($best === null) {
            return new self($sheet, count($sheet), [], []);
        }
        $headings = [];
        foreach ($best[2] as $place => $heading) {
            if ($heading !== '') {
                $headings[] = ['place' => $place, 'heading' => $heading];
            }
        }

        return new self($sheet, $best[1], $headings, $best[3]);
    }

    /** A name for the parcel, and enough money to work out the rest. */
    public function isEnough(): bool
    {
        return self::enough($this->where);
    }

    /** @return array{rows: list<Row>, total: int|null} total: what the file itself says it pays, in its last line */
    public function rows(): array
    {
        $rows = [];
        $total = null;
        $minus = $this->minus();
        $both = isset($this->where['paid'], $this->where['collected']);
        $last = array_key_last(array_filter($this->sheet, fn (array $line) => implode('', $line) !== ''));
        foreach (array_slice($this->sheet, $this->top + 1, null, true) as $i => $line) {
            $text = fn (string $word): string => isset($this->where[$word]) ? ($line[$this->where[$word]] ?? '') : '';
            $money = array_map(fn (string $word) => self::amount($text($word)), ['collected' => 'collected', 'charge' => 'charge', 'fee' => 'fee', 'return' => 'return', 'paid' => 'paid']);
            [$code, $about] = [mb_substr($text('code'), 0, 60), mb_substr($text('about'), 0, 60)];
            $empty = implode('', array_map($text, ['collected', 'charge', 'fee', 'return', 'paid'])) === '';
            // A last line without a word is a sum too, when it is the sum. Else it is money without a name, and that is said.
            $isSum = $code === '' && $about === '' && ($empty || $i === $last && $money['paid'] === array_sum(array_map(fn (Row $row) => $row->paid, $rows)));
            if ($isSum || $this->saysTotal($line, $code.$about !== '')) {
                $total = $money['paid'] !== null && $text('paid') !== '' ? $money['paid'] : $total;

                continue;
            }

            $unread = in_array(null, $money, true);
            $collected = $money['collected'] ?? 0;
            $paid = $money['paid'] ?? 0;
            [$charge, $back, $fee] = [$money['charge'] ?? 0, $money['return'] ?? 0, $money['fee'] ?? 0];
            // Some couriers write what they take with a minus and others without. So a minus can also be
            // money that comes back. What was paid tells which, and without that the other lines do.
            $sign = match (true) {
                $both && $collected - $charge - $back - $fee === $paid => [1, 1, 1],
                $both && $collected + $charge + $back + $fee === $paid => [-1, -1, -1],
                $both && $collected - abs($charge) - abs($back) - abs($fee) === $paid => [$charge <=> 0, $back <=> 0, $fee <=> 0],
                default => $minus,
            };
            $row = fn (array $sign, ?Row $other = null): Row => $this->row($i + 1, $code, $about, $collected, $charge * $sign[0] + $back * $sign[1], $fee * $sign[2], $paid, $unread, $other);
            $rows[] = $row($sign ?? [1, 1, 1], $sign === null && $charge + $back + $fee < 0 ? $row([-1, -1, -1]) : null);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /** The sum that has no column of its own is worked out from the others. */
    private function row(int $place, string $code, string $about, int $collected, int $charge, int $fee, int $paid, bool $unread, ?Row $other): Row
    {
        match (true) {
            ! isset($this->where['paid']) => $paid = $collected - $charge - $fee,
            ! isset($this->where['collected']) => $collected = $paid + $charge + $fee,
            ! isset($this->where['charge']) && ! isset($this->where['return']) => $charge = $collected - $fee - $paid,
            default => null,
        };

        return new Row($place, $code, $about, $collected, $charge, $fee, $paid, $unread, $other);
    }

    /** "1,850.00", "৳ ১৮৫০", "(130)", "-130" or "BDT 21.3325". An empty place is nothing, and null is not understood. */
    public static function amount(string $text): ?int
    {
        $text = trim((string) preg_replace('/^(?:bdt|tk\.?|৳)|(?:bdt|tk\.?|৳|\/-)$/iu', '', trim(Phone::latinDigits($text))));
        if ($text === '' || $text === '-') {
            return 0;
        }
        if (preg_match('/^(?<minus>[-\x{2212}]?)\s*(?<open>\(?)\s*(?:bdt|tk\.?|৳)?\s*(?<whole>\d{1,3}(?:,\d{2,3})*,\d{3}|\d{1,9})(?:\.(?<rest>\d{1,6}))?\s*\)?$/iu', $text, $part) !== 1) {
            return null;
        }
        // Rounded to a poisha: a fee of one percent can have more places.
        $amount = (int) str_replace(',', '', $part['whole']) * 100 + (int) round((float) ('0.'.($part['rest'] ?? '0')) * 100);

        return $amount > 100_000_000_000 ? null : ($part['minus'] !== '' || $part['open'] !== '' ? -$amount : $amount);
    }

    /**
     * @param  list<string>  $line
     * @param  array<string, string>  $said
     * @return array<string, int>
     */
    private static function find(array $line, array $said): array
    {
        $names = array_map(self::plain(...), $line);
        $where = [];
        foreach (self::NAMES as $word => $known) {
            // What a person has said about this courier comes first, also when they said "not there".
            $tries = array_key_exists($word, $said) ? ($said[$word] === '' ? [] : [self::plain($said[$word])]) : $known;
            foreach ($tries as $name) {
                $at = array_search($name, $names, true);
                if ($at !== false && ! in_array($at, $where, true)) {
                    $where[$word] = (int) $at;

                    break;
                }
            }
        }

        return $where;
    }

    /** @param array<string, int> $where */
    private static function enough(array $where): bool
    {
        $took = isset($where['charge']) || isset($where['return']);

        return (isset($where['code']) || isset($where['about']))
            && (isset($where['paid']) ? isset($where['collected']) || $took : isset($where['collected']) && $took);
    }

    private static function plain(string $heading): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower(str_ireplace(['(bdt)', '(tk)', '(৳)', '(tk.)'], '', $heading))));
    }

    /**
     * How this courier writes a charge, a charge for a return and a fee: 1 as it is, -1 with a minus. A
     * parcel that brought money has a charge and gets nothing back, so those lines tell.
     *
     * @return array{int, int, int}|null null when no parcel brought money
     */
    private function minus(): ?array
    {
        $brings = isset($this->where['collected']) ? 'collected' : 'paid';
        $seen = ['charge' => 0, 'return' => 0, 'fee' => 0];
        $brought = false;
        foreach (array_slice($this->sheet, $this->top + 1) as $line) {
            $money = fn (string $word): int => isset($this->where[$word]) ? self::amount($line[$this->where[$word]] ?? '') ?? 0 : 0;
            if ($money($brings) > 0) {
                $brought = true;
                foreach (array_keys($seen) as $word) {
                    $seen[$word] += $money($word) <=> 0;
                }
            }
        }
        if (! $brought) {
            return null;
        }
        $all = array_sum($seen);
        $sign = fn (string $word): int => ($seen[$word] ?: $all) < 0 ? -1 : 1;

        return [$sign('charge'), $sign('return'), $sign('fee')];
    }

    /**
     * @param  list<string>  $line
     * @param  bool  $named  it names a parcel. Then only the bare word is a sum, for a buyer can be called Total Care.
     *                       Where the word stands in the place of the parcel's own name, it is a sum
     */
    private function saysTotal(array $line, bool $named): bool
    {
        foreach ($line as $place => $cell) {
            if ($cell !== '') {
                $named = $named && ! in_array($place, [$this->where['code'] ?? null, $this->where['about'] ?? null], true);

                return preg_match($named ? '/^(?:(?:grand|sub)\s*-?\s*)?total[\s:.]*$|^(?:সর্ব)?মোট[\s:।]*$/iu' : '/^(?:(?:grand|sub)\s*-?\s*)?total\b|^(?:সর্ব)?মোট/iu', $cell) === 1;
            }
        }

        return true;
    }
}

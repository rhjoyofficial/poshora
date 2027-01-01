<?php

namespace App\Modules\Woo;

use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Places;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Words;

/** An order as the WooCommerce shop tells it. Their site is a stranger's, so nothing in it is believed to have the right form. */
final class TheirOrder
{
    public const FIELDS = 'id,number,status,currency,date_paid_gmt,date_modified_gmt,total,shipping_total,shipping_tax,customer_note,billing,shipping,line_items,fee_lines';

    /** An order to be sent. Completed too: somebody there was quicker than our question. */
    private const OURS = ['processing', 'on-hold', 'completed'];

    /** Not an order yet, or not any more. */
    public const NOTHING = ['pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft'];

    /** @param array<mixed> $said */
    private function __construct(private readonly array $said, public readonly int $number, public readonly string $there) {}

    /** @param array<mixed> $said */
    public static function read(array $said): ?self
    {
        $number = $said['id'] ?? null;
        $there = $said['status'] ?? null;

        return is_int($number) && $number > 0 && is_string($there) && preg_match('/^[a-z0-9_-]{1,30}$/D', $there) === 1 ? new self($said, $number, $there) : null;
    }

    public function isToSend(): bool
    {
        return in_array($this->there, self::OURS, true);
    }

    public function isNothing(): bool
    {
        return in_array($this->there, self::NOTHING, true);
    }

    public function shown(): string
    {
        return $this->text($this->said['number'] ?? null, 40) ?: (string) $this->number;
    }

    public function isPaid(): bool
    {
        return is_string($this->said['date_paid_gmt'] ?? null) && $this->said['date_paid_gmt'] !== '';
    }

    /** By their clock, in the form YYYY-MM-DDTHH:MM:SS. */
    public function changedAt(): ?string
    {
        $at = $this->said['date_modified_gmt'] ?? null;

        return is_string($at) && preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9]$/D', $at) === 1 ? $at : null;
    }

    /** What the buyer pays in all, or null when it is not in taka. */
    public function total(): ?int
    {
        $total = self::poisha($this->said['total'] ?? null);

        return ($this->said['currency'] ?? null) === 'BDT' && $total !== null && $total >= 0 ? $total : null;
    }

    /** What the buyer pays on top of the goods: the delivery and every fee. What a fee takes off is no part of it. */
    public function delivery(): ?int
    {
        $sums = [self::poisha($this->said['shipping_total'] ?? '0'), self::poisha($this->said['shipping_tax'] ?? '0')];
        foreach ($this->rows('fee_lines') as $fee) {
            $one = self::poisha($fee['total'] ?? null);
            $tax = self::poisha($fee['total_tax'] ?? '0');
            $sums[] = $one === null || $tax === null ? null : max(0, $one + $tax);
        }

        return in_array(null, $sums, true) ? null : array_sum($sums);
    }

    /**
     * @return list<array{product: int, kind: int, name: string, sku: string, pieces: int, sum: int}>|null what was bought, with the sum
     *                                                                                                     before a coupon; null when it cannot be read
     */
    public function lines(): ?array
    {
        $lines = [];
        foreach ($this->rows('line_items') as $line) {
            $pieces = $line['quantity'] ?? null;
            $sum = self::poisha($line['subtotal'] ?? null);
            $tax = self::poisha($line['subtotal_tax'] ?? '0');
            if (! is_int($pieces) || $pieces < 1 || $pieces > Basket::MOST_PIECES || $sum === null || $tax === null || $sum + $tax < 0) {
                return null;
            }
            $lines[] = [
                'product' => max(0, is_int($line['product_id'] ?? null) ? $line['product_id'] : 0), 'kind' => max(0, is_int($line['variation_id'] ?? null) ? $line['variation_id'] : 0),
                'name' => $this->text($line['name'] ?? null, 200), 'sku' => $this->text($line['sku'] ?? null, 100), 'pieces' => $pieces, 'sum' => $sum + $tax,
            ];
        }

        return $lines === [] || count($lines) > Basket::MOST_LINES ? null : $lines;
    }

    /** @return list<array{int, int}> product and kind of everything in it, also when the rest cannot be read */
    public function touches(): array
    {
        return array_map(fn (array $line) => [is_int($line['product_id'] ?? null) ? $line['product_id'] : 0, is_int($line['variation_id'] ?? null) ? $line['variation_id'] : 0], $this->rows('line_items'));
    }

    /** Null when nobody could send a parcel with it. */
    public function buyer(): ?Buyer
    {
        $pays = is_array($this->said['billing'] ?? null) ? $this->said['billing'] : [];
        $gets = is_array($this->said['shipping'] ?? null) ? $this->said['shipping'] : [];
        $to = $this->text($gets['address_1'] ?? null, 200) === '' ? $pays : $gets;
        $phones = array_values(array_unique(array_filter([
            Phone::normalise($this->text($to['phone'] ?? null, 30)), Phone::normalise($this->text($pays['phone'] ?? null, 30)),
        ])));
        $name = $this->nameIn($to) ?: $this->nameIn($pays);
        $address = $this->addressIn($to);
        if ($phones === [] || mb_strlen($name) < 2 || mb_strlen($address) < 5) {
            return null;
        }

        return new Buyer(
            Words::cut($name, 80), $phones[0], $address,
            // The charge is fixed already, so this only helps the courier. The seller can change it.
            Places::area($address) ?? 'outside', $this->text($this->said['customer_note'] ?? null, 300) ?: null, $phones[1] ?? null,
        );
    }

    /** @param array<mixed> $one */
    private function nameIn(array $one): string
    {
        return trim($this->text($one['first_name'] ?? null, 80).' '.$this->text($one['last_name'] ?? null, 80));
    }

    /** @param array<mixed> $one */
    private function addressIn(array $one): string
    {
        $address = '';
        foreach ([$one['address_1'] ?? null, $one['address_2'] ?? null, $one['city'] ?? null, is_string($one['state'] ?? null) ? Districts::name($one['state']) : null] as $part) {
            $part = trim($this->text($part, 200), ' ,');
            // Buyers write the town in the first line too.
            if ($part !== '' && mb_stripos($address, $part) === false) {
                $address .= ($address === '' ? '' : ', ').$part;
            }
        }

        return Words::cut($address, 300);
    }

    /** @return list<array<mixed>> */
    private function rows(string $name): array
    {
        return array_values(array_filter(is_array($this->said[$name] ?? null) ? $this->said[$name] : [], is_array(...)));
    }

    private function text(mixed $value, int $most): string
    {
        return is_string($value) || is_int($value) ? Words::fromHtml((string) $value, $most) : '';
    }

    /** "1250.50" or "-20" in poisha. Anything smaller than a poisha is rounded. */
    private static function poisha(mixed $value): ?int
    {
        $value = is_int($value) || is_float($value) ? (string) $value : $value;
        if (! is_string($value) || preg_match('/^(-?)([0-9]{1,9})(?:\.([0-9]{1,10}))?$/D', $value, $found) !== 1) {
            return null;
        }
        $rest = str_pad(substr($found[3] ?? '', 0, 3), 3, '0');
        $sum = (int) $found[2] * 100 + intdiv((int) $rest + 5, 10);

        return $sum > Money::MOST ? null : ($found[1] === '-' ? -$sum : $sum);
    }
}

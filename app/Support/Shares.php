<?php

namespace App\Support;

/** Splits money over parts so that the parts always add up to the whole. */
final class Shares
{
    /**
     * By weight, in whole poisha. What a division leaves over goes to the largest part.
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $weights  none under zero
     * @return array<K, int>
     */
    public static function of(int $whole, array $weights): array
    {
        if ($weights === []) {
            return [];
        }
        // Nothing to go by: everybody the same.
        $sum = array_sum($weights);
        if ($sum === 0) {
            $weights = array_map(fn () => 1, $weights);
            $sum = count($weights);
        }

        // The product of two amounts can pass what an integer holds.
        $parts = array_map(fn (int $weight) => (int) bcdiv(bcmul((string) $whole, (string) $weight), (string) $sum, 0), $weights);
        $left = $whole - array_sum($parts);
        $most = max($weights);
        foreach ($parts as $key => $part) {
            if ($weights[$key] === $most) {
                $parts[$key] = $part + $left;
                break;
            }
        }

        return $parts;
    }
}

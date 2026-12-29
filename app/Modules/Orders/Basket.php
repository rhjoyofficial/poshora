<?php

namespace App\Modules\Orders;

/**
 * What a buyer wants: variant ids and pieces, nothing else. It lives in the
 * buyer's browser, so every reader treats it as something typed by a stranger.
 */
final class Basket
{
    public const MOST_LINES = 20;

    public const MOST_PIECES = 1000;

    /** @param array<int, int> $lines variant id => pieces */
    private function __construct(public readonly array $lines) {}

    /** @param array<int|string, mixed> $lines */
    public static function of(array $lines): self
    {
        $clean = [];

        foreach ($lines as $id => $pieces) {
            $pieces = is_int($pieces) || (is_string($pieces) && preg_match('/^\d{1,6}$/D', $pieces) === 1) ? (int) $pieces : 0;

            if (preg_match('/^[1-9]\d{0,17}$/D', (string) $id) === 1 && $pieces >= 1 && count($clean) < self::MOST_LINES) {
                $clean[(int) $id] = min($pieces, self::MOST_PIECES);
            }
        }

        return new self($clean);
    }

    /** Reads "12.2-15.1": two of variant 12 and one of variant 15. */
    public static function read(mixed $text): self
    {
        $lines = [];

        foreach (is_string($text) ? array_slice(explode('-', $text), 0, self::MOST_LINES) : [] as $part) {
            [$id, $pieces] = array_pad(explode('.', $part, 2), 2, '');
            $lines[$id] = $pieces;
        }

        return self::of($lines);
    }

    public function write(): string
    {
        return implode('-', array_map(fn (int $id, int $pieces) => "$id.$pieces", array_keys($this->lines), $this->lines));
    }

    public function add(int $variantId, int $pieces): self
    {
        return $this->set($variantId, ($this->lines[$variantId] ?? 0) + $pieces);
    }

    public function set(int $variantId, int $pieces): self
    {
        $lines = $this->lines;
        $lines[$variantId] = $pieces;

        return self::of($lines);
    }

    public function pieces(): int
    {
        return array_sum($this->lines);
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }
}

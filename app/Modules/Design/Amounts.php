<?php

namespace App\Modules\Design;

use App\Support\Money;
use App\Support\Phone;

/**
 * The numbers a seller typed. A price from the chat is only taken when it is one of these,
 * so neither a wrong guess nor words in the name of a product can bring in another one.
 */
final readonly class Amounts
{
    /** @var list<int> in hundredths, as money is kept */
    private array $said;

    public function __construct(string $said)
    {
        preg_match_all('/(?<![\d.])(\d[\d,]*(?:\.\d{1,2})?)(?![\d])\s*(হাজার|শত|শ(?![\p{L}\p{M}])|লাখ|লক্ষ|hajar|hazar|thousand|k(?![a-z])|sho(?![a-z])|hundred|lakh|lac)?/iu', Phone::latinDigits($said), $found, PREG_SET_ORDER);
        $all = [];
        foreach ($found as $one) {
            $amount = Money::read(rtrim($one[1], ','));
            $times = match (mb_strtolower($one[2] ?? '')) {
                '' => 1,
                'শত', 'শ', 'sho', 'hundred' => 100,
                'লাখ', 'লক্ষ', 'lakh', 'lac' => 100_000,
                default => 1000,
            };
            if ($amount !== null && $amount * $times <= Money::MOST) {
                $all[] = $amount * $times;
            }
        }
        $this->said = $all;
    }

    /** The amount in hundredths, if the seller really typed it. */
    public function take(mixed $amount): int
    {
        $read = is_string($amount) || is_int($amount) ? Money::read($amount) : null;

        return $read !== null && in_array($read, $this->said, true) ? $read : throw new DesignRefused('number');
    }
}

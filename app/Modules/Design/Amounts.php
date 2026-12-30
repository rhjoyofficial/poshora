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
        // A phone number is no price, also when it is written in parts.
        $said = (string) preg_replace('/(?<!\d)(?:\+?88)?0\d[\d -]{7,}/u', ' ', Phone::latinDigits($said));
        // "1 thousand 500" is one number.
        preg_match_all('/(?<![\d.])(\d[\d,]*(?:\.\d{1,2})?)(?![\d])\s*(হাজার|শত|শো(?![\p{L}\p{M}])|শ(?![\p{L}\p{M}])|লাখ|লক্ষ|hajar|hazar|thousand|k(?![a-z])|sho(?![a-z])|hundred|lakh|lac)?/iu', $said, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $all = [];
        $last = $end = 0;
        foreach ($found as $at) {
            $one = array_column($at, 0);
            $amount = Money::read(rtrim($one[1], ','));
            $times = match (mb_strtolower($one[2] ?? '')) {
                '' => 1,
                'শত', 'শো', 'শ', 'sho', 'hundred' => 100,
                'লাখ', 'লক্ষ', 'lakh', 'lac' => 100_000,
                default => 1000,
            };
            if ($amount !== null && $amount * $times <= Money::MOST) {
                $all[] = $amount * $times;
                // Joined only when nothing but a space stands between them, and the second one fits under the first.
                if ($last > 0 && trim(substr($said, $end, $at[0][1] - $end)) === '' && $amount * $times < $last) {
                    $all[] = $last + $amount * $times;
                }
            }
            $last = $times > 1 && $amount !== null ? $amount * $times : 0;
            $end = $at[0][1] + strlen($at[0][0]);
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

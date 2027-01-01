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
    private const SIZE = '/^\s*(?:ml|l|lit(?:re|er)s?|kg|g|gm|grams?|cm|mm|m|inch(?:es)?|ft|gb|mb|mah|w|watts?|%|মিলি|এমএল|লিটার|কেজি|গ্রাম|ইঞ্চি|সেমি|ফুট|জিবি)(?![\p{L}\p{M}])/iu';

    /** @var list<int> in hundredths, as money is kept */
    private array $said;

    /** @var list<int> the same, without numbers that say how large or heavy something is */
    private array $plain;

    public function __construct(string $said)
    {
        // A phone number is no price, also when it is written in parts.
        $said = (string) preg_replace('/(?<![\d.])(?:\+?88[ -]?)?\(?0[ -]?1[3-9](?:[ ()-]{0,2}\d){8}(?!\d)|(?<![\d.])0\d{1,3}-?\d{6,8}(?!\d)/u', ' | ', Phone::latinDigits($said));
        // "1 thousand 500" is one number, and so is "1 lakh 20 thousand 500". "1 thousand 5 pieces" is not.
        preg_match_all('/(?<![\d.])(\d[\d,]*(?:\.\d{1,2})?)(?![\d])\s*(হাজার|শত|শো(?![\p{L}\p{M}])|শ(?![\p{L}\p{M}])|লাখ|লক্ষ|hajar|hazar|thousand|k(?![a-z])|sho(?![a-z])|hundred|lakh|lac)?/iu', $said, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $all = $plain = [];
        $sum = $unit = $end = 0;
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
                preg_match(self::SIZE, substr($said, $at[0][1] + strlen($at[0][0]))) === 1 || $plain[] = $amount * $times;
            }
            $start = $at[0][1];
            $next = $start + strlen($at[0][0]);
            // Joined only when nothing but a space stands between them, and the next one fits under the word before it.
            $joins = $amount !== null && $sum > 0 && $amount * $times < $unit && trim(substr($said, $end, $start - $end)) === ''
                && preg_match('/^\s*(?:টা|টি|ta|ti|pcs|pieces?)(?![\p{L}\p{M}])/iu', substr($said, $next)) !== 1;
            $sum = ($joins ? $sum : 0) + ($amount ?? 0) * $times;
            if ($joins && $sum <= Money::MOST) {
                $all[] = $plain[] = $sum;
            }
            // Behind a number without such a word nothing more can hang.
            $unit = $times > 1 ? $times * 100 : 0;
            $end = $next;
        }
        $this->said = $all;
        $this->plain = $plain;
    }

    /** Whether it may only be a part of what the product is called, like the 500 of "Oil 500 ml". */
    public function isOfProduct(int $amount, string $name): bool
    {
        return ! in_array($amount, $this->plain, true)
            || (count(array_keys($this->said, $amount, true)) < 2 && in_array($amount, (new self($name))->said, true));
    }

    /** The amount in hundredths, if the seller really typed it. */
    public function take(mixed $amount): int
    {
        $read = is_string($amount) || is_int($amount) ? Money::read($amount) : null;

        return $read !== null && in_array($read, $this->said, true) ? $read : throw new DesignRefused('number');
    }
}

<?php

namespace App\Modules\Payouts;

/** One line of a courier's file, in whole poisha. */
final readonly class Row
{
    /**
     * @param  bool  $unread  an amount in this line is not a number we understand
     * @param  self|null  $other  the same line, if its minus is only this courier's way to write a charge. The file cannot say it
     */
    public function __construct(
        public int $place,
        public string $code,
        public string $about,
        public int $collected,
        public int $charge,
        public int $fee,
        public int $paid,
        public bool $unread = false,
        public ?self $other = null,
    ) {}
}

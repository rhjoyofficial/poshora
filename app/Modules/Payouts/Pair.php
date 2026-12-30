<?php

namespace App\Modules\Payouts;

/** A line of the file and the parcel it belongs to. */
final class Pair
{
    /** The courier's money that is not right, in our own words. */
    public const FAULTS = ['unknown', 'many', 'unread', 'sum', 'twice', 'came_back', 'on_the_way', 'less', 'more', 'charge'];

    /** What still has to come for this parcel after this payment. Said once, at its first line. */
    public int $short = 0;

    /** @param list<string> $faults */
    public function __construct(public readonly Row $row, public readonly ?Known $parcel, public array $faults) {}
}

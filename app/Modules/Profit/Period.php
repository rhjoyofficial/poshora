<?php

namespace App\Modules\Profit;

use App\Support\Day;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/** Whole Dhaka days, the first and the last one included. */
final class Period
{
    public readonly Carbon $from;

    /** The moment after the last day. */
    public readonly Carbon $to;

    public function __construct(public readonly string $first, public readonly string $last)
    {
        $from = Day::start($first);
        $to = Day::end($last);
        if ($from === null || $to === null || $from->greaterThanOrEqualTo($to)) {
            throw new InvalidArgumentException('No such days.');
        }
        [$this->from, $this->to] = [$from, $to];
    }

    /** "2026-12". Null if there is no such month. */
    public static function month(string $typed): ?self
    {
        $start = Day::start($typed.'-01');

        return $start === null ? null : new self($typed.'-01', Day::last($start->copy()->setTimezone('Asia/Dhaka')->addMonth()->utc()));
    }

    public static function thisMonth(): self
    {
        $now = now('Asia/Dhaka');

        return new self($now->format('Y-m-01'), $now->format('Y-m-t'));
    }
}

<?php

namespace App\Modules\Plans;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How much of its plan the open shop has used.
 *
 * With more orders than the plan has, everything goes on for a week. Then no new order can be
 * made, on the shop page or by hand. Orders that are there can always be finished and read.
 */
final class Room
{
    public const WEEK = 7;

    /** Warned in a page from here on, in percent. */
    private const NEAR = 80;

    /** Days before a paid time ends. */
    public const SOON = 5;

    private function __construct(
        public readonly string $plan,
        public readonly ?int $most,
        public readonly int $used,
        public readonly ?string $untilDay,
        public readonly ?Carbon $overAt,
        /** How many shops share this number: all of the owner's that have no paid plan. */
        public readonly int $shops = 1,
    ) {}

    public static function now(): self
    {
        /** @var object{plan: string, most: int|null, used: int, until_day: string|null, over_at: string|null, shops: int} $use */
        $use = DB::selectOne('select u.*, (select count(*) from plan_pool(?)) as shops from plan_use(?) u', [$now = now()->toIso8601String(), $now]);

        return new self($use->plan, $use->most, (int) $use->used, $use->until_day, $use->over_at === null ? null : Carbon::parse($use->over_at), (int) $use->shops);
    }

    /** Whether no new order can be made in the open shop. */
    public static function shut(): bool
    {
        return Ours::ready() && self::now()->state() === 'stopped';
    }

    public function stopsAt(): ?Carbon
    {
        return $this->overAt?->copy()->addDays(self::WEEK);
    }

    /** @return 'fine'|'near'|'ending'|'over'|'stopped' */
    public function state(): string
    {
        $left = $this->untilDay === null ? null : (int) now('Asia/Dhaka')->startOfDay()->diffInDays(Carbon::parse($this->untilDay, 'Asia/Dhaka'));

        return match (true) {
            ! Ours::ready() => 'fine',
            $this->stopsAt()?->lessThanOrEqualTo(now()) === true => 'stopped',
            $this->overAt !== null => 'over',
            $left !== null && $left >= 0 && $left <= self::SOON => 'ending',
            $this->most !== null && $this->used * 100 >= $this->most * self::NEAR => 'near',
            default => 'fine',
        };
    }

    /** @return array{state: string, plan: string, used: int|null, most: int|null, until: string|null, stops: string|null, shops: int}|null what the pages of the seller say, if anything */
    public static function notice(bool $owner): ?array
    {
        if (! Ours::ready()) {
            return null;
        }
        $room = self::now();
        $state = $room->state();
        // That there are other shops is for the owner to know, so the others get no number that fits no order list.
        $tells = $owner || $room->shops === 1;

        return $state === 'fine' ? null : [
            'state' => $state, 'plan' => $room->plan, 'used' => $tells ? $room->used : null, 'most' => $room->most, 'until' => $room->untilDay, 'stops' => $room->stopsAt()?->toIso8601String(),
            'shops' => $owner ? $room->shops : 1,
        ];
    }
}

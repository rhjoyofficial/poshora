<?php

namespace App\Modules\Balance;

use Illuminate\Support\Facades\DB;

/** Money that the shop has with us beforehand, in poisha. Only the database moves it. */
final class Wallet
{
    public static function left(): int
    {
        return (int) DB::scalar('select wallet_left()');
    }

    /** Of what is left, what the shop has paid itself. What we gave goes first. */
    public static function paidLeft(): int
    {
        // Each use with what came back of it. The gifts go down to nothing and up again: what is under that line was paid from own money.
        return (int) DB::scalar(<<<'SQL'
            with moves as (
                select m.id, case m.kind when 'held' then m.amount + coalesce(b.amount, 0) else m.amount end as amount
                  from wallet_moves m left join wallet_moves b on b.shop_id = m.shop_id and b.kind = 'back' and m.kind = 'held' and (b.message_id = m.message_id or b.turn_id = m.turn_id)
                 where m.shop_id = current_shop() and m.kind <> 'paid_in' and not (m.kind = 'back' and num_nonnulls(m.message_id, m.turn_id) = 1)
            ), sums as (select id, sum(amount) over (order by id) as sum from moves)
            select greatest(0, least((select coalesce(sum(m.amount), 0) from wallet_moves m where m.shop_id = current_shop() and m.kind = 'paid_in'), wallet_left() - coalesce((select sum from sums order by id desc limit 1), 0) + least(0, coalesce((select min(sum) from sums), 0))))
            SQL);
    }

    /** What one of it costs today: a part of an SMS, or a wish in the chat. */
    public static function price(string $what): int
    {
        return (int) DB::scalar('select use_price(?)', [$what]);
    }

    /** How many the money is enough for. Null when it costs nothing. */
    public static function enoughFor(string $what): ?int
    {
        $price = self::price($what);

        return $price === 0 ? null : intdiv(self::left(), $price);
    }
}

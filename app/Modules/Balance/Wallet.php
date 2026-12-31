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
        return (int) DB::scalar("select least(wallet_left(), (select coalesce(sum(m.amount), 0) from wallet_moves m where m.shop_id = current_shop() and m.kind = 'paid_in'))");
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

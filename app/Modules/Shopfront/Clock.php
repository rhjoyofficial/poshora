<?php

namespace App\Modules\Shopfront;

use Illuminate\Support\Carbon;

/** "Tuesday, 29 December, 3:40 PM" in the language of the page, on Dhaka time. */
final class Clock
{
    public static function day(Carbon $moment): string
    {
        $there = $moment->copy()->setTimezone('Asia/Dhaka');
        $there->locale(app()->getLocale());

        return $there->translatedFormat('j F Y');
    }

    public static function hour(Carbon $moment): string
    {
        return $moment->copy()->setTimezone('Asia/Dhaka')->format('g:i A');
    }

    public static function show(Carbon $moment): string
    {
        $there = $moment->copy()->setTimezone('Asia/Dhaka');

        $there->locale(app()->getLocale());

        return $there->translatedFormat('l, j F').', '.self::hour($moment);
    }
}

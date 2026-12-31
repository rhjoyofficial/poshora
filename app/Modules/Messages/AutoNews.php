<?php

namespace App\Modules\Messages;

use App\Modules\Messages\Enums\News;
use Illuminate\Support\Facades\DB;

/** Which news goes to buyers by itself. None until the shop says so. */
final class AutoNews
{
    /** @return array<string, bool> */
    public static function all(): array
    {
        $on = DB::table('auto_news')->pluck('news')->flip();
        $all = [];
        foreach (News::cases() as $news) {
            $all[$news->value] = $on->has($news->value);
        }

        return $all;
    }

    public static function turn(int $shopId, News $news, bool $on): void
    {
        $on ? DB::table('auto_news')->insertOrIgnore(['shop_id' => $shopId, 'news' => $news->value]) : DB::table('auto_news')->where('shop_id', $shopId)->where('news', $news->value)->delete();
    }
}

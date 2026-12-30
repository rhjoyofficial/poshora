<?php

namespace App\Modules\Messages;

use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use App\Support\Money;

/** The shop's own words for each piece of news, and how the places in them are filled. */
final class Wording
{
    public const LONGEST = 300;

    /** Anything a phone would turn into a link. */
    private const LINK = '~https?:|www\.|[a-z0-9-]\.[a-z]{2,}~i';

    /** @return array<string, string> news => text */
    public static function all(): array
    {
        $own = MessageText::query()->pluck('text', 'news')->all();
        $texts = [];
        foreach (News::cases() as $news) {
            $texts[$news->value] = (string) ($own[$news->value] ?? self::usual($news));
        }

        return $texts;
    }

    public static function usual(News $news): string
    {
        return __("messages.usual.$news->value", [], 'bn');
    }

    /** What is wrong with a text the owner typed. Null if nothing is. */
    public static function wrong(News $news, string $text): ?string
    {
        preg_match_all('/\{[^{}]*\}?|\}/u', $text, $found);

        return match (true) {
            array_diff($found[0], array_map(fn (string $place) => '{'.$place.'}', $news->places())) !== [] => 'place',
            // Buyers trust these messages. The only link in them is the one to their own order.
            preg_match(self::LINK, $text) === 1 => 'link',
            default => null,
        };
    }

    /**
     * @param  string|null  $phone  the shop's number, if buyers may see it
     * @return array{string, string|null} the text, and the place that could not be filled
     */
    public static function fill(string $text, News $news, Order $order, Shop $shop, int $due, ?string $code, ?string $phone): array
    {
        $values = [
            'shop' => $shop->name,
            'number' => (string) $order->number,
            'name' => self::name($order->name),
            'amount' => Money::show(match ($news) {
                News::Ask => $due,
                News::Delivered => $order->total,
                default => $order->toCollect(),
            }),
            'link' => Hosts::url($shop->address(), "/o/$order->token"),
            'code' => $code,
            'phone' => $phone,
        ];
        $missing = array_find(['code', 'phone'], fn (string $place) => ($values[$place] ?? '') === '' && str_contains($text, '{'.$place.'}'));

        return [strtr($text, array_combine(array_map(fn (string $place) => '{'.$place.'}', array_keys($values)), array_map(strval(...), $values))), $missing];
    }

    /**
     * The name was typed by whoever ordered, maybe with somebody else's phone. It must
     * not become a way to send that person a link or an advertisement.
     */
    private static function name(string $typed): string
    {
        // Behind a dot comes a space: "Md. Rahim" is a name, "shop.xyz" would be a link.
        $name = (string) preg_replace(['/[^\p{L}\p{M}\x{200C}\x{200D} .-]+/u', '/\.(?=[^ ])/u', '/ {2,}/'], [' ', '. ', ' '], $typed);
        $name = trim(mb_substr(trim($name), 0, 30));

        return preg_match('/\p{L}/u', $name) === 1 ? $name : __('messages.buyer', [], 'bn');
    }
}

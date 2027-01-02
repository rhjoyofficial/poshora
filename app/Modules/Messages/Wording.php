<?php

namespace App\Modules\Messages;

use App\Modules\Catalogue\Claims;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use App\Support\Money;
use Normalizer;

/** The shop's own words for each piece of news, and how the places in them are filled. */
final class Wording
{
    public const LONGEST = 300;

    /** Anything a phone would turn into a link. Names of sites can be in any alphabet, and there
     *  are new ones every year. In Bangla letters there are three
     *  (IANA list, December 2026), so "বি.দ্র." and "মো.রহিম" stay what they are. */
    private const LINK = '~https?:|www[.。．｡]|[^\s.]\s?[。．｡]\s?\p{L}|[^\s.]\.(?!\p{Bengali})\p{L}[\p{L}\p{M}-]|\.(?:বাংলা|ভারত|ভাৰত)(?![\p{L}\p{M}])|\.\p{Bengali}+[/:?#]|\d{1,3}(?:\.\d{1,3}){3}~iu';

    /** Signs nobody sees. One before the dot would hide a link from us and not from every phone. */
    private const UNSEEN = '~[\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+~u';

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
            self::links($text) => 'link',
            // An SMS about an order has no room for a proof.
            Claims::in($text) !== [] => 'claim',
            default => null,
        };
    }

    /**
     * @param  string|null  $phone  the shop's number, if buyers may see it
     * @return array{string, string|null} the text, and why it cannot go: no_code, no_phone or link
     */
    public static function fill(string $text, News $news, Order $order, Shop $shop, int $due, ?string $code, ?string $phone): array
    {
        $values = [
            'shop' => self::apart($shop->name),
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
        $empty = array_find(['code', 'phone'], fn (string $place) => ($values[$place] ?? '') === '' && str_contains($text, '{'.$place.'}'));
        $places = array_combine(array_map(fn (string $place) => '{'.$place.'}', array_keys($values)), array_map(strval(...), $values));

        // Harmless parts can make a link together, so the whole is looked at once more without our own.
        $link = self::links(strtr($text, [...$places, '{link}' => ' ']));

        return [strtr($text, $places), $empty !== null ? "no_$empty" : ($link ? 'link' : null)];
    }

    private static function links(string $text): bool
    {
        // Small, wide and other dots become the plain one, as many phones read them.
        $plain = Normalizer::normalize((string) preg_replace(self::UNSEEN, '', $text), Normalizer::FORM_KC);

        return $plain === false || preg_match(self::LINK, $plain) === 1;
    }

    private static function apart(string $name): string
    {
        return (string) preg_replace(['~://~', '/\.(?=[^ ])/u', '/ {2,}/'], [' ', '. ', ' '], $name);
    }

    /**
     * The name was typed by whoever ordered, maybe with somebody else's phone. It must
     * not become a way to send that person a link or an advertisement.
     */
    private static function name(string $typed): string
    {
        // Behind a dot comes a space: "Md. Rahim" is a name, "shop.xyz" would be a link.
        $name = self::apart((string) preg_replace('/[^\p{L}\p{M}\x{200C}\x{200D} .-]+/u', ' ', $typed));
        $name = trim(mb_substr(trim($name), 0, 30));

        return preg_match('/\p{L}/u', $name) === 1 ? $name : __('messages.buyer', [], 'bn');
    }
}

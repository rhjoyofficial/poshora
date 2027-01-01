<?php

namespace App\Modules\Writing;

use App\Support\Phone;

/** Knows a few plain sentences, so the chat can be tried on this computer without an account and without cost. */
final class PracticeDesigner
{
    private const COLOURS = [
        'সবুজ|green|sobuj' => '#1f6b3b', 'লাল|red|lal ' => '#a3271f', 'নীল|blue|nil ' => '#1f4fa3', 'বেগুনি|purple' => '#6a2c7a',
        'কমলা|orange' => '#b4501a', 'কালো|black|kalo' => '#222222', 'গোলাপি|pink' => '#a82d5e', 'হলুদ|yellow' => '#e0c020',
    ];

    /** @param array<string, mixed> $facts */
    public static function answer(array $facts): Written
    {
        $said = is_string($facts['the_seller_says'] ?? null) ? $facts['the_seller_says'] : '';
        if (str_contains($said, 'practice away') || str_contains($said, 'practice busy')) {
            throw new WriterFailed(str_contains($said, 'busy') ? 'busy' : 'away');
        }
        // A list of steps as it is, to try what a writer could come up with.
        if (preg_match('/practice steps (\[.*\])/s', $said, $found) === 1) {
            return new Written(['steps' => json_decode($found[1], true)], 10, 10);
        }

        return new Written(['steps' => self::steps(mb_strtolower($said).' ', $said, $facts)], 400, 90);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array<string, mixed>>
     */
    private static function steps(string $low, string $said, array $facts): array
    {
        $has = fn (string $words): bool => preg_match("/$words/u", $low) === 1;
        $quoted = preg_match('/["“\'‘](.+?)["”\'’]/us', $said, $found) === 1 ? $found[1] : null;
        $steps = [];

        if ($has('রং|রঙ|colour|color|rong')) {
            foreach (self::COLOURS as $words => $colour) {
                $has($words) && $steps[] = ['do' => 'colour', 'colour' => $colour];
            }
        }
        if ($quoted !== null && $has('শিরোনাম|headline|shironam')) {
            $steps[] = ['do' => 'words', 'headline' => $quoted];
        }
        if ($quoted !== null && $has('নোটিশ|notice')) {
            $steps[] = ['do' => 'section_add', 'kind' => 'notice', 'text' => $quoted];
        }
        $without = Phone::latinDigits($quoted === null ? $said : str_replace($quoted, '', $said));
        if ($quoted !== null && $has('নতুন|new|notun|add|যোগ')) {
            if ($has('ক্যাটাগরি|ক্যাটেগরি|category')) {
                return [['do' => 'category_add', 'name' => $quoted]];
            }
            if ($has('পণ্য|প্রোডাক্ট|product|ponno')) {
                $number = fn (string $words): ?string => preg_match("/(?:$words)[^\d]{0,8}(\d(?:[\d,]*\d)?)/iu", $without, $found) === 1 ? $found[1] : null;
                $in = array_find(is_array($facts['categories'] ?? null) ? $facts['categories'] : [], fn (array $one) => str_contains($low, mb_strtolower($one['name'])));

                return [['do' => 'product_add', 'name' => $quoted, 'amount' => $number('দাম|price|dam'), 'offer_amount' => $number('অফার|offer'), 'pieces' => $number('স্টক|stock'), 'category' => $in['id'] ?? null]];
            }
        }
        if ($has('বিজ্ঞাপন|অ্যাড|advert| ad |biggapon')) {
            $one = array_find(is_array($facts['products'] ?? null) ? $facts['products'] : [], fn (array $one) => str_contains($low, mb_strtolower($one['name'])));
            $number = fn (string $after): ?string => preg_match("/(\\d(?:[\\d,]*\\d)?)\\s*(?:$after)/iu", $without, $found) === 1 ? $found[1] : null;

            return [['do' => 'ad', 'products' => $one === null ? [] : [$one['id']], 'amount' => $number('টাকা|taka|tk'), 'days' => $number('দিন|days?|din'), 'text' => $quoted]];
        }
        if (($tool = PracticeTools::for($low, $without, $facts)) !== null) {
            return [['do' => 'section_add', 'kind' => 'tool'] + $tool];
        }
        if (($facts['photo_came_with_it'] ?? false) === true) {
            $steps[] = ['do' => 'photo'];
        }
        foreach (is_array($facts['categories'] ?? null) ? $facts['categories'] : [] as $category) {
            if ($has('সারি|row|দেখা') && str_contains($low, mb_strtolower($category['name']))) {
                $steps[] = ['do' => 'section_add', 'kind' => 'goods', 'title' => $category['name'], 'which' => 'category', 'category' => $category['id'], 'many' => 6];
            }
        }
        if ($has('পাতা|পেজ|page') && $has('আমাদের|about|amader')) {
            $steps[] = ['do' => 'page_add', 'title' => 'আমাদের কথা', 'text' => $quoted ?? 'আমরা যা বিক্রি করি, তা নিজেরা দেখে তারপর পাঠাই।'];
        }
        foreach (is_array($facts['products'] ?? null) ? $facts['products'] : [] as $product) {
            if ($has('দাম|price|dam ') && str_contains($low, mb_strtolower($product['name'])) && preg_match('/\d[\d,]*/', Phone::latinDigits(str_replace($product['name'], '', $said)), $number) === 1) {
                $steps[] = ['do' => 'offer', 'field' => 'price', 'how' => 'set', 'which' => 'chosen', 'products' => [$product['id']], 'amount' => $number[0]];
            }
        }

        return $steps;
    }
}

<?php

namespace App\Modules\Beginning;

use App\Support\Words;

/**
 * What small shops here sell most. A tap on one of these, or its words in what the
 * seller wrote, sets up a shop without any writer, so nobody waits for one.
 */
enum Kind: string
{
    case Clothes = 'clothes';
    case Food = 'food';
    case Beauty = 'beauty';
    case Home = 'home';
    case Books = 'books';
    case Gadgets = 'gadgets';
    case Children = 'children';
    case Other = 'other';

    /** So many fit under the head of a shop. */
    public const CATEGORIES = 6;

    /** In Bangla the beginning of a word is enough. In Latin letters the word itself, or "pen" is found in "pending". */
    // A few of them are also the beginning of quite other words: "চালাই" is no rice and "বেতন" no cane.
    private const WORDS = [
        'clothes' => ['শাড়ি|পাঞ্জাবি|কাপড়|জামা(?![ইল])|থ্রি-?\s?পিস|কুর্তি|লুঙ্গি|গামছা|পোশাক|বোরকা|হিজাব|জুতা', 'sh?ar(?:i|ee)|panjabi|punjabi|kapor|jama|(?:three|3)[ -]?piece|kurti|lungi|b[ou]rka|hijab|cloth|clothing|dress|shirt|shoe|juta|fashion|boutique'],
        'food' => ['খাবার|মধু|আচার|ঘি|মসলা|মশলা|সরিষা|তেল|চাল(?![াু])|ডাল|খেজুর|বাদাম|পিঠা|কেক|মাছ|মাংস|ফল(?!াফল)|সবজি', 'khabar|modhu|achar|ghee|ghi|mo[sh]+la|tel|chal|khejur|badam|pitha|cake|mach|food|honey|pickle|spice|rice|oil|date|nut|fish|fruit|snack|bakery'],
        'beauty' => ['সাবান|ক্রিম|প্রসাধন|কসমেটিক|মেকআপ|লিপস্টিক|শ্যাম্পু|আতর|মেহেদি', 'saban|cream|cosmetic|make-?up|lipstick|shampoo|soap|skin ?care|beauty|att?[ao]r|perfume|mehedi|henna'],
        'home' => ['কাঁথা|চাদর|বিছানা|পর্দা|মাটির|বাঁশ|বেত(?!ন)|পাট|হাঁড়ি|বাসন|আসবাব|গাছ|টব', 'kantha|chador|bed ?sheet|curtain|porda|matir|clay|pottery|jute|basket|kitchen|furniture|home|decor|plant|craft|handicraft'],
        'books' => ['বই|খাতা|কলম|ডায়েরি|স্টেশনারি', 'boi|book|khata|kolom|notebook|pen|diary|stationery'],
        'gadgets' => ['মোবাইল|ফোন|চার্জার|হেডফোন|ইয়ারফোন|ঘড়ি|গ্যাজেট|ইলেকট্রনিক', 'mobile|phone|charger|headphone|earphone|earbud|watch|ghori|gadget|electronic|computer|laptop|camera'],
        'children' => ['বাচ্চা|শিশু|খেলনা|ডায়াপার', 'bac+ha|shishu|khelna|toy|baby|babies|kid|child|children|diaper'],
    ];

    public function look(): string
    {
        return match ($this) {
            self::Food, self::Beauty => 'orchard',
            self::Books, self::Gadgets => 'reading',
            default => 'loom',
        };
    }

    /** The kind whose words come most often, or null when none does. */
    public static function in(string $text): ?self
    {
        $most = 0;
        $best = null;
        foreach (self::WORDS as $kind => [$bangla, $latin]) {
            // Cleaned like everything that is typed: some Bangla letters can be written in two ways.
            $bangla = Words::clean($bangla);
            $found = (int) preg_match_all("/(?<![\\p{L}\\p{M}])(?:$bangla|(?:$latin)(?:e?s|er|r)?(?![\\p{L}\\p{M}]))/iu", $text);
            if ($found > $most) {
                [$most, $best] = [$found, self::from($kind)];
            }
        }

        return $best;
    }
}

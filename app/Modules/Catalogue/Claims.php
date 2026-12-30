<?php

namespace App\Modules\Catalogue;

use App\Support\Words;
use Normalizer;

/**
 * Finds what a seller must be able to prove: that something heals, is guaranteed, or was
 * approved by somebody. It changes nothing in the text, it only points at the words.
 */
final class Claims
{
    private const MOST = 8;

    /** A word may not begin or end in the middle of another one: "manicure" heals nobody. */
    private const START = '(?<![\p{L}\p{M}\p{N}])';

    /** Bangla hangs small endings on a word. */
    private const END = '(?:ের|এর|র|ে|তে|কে|ই|ও)?(?![\p{L}\p{M}])';

    /** Anything short in between, in one sentence. */
    private const NEAR = '[^\n]{0,40}?';

    private const ILL = '(?:ডায়াবেটি[সক]|ডায়বেটি[সক]|সুগার|ক্যান্?সার|হৃদরোগ|হার্ট|স্ট্রোক|রক্তচাপ|(?:হাই )?প্রেসা?র(?! কুকার)|কিডনি|লিভার|ফ্যাটি লিভার|গ্যাস্ট্রিক|গ্যাসের সমস্যা|আলসার|এসিডিটি|অ্যাসিডিটি|বদহজম|হজমের সমস্যা|কোষ্ঠকাঠিন্য|পাইলস|অর্শ|আমাশয়|হাঁপানি|শ্বাসকষ্ট|সর্দি|কাশি|জ্বর|ডেঙ্গু|করোনা|জন্ডিস|কোলেস্টেরল|থাইরয়েড|বাতের? ব্যথা|ব্যথা|ব্যাথা|আর্থ্রাইটিস|মাইগ্রেন|অনিদ্রা|অ্যালার্জি|এলার্জি|একজিমা|চর্মরোগ|ব্রণ|মেছতা|চুল পড়া|টাক|বন্ধ্যাত্ব|যৌন|রক্তশূন্যতা|মেদ|ভুঁড়ি|ভুড়ি|চর্বি|ওজন|রোগ|অসুখ|ইনফেকশন'
        .'|diabetes|diabetic|blood sugar|cancer|tumou?r|heart disease|heart attack|stroke|blood pressure|high pressure|hypertension|kidney|liver|gastric|gastritis|ulcer|acidity|constipation|piles|asthma|cough|fever|dengue|corona|covid|jaundice|cholesterol|thyroid|arthritis|joint pain|back pain|knee pain|pain|migraine|insomnia|allerg(?:y|ies)|eczema|acne|pimples?|brono|hair ?fall|infertility|impotence|disease|illness|infection|bat ?betha|betha|ojon|med|bhuri|chorbi|rog|osukh|chul pora|weight|belly fat|fat)';

    private const HEALS = '(?:সারা(?:য়|বে|তে|নো)|সেরে|ভালো (?:হয়|হবে|করে|করবে)|ভাল (?:হয়|হবে|করে)|দূর (?:করে|করবে|করতে|হয়|হবে)|দুর (?:করে|হয়)|কমা(?:য়|বে|তে|নো|ন)|কমে (?:যায়|যাবে)|কমবে|ঝরা(?:য়|বে|তে|নো)|গলা(?:য়|বে|তে)|বন্ধ (?:করে|করবে|হয়|হবে)|নিরাম[য়য]|উপশম|মুক্তি|মুক্ত (?:করে|রাখে|হবেন|থাকবেন)|প্রতিরোধ|ঠেকায়|ধ্বংস|নিয়ন্ত্রণে?|নিয়ন্ত্রনে?|মহৌষধ|ঔষধ|ওষুধ'
        .'|cures?|curing|heals?|healing|treats?|treating|treatment|prevents?|preventing|fights?|reduces?|reducing|relie(?:f|ves?)|remov(?:es?|al)|controls?|controlling|lowers?|loss|lose|burns?|burning|burner|melts?|remedy|medicine|get rid|sar(?:ai|ay|e|abe)|valo (?:hoy|hobe|kore)|bhalo (?:hoy|hobe|kore)|dur (?:kore|korbe|hoy|hobe)|kom(?:ay|ai|abe|ate|be|e jay|e jabe)|mukti|bondho (?:kore|hobe|hoy))';

    private const ALWAYS = [
        // It heals.
        'নিরাময়', 'রোগ ?প্রতিরোধ(?: ক্ষমতা)?', 'রোগ ?মুক্ত', 'সর্ব ?রোগের?', 'মহৌষধ', '(?:ঔষধি|ওষধি|ভেষজ) গুণ', 'যৌন ?(?:শক্তি|ক্ষমতা|দুর্বলতা)', '(?:ইমিউনিটি|ইমিউন)[^\n]{0,15}?(?:বাড়ায়|বুস্ট|বৃদ্ধি)',
        'ক্যান্?সার ?(?:প্রতিরোধী|রোধী)', 'cures?(?= )', 'healing', 'boosts? (?:your )?immunity', 'immunity boost(?:er|ing)?', 'anti[- ]?(?:cancer|diabetic|tumou?r)', 'miracle', 'detox(?:es|ifies|ification)?',
        'medicinal', 'sex(?:ual)? (?:power|stamina)', 'jouno (?:shokti|khomota)', 'rog protirodh', 'pain ?(?:relief|killer)', 'weight loss', 'fat burn(?:er|ing)?', 'slimming',
        // Nothing can go wrong.
        '(?:কোনো |কোন )?(?:পার্শ্ব ?প্রতিক্রিয়া|সাইড ?ইফেক্ট)[^\n]{0,12}?(?:নেই|নাই|মুক্ত|ছাড়া|হীন|হয় না|হবে না)', '(?:পার্শ্ব ?প্রতিক্রিয়া|সাইড ?ইফেক্ট)(?:হীন|মুক্ত)', '(?:no|zero|without(?: any)?|free (?:of|from)) side[- ]?effects?', 'side[- ]?effects?[- ](?:free|nai|nei|chara|mukto)',
        // Somebody important said so.
        '(?:ডাক্তার|চিকিৎসক|ডাক্তারি|বিশেষজ্ঞ)(?:ের|দের|রা)?[^\n]{0,15}?(?:পরামর্শ|সুপারিশ|অনুমোদিত|পরীক্ষিত|প্রমাণিত|দ্বারা)', '(?:doctor|physician|dermatologist|dentist|pharmacist)s?[- ]?(?:er )?(?:recommended|approved|tested|recommends?|approves?|poramorsho|shuparish)', 'recommended by (?:doctors?|physicians?|dermatologists?|experts?)',
        '(?:ক্লিনিক্যালি|ক্লিনিকালি|বৈজ্ঞানিকভাবে|ল্যাব|ল্যাবে|গবেষণায়)[^\n]{0,10}?(?:প্রমাণিত|পরীক্ষিত|টেস্টেড)', '(?:clinically|scientifically|medically|lab)[- ](?:proven|tested|approved)', '(?:বিএসটিআই|bsti|fda|এফডিএ|dgda|iso|who)[^\n]{0,12}?(?:অনুমোদিত|অনুমোদন|সনদ|সার্টিফাইড|approved|certified|onumodito)',
        // Fast and certain.
        '(?:মাত্র )?[0-9০-৯]{1,3} ?(?:দিনে|দিনেই|দিনের মধ্যে|সপ্তাহে|মাসে|ঘণ্টায়)[^\n]{0,30}?(?:ফর্সা|চিকন|স্লিম|ওজন|মেদ|ভুঁড়ি|লম্বা|চুল গজা|দাগ|ফলাফল|কেজি কম)', '(?:in|within) (?:just |only )?[0-9]{1,3} ?(?:days?|weeks?|hours?)[^\n]{0,30}?(?:fair|white|slim|weight|taller|result|glow|hair)', '(?:fair|white|slim|taller|result|weight)[a-z]*[^\n]{0,25}? (?:in|within) (?:just |only )?[0-9]{1,3} ?(?:days?|weeks?|hours?)', '[0-9]{1,3} dine[^\n]{0,25}?(?:forsha|chikon|slim|ojon|lomba|result)',
        '(?:lose|loose) (?:up to )?[0-9]{1,3} ?(?:kg|kilos?|pounds?|lbs?)', '(?:ত্বক|গায়ের রঙ|গায়ের রং|মুখ|স্থায়ীভাবে)[^\n]{0,15}?ফর্সা', 'ফর্সা (?:করে|হবেন|হবে|হওয়ার)', 'forsha (?:kore|hobe|hoben)', '(?:skin|fairness|permanent) ?whitening', 'permanent(?:ly)? (?:cure|solution|fair|white|remov)[a-z]*', 'স্থায়ী সমাধান',
        '(?:100|১০০|শত|একশ) ?(?:%|ভাগ|পার্সেন্ট|percent|per cent|℅|％) ?(?:খাঁটি|খাটি|বিশুদ্ধ|পিওর|কার্যকর|কার্যকরী|নিরাপদ|প্রাকৃতিক|ন্যাচারাল|অর্গানিক|গ্যারান্টি|নিশ্চিত|ভেজালমুক্ত|কেমিক্যালমুক্ত|pure|effective|safe|natural|organic|guaranteed?|khati|khaati|genuine result|result)', '(?:ভেজাল|কেমিক্যাল|ফরমালিন|প্রিজারভেটিভ) ?(?:মুক্ত|ছাড়া|নেই|নাই)', '(?:chemical|formalin|preservative|adulterant)s?[- ]free',
    ];

    /** A guarantee with a time, or for the money, is a term of sale and no promise about what a thing does. */
    private const GUARANTEE = '(?:গ্যারান্টি|গ্যারান্টিড|গ্যারান্টেড|guarant(?:ee|eed|ees|y)|garanti|gerranti|gurantee)';

    private const TERM = '(?:(?:[0-9০-৯]{1,3}|এক|দুই|তিন|পাঁচ|one|two|three|five)[- ]?(?:বছর|বৎসর|মাস|দিন|সপ্তাহ|years?|months?|days?|weeks?|bochor|mash|din|yrs?)(?:ের|এর|er)?|life ?time|লাইফ ?টাইম|money[- ]back|মানি ?ব্যাক)';

    /** @var list<string>|null */
    private static ?array $patterns = null;

    private static ?string $term = null;

    /**
     * @return array<string, list<string>> the words found, by the mark of the sentence they stand in
     */
    public static function in(?string ...$texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            foreach (self::sentences((string) $text) as $sentence) {
                $words = self::words($sentence);
                if ($words !== []) {
                    $found[substr(hash('sha256', $sentence), 0, 24)] = $words;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, list<string>>  $found
     * @return list<string> each once, as many as fit on a page
     */
    public static function flat(array $found): array
    {
        return array_slice(self::all($found), 0, self::MOST);
    }

    /**
     * @param  array<string, list<string>>  $found
     * @return list<string>
     */
    public static function all(array $found): array
    {
        return array_values(array_unique(array_merge(...array_values($found))));
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        // Letters that only look different, and signs nobody sees, hide nothing from us.
        $text = Normalizer::normalize(Words::clean($text, true), Normalizer::FORM_KC);
        $text = preg_replace('/[\p{Cf}\x{034F}\x{FE00}-\x{FE0F}]/u', '', mb_strtolower(Words::clean($text === false ? '' : $text, true))) ?? '';
        // "c.u.r.e" and "c u r e" are one word.
        $text = preg_replace('/(?<![\p{L}\p{M}])([a-z])[ .*_\-]{1,2}(?=[a-z](?![a-z]))/u', '$1', $text) ?? '';
        $text = preg_replace(['/[*_~"\'“”‘’`|]+/u', '/[ \t]+/u'], ['', ' '], $text) ?? '';
        $parts = preg_split('/[।!?\n]+|\.(?=\s|$)/u', $text) ?: [];

        return array_values(array_filter(array_map(trim(...), $parts), fn (string $part) => $part !== ''));
    }

    /** @return list<string> */
    private static function words(string $sentence): array
    {
        self::$term ??= '/'.self::START.'(?:'.Words::clean(self::TERM.' ?'.self::GUARANTEE.'|'.self::GUARANTEE.'[ :,]{0,2}'.self::TERM).')'.self::END.'/u';
        $sentence = preg_replace(self::$term, ' ', $sentence) ?? $sentence;
        $found = [];
        foreach (self::patterns() as $pattern) {
            // Every one of them: "cures cough, cures cancer" is more than its first half.
            preg_match_all($pattern, $sentence, $all);
            array_push($found, ...array_map(fn (string $words) => mb_substr(trim($words), 0, 80), $all[0]));
        }

        // "cures" is said by "cures diabetes" already.
        return array_values(array_filter(array_unique($found), fn (string $one) => array_filter($found, fn (string $other) => $other !== $one && str_contains($other, $one)) === []));
    }

    /** @return list<string> */
    private static function patterns(): array
    {
        // The same spelling as the text gets: some letters can be written in two ways.
        return self::$patterns ??= array_map(fn (string $inner) => '/'.self::START.'(?:'.Words::clean($inner).')'.self::END.'/u', [
            self::ILL.self::END.self::NEAR.self::START.self::HEALS,
            self::HEALS.self::END.self::NEAR.self::START.self::ILL,
            self::GUARANTEE,
            ...self::ALWAYS,
        ]);
    }
}

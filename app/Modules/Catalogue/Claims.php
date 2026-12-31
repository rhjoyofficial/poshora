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
    private const END = '(?:ের|এর|র|ে|তে|কে|ই|ও|য়)?(?![\p{L}\p{M}])';

    /** Anything short in between, in one part of a sentence: "weight 500 g, removes stains" says nothing about weight. */
    private const NEAR = '[^\n,;،]{0,40}?';

    private const ILL = '(?:(?:ডায়া|ডায়)বেটি[সক]|(?:ব্লাড )?সুগার|ক্যান্?সার|হৃদরোগ|হৃদপিণ্ড|হার্ট(?! শেপ| আকৃতি| ডিজাইন)|স্ট্রোক|রক্তচাপ|(?:হাই |ব্লাড |হাই ব্লাড )?প্রে[সশ]া?র(?! কুকার)|কিডনি(?! বিন)|লিভার|ফ্যাটি লিভার|গ্যাস্ট্রিক|গ্যাসের সমস্যা|পেটের (?:গ্যাস|সমস্যা)|আলসার|এসিডিটি|অ্যাসিডিটি|বদহজম|হজমের সমস্যা|হজম(?: ?শক্তি)?|কোষ্ঠকাঠিন্য|পাইলস|অর্শ|আমাশয়|হাঁপানি|শ্বাসকষ্ট|সর্দি|কাশি|জ্বর|ডেঙ্গু|করোনা|জন্ডিস|কোলেস্টেরল|থাইরয়েড|বাতের? ব্যথা|ব্যথা|ব্যাথা|আর্থ্রাইটিস|মাইগ্রেন|অনিদ্রা|ঘুমের সমস্যা|অ্যালার্জি|এলার্জি|একজিমা|চর্মরোগ|ব্রণ|মেছতা|চুল পড়া|টাক|বন্ধ্যাত্ব|যৌন|শুক্রাণু|রক্তশূন্যতা|খুশকি|রোগ|রোগী|অসুখ|ইনফেকশন|ক্ষত|ঘা'
        .'|d(?:ia|ai)bet(?:es|is|ic)|blood sugar|cancer|tumou?r|heart disease|heart attack|stroke|blood pressure|high (?:blood )?pressure(?! (?:washer|pump|cleaner|hose|cooker|gun|nozzle|jet|spray|air))|hypertension|kidney(?! beans?)|liver|gastri[ck]|gastritis|ulcer|acidity|constipation|piles|asthma|cough|fever|dengue|corona|covid|jaundice|cholesterol|thyroid|arthritis|joint pain|back pain|knee pain|pain(?![- ]?(?:free|t))|migraine|insomnia|allerg(?:y|ies)|eczema|acne|pimples?|brono|hair ?fall|dandruff|khushki|infertility|impotence|disease|illness|infection(?! control)|wounds?|bat ?betha|betha|rog|osukh|chul pora)';

    /** Said of a cure, and also of a thing that only measures. */
    private const WORKS = '(?:কার্যকরী?|কাজ (?:করে|করবে|দেয়)|(?:স্বাভাবিক|ঠিক|নরমাল) (?:রাখে|রাখবে|রাখতে|করে|করবে)|effective|works? (?:for|on|against|well|great|fast|wonders)|karjokor[ie]?|kaj (?:kore|korbe|dey)|(?:thik|normal) (?:rakhe|kore))';

    /** What measures an illness does not heal it, however well it works. */
    private const TOOL = '(?! ?(?:মাপার?|টেস্ট|মেশিন|মিটার|machines?|monitors?|meters?|test(?:er)?s?|test(?:ing)? (?:kit|strip)s?|strips?|trackers?|kits?|cuffs?)(?![\p{L}\p{M}]))';

    private const HEALS = '(?:আরাম (?:দেয়|দেবে|পাবেন)|বাড়ে না|রোধ|রক্ষা|রেহাই|হতে দেয় না|গলা(?:য়|বে|তে)|সারা(?:য়|বে|তে|নো)|সারে|সেরে|ভালো (?:হয়|হয়ে|হবে|করে|করবে)|ভাল (?:হয়|হয়ে|হবে|করে)|(?:ভালো|ভাল|সুস্থ|সবল|পরিষ্কার) (?:রাখে|রাখবে|রাখতে|করে|করবে)|জন্য (?:খুব |অনেক |খুবই )?(?:ভালো|ভাল)|উপকার|উপকারী|সুস্থ (?:হয়|হবে|হন|হয়েছে|হয়েছেন)|দূর (?:করে|করবে|করতে|হয়|হবে)|দুর (?:করে|হয়)|কমা(?:য়|বে|তে|নো|ন)|কমে|কমবে|হ্রাস|নির্মূল|বাড়ায়|বাড়াবে|বৃদ্ধি|সাহায্য|শুকা(?:য়|বে|তে)|বন্ধ (?:করে|করবে|হয়|হবে)|থাকে না|থাকবে না|থেকে (?:বাঁচায়|বাঁচুন|বাঁচাবে|বাঁচতে)|নিরাময়|উপশম|মুক্তি|মুক্ত (?:করে|রাখে|হবেন|থাকবেন)|প্রতিরোধী?|বিরোধী|ঠেকায়|ধ্বংস|নিয়ন্ত্রণে?|নিয়ন্ত্রনে?|কন্ট্রোলে?|ব্যালেন্স|মহৌষধ|ঔষধ|ওষুধ'
        .'|stop(?:s|ping)?|eliminates?|kills?|combats?|eases?|soothes?|improves?|protects?|manages?|rodh|cure[sd]?|curing|heal(?:s|ed)?|healing|treats?(?! (?:with|for (?:your|cats?|dogs?|kids)))|treating|treatment|prevents?|preventing|fights?|reduces?|reducing|relie(?:f|ves?)|remov(?:es?|al)|cleanses?|controls?|controlling|lowers?|(?:good|best|useful|ideal|beneficial) for|helps?|remedy|medicine (?:for|of)|get rid|nirmul|niyontron[eo]?|upokari|jonno (?:valo|bhalo)|thake na|sar(?:ai|ay|e|abe)|valo (?:hoy|hoye|hobe|kore)|bhalo (?:hoy|hoye|hobe|kore)|dur (?:kore|korbe|hoy|hobe)|kom(?:ay|ai|abe|ate|be|e jay|e jabe)|mukti|bondho (?:kore|hobe|hoy))';

    /** Weight and fat are ordinary words. Only next to a word that takes them away do they promise something. */
    private const BODY = '(?:ওজন|মেদ|ভুঁড়ি|ভুড়ি|চর্বি|weight|(?:belly |body )?fat|ojon|med|bhuri|chorbi)';

    private const SHRINKS = '(?:কমা(?:য়|বে|তে|নো|ন)|কমবে|কমে (?:যায়|যাবে)|ঝরা(?:য়|বে|তে|নো)|গলা(?:য়|বে|তে)|দূর করে|হ্রাস|নিয়ন্ত্রণে?|কন্ট্রোলে?|loss|reduc(?:er|es?|tion)|burn(?:er|s|ing)?|melts?|control|kom(?:ay|ai|abe|ate|be|e jay|e jabe)|jhor(?:ay|abe))';

    private const TAKES = '(?:los(?:e|es|ing)|loose|reduc(?:es?|ing)|burn(?:s|ing)?|melts?|controls?|removes?|get rid of|কমায়|ঝরায়|গলায়)(?: (?:your|the|body|belly|extra|excess|stubborn|unwanted|শরীরের|পেটের|বাড়তি|অতিরিক্ত)){0,3} ';

    private const ALWAYS = [
        // It heals.
        'নিরাময়', 'রক্ত (?:পরিষ্কার|পরিশোধন)', '(?:purif(?:y|ies)|cleans?) (?:the |your )?blood', 'রোগ ?প্রতিরোধ(?: ক্ষমতা)?', '(?:ব্যথা|ব্যাথা|বেদনা) ?নাশক', '(?:ক্যান্?সার|ডায়াবেটিস|ব্যথা|রোগ|ভাইরাস)[ -]?(?:প্রতিরোধী|বিরোধী|নিরোধক)', 'স্লিমিং', 'ফ্যাট বার্নার', 'স্মৃতি ?শক্তি[^\n,]{0,10}?(?:বাড়ায়|বৃদ্ধি)', 'উচ্চতা[^\n,]{0,10}?(?:বাড়ায়|বাড়বে|বৃদ্ধি)', 'grow(?:s|ing)? taller', '(?:নতুন )?চুল গজা(?:য়|বে|তে|নো)', 'hair (?:re)?growth', 'বলিরেখা দূর', 'removes? wrinkles(?! from)', '(?:ত্বকের|মুখের) দাগ দূর', '(?:lowers?|controls?|balances?) (?:blood )?sugar', 'sugar (?:control|balance)', '(?:pressure|presar|sugar|suger|gas|gastrik|gas er somos+a|peter gas) (?:kom(?:ay|ai|abe|be)|dur (?:kore|korbe|hoy))', 'রোগ ?মুক্ত', 'সর্ব ?রোগের?', 'মহৌষধ', '(?:ঔষধি|ওষধি|ভেষজ) গুণ', 'যৌন ?(?:শক্তি|ক্ষমতা|দুর্বলতা)', '(?:ইমিউনিটি|ইমিউন)[^\n]{0,15}?(?:শক্তিশালী|বাড়ায়|বুস্ট(?:ার)?|বৃদ্ধি)',
        'ক্যান্?সার ?(?:প্রতিরোধী|রোধী)', 'cure[sd]?(?= )(?! (?:beef|fish|meat|ham|bacon|leather))', 'healing', 'boosts? (?:your )?immunity', 'immunity boost(?:er|ing)?', '(?:heart|liver|kidneys?) health(?:y)?', 'healthy (?:heart|liver|kidneys?)', 'pressure control kor(?:e|be)', '(?:fights?|prevents?|stops?) (?:the )?(?:cold|flu)', 'anti[- ]?(?:cancer|diabetic|tumou?r)', 'miracle', 'detox(?:es|ifies|ification)?',
        'medicinal', 'sex(?:ual)? (?:power|stamina)', 'jouno (?:shokti|khomota)', 'rog protirodh', 'pain ?(?:relief|killer)', 'weight loss', 'fat burn(?:er|ing)?', 'slimming',
        // Nothing can go wrong.
        '(?:কোনো |কোন )?(?:(?:পার্শ(?:্ব)?|পাশ্ব) ?প্রতিক্রিয়া|সাইড ?[ইএ]ফেক্ট)[^\n]{0,12}?(?:নেই|নাই|মুক্ত|ছাড়া|হীন|হয় না|হবে না)', '(?:পার্শ(?:্ব)?|পাশ্ব) ?প্রতিক্রিয়া(?:হীন|মুক্ত)', 'সাইড ?[ইএ]ফেক্ট(?:হীন|মুক্ত)', '(?:no|zero|without(?: any)?|free (?:of|from)) side[- ]?effects?', 'side[- ]?effects?[- ](?:free|nai|nei|chara|mukto)',
        // Somebody important said so.
        '(?:ডাক্তার|চিকিৎসক|ডাক্তারি|বিশেষজ্ঞ)(?:ের|দের|রা)?[^\n]{0,15}?(?:পরামর্শ|সুপারিশ|অনুমোদিত|পরীক্ষিত|প্রমাণিত|বলেন|দ্বারা (?:পরী|অনু|প্রমা|সুপা))', '(?:doctor|physician|dermatologist|dentist|pharmacist)s?[- ]?(?:er )?(?:recommended|approved|tested|trusted|recommends?|approves?|poramorsho|shuparish)', '(?:approved|certified|registered|tested) (?:by|with) (?:the )?(?:fda|bsti|dgda|who|iso|doctors?|labs?)', 'recommended by (?:doctors?|physicians?|dermatologists?|experts?)',
        '(?:ক্লিনিক্যালি|ক্লিনিকালি|বৈজ্ঞানিকভাবে|ল্যাব|ল্যাবে|গবেষণায়)[^\n]{0,10}?(?:প্রমাণিত|পরীক্ষিত|টেস্টেড)', '(?:clinically|scientifically|medically|lab)[- ](?:proven|tested|approved)', '(?:বিএসটিআই|bsti|fda|এফডিএ|dgda|iso|who)[^\n]{0,12}?(?:অনুমোদিত|অনুমোদন|সনদ|সার্টিফাইড|approved|certified|onumodito|registered)',
        // Fast and certain.
        '(?:মাত্র )?[0-9০-৯]{1,3} ?(?:দিনে|দিনেই|দিনের মধ্যে|সপ্তাহে|মাসে|ঘণ্টায়)[^\n,]{0,30}?(?:ফর্সা|চিকন|স্লিম|ওজন|মেদ|ভুঁড়ি|লম্বা|চুল গজা|দাগ|ফলাফল|কেজি কম)', '(?:in|within) (?:just |only )?[0-9]{1,3} ?(?:days?|weeks?|hours?)[^\n,]{0,30}?(?:fair(?:er|ness)?|whiter|white skin|slim|weight|taller|result|glow|hair)', '(?:fair(?:er|ness)?|whiter|slim(?:mer)?|taller|results?|weight)[^\n,]{0,25}? (?:in|within) (?:just |only )?[0-9]{1,3} ?(?:days?|weeks?|hours?)', '[0-9]{1,3} dine[^\n]{0,25}?(?:forsha|chikon|slim|ojon|lomba|result)',
        '(?:lose|loose) (?:up to )?[0-9]{1,3} ?(?:kg|kilos?|pounds?|lbs?)', '(?:ত্বক|গায়ের রঙ|গায়ের রং|মুখ|স্থায়ীভাবে)[^\n]{0,15}?ফর্সা', 'ফর্সা (?:করে|হবেন|হবে|হওয়ার)', 'forsha (?:kore|hobe|hoben)', '(?:skin|fairness|permanent) ?whitening', 'whitens? (?:your )?skin', 'ফর্সাকারী', 'permanent(?:ly)? (?:cure|solution|fair|white|remov)[a-z]*', 'স্থায়ী সমাধান', 'নিশ্চিত ফলাফল', 'ফলাফল (?:নিশ্চিত|গ্যারান্টি)', '(?:খাঁটি|বিশুদ্ধতা)র নিশ্চয়তা', 'বিফলে মূল্য ফেরত',
        '(?:100|১০০|শত|একশো?) ?(?:%|ভাগ|পার্সেন্ট|percent|per cent|℅|％) ?(?:খাঁটি|খাটি|বিশুদ্ধ|পিওর|কার্যকর|কার্যকরী|নিরাপদ|প্রাকৃতিক|ন্যাচারাল|অর্গানিক|গ্যারান্টি|নিশ্চিত|ভেজালমুক্ত|কেমিক্যালমুক্ত|pure|effective|safe|natural|organic|guaranteed?|khati|khaati|genuine result|result)(?! '.self::CLOTH.')', '(?:ভেজাল|কেমিক্যাল|ফরমালিন|প্রিজারভেটিভ) ?(?:মুক্ত|ছাড়া|নেই|নাই)', '(?:chemical|formalin|preservative|adulterant)s?[- ]free',
    ];

    /** A guarantee with a time, or for the money, is a term of sale and no promise about what a thing does. */
    private const GUARANTEE = '(?:গ্যারান্টি|গ্যারান্টিড|গ্যারান্টেড|guarant(?:ee|eed|ees|y)|garanti|gerranti|gurantee)';

    private const TERM = '(?:(?:[0-9০-৯]{1,3}|এক|দুই|তিন|পাঁচ|one|two|three|five)[- ]?(?:বছর|বৎসর|মাস|দিন|সপ্তাহ|years?|months?|days?|weeks?|bochor|mash|din|yrs?)(?:ের|এর|er)?|life ?time|লাইফ ?টাইম|money[- ]back|মানি ?ব্যাক|replacement|exchange|return|service|delivery|রিপ্লেসমেন্ট|এক্সচেঞ্জ|রিটার্ন|সার্ভিস|ডেলিভারি|বদলে দেওয়ার)';

    /** "100% pure cotton" tells what a thing is made of. */
    private const CLOTH = '(?:cotton|silk|leather|wool|linen|jute|denim|viscose|rubber|সুতি|সুতা|কটন|সিল্ক|রেশম|লিনেন|চামড়া|লেদার|উল|পাট|তুলা)';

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

    /**
     * A tag is so short that naming an illness is the promise: "for diabetes". What measures it is only a thing.
     *
     * @return list<string>
     */
    public static function inTag(string $name): array
    {
        $found = self::flat(self::in($name));
        $illness = '/'.self::START.'(?:'.Words::clean(self::ILL.'|ইমিউনিটি|রোগ|immunity|disease|illness').')'.self::END.Words::clean(self::TOOL).'/u';
        foreach ($found === [] ? self::sentences($name) : [] as $sentence) {
            preg_match_all($illness, $sentence, $all);
            array_push($found, ...array_map(trim(...), $all[0]));
        }

        return array_values(array_unique($found));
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
            self::ILL.self::END.self::TOOL.self::NEAR.self::START.self::WORKS,
            self::HEALS.self::END.self::NEAR.self::START.self::ILL,
            self::WORKS.self::END.self::NEAR.self::START.self::ILL.self::END.self::TOOL,
            self::BODY.self::END.'[^\n,;،0-9০-৯]{0,14}?'.self::START.self::SHRINKS,
            self::TAKES.self::BODY,
            self::GUARANTEE,
            ...self::ALWAYS,
        ]);
    }
}

<?php

namespace App\Modules\Orders;

use App\Modules\Catalogue\Models\Variant;
use App\Support\Phone;

/**
 * Finds a buyer and a product in a message that was copied from a chat. It works
 * with plain rules on this server: nothing is sent elsewhere and nothing is kept.
 * Every result is a suggestion that a person looks at before saving.
 */
final class ReadMessage
{
    public const LONGEST = 2000;

    private const MOST_PRODUCTS = 3000;

    /** With the zero it may be written in groups. Without it only as one block, or a payment number would fit. */
    private const PHONE = '(?<!\d)(?<!id )(?<!id:)(?<!id: )(?:(?:(?:\+|00)?88[ .)-]{0,3})?0[ .-]?1[ .-]?[3-9](?:[ .-]{0,3}\d){8}|1[3-9]\d{8})(?!\d)';

    private const PHONE_WORDS = 'মোবাইল|ফোন|নম্বর|নাম্বার|নং|phone|mobile|cell|contact|number|whatsapp|call|no';

    /** What people write in front of an answer. The longer words come first. */
    private const LABELS = [
        'goods' => 'পণ্যের নাম|প্রোডাক্টের নাম|পণ্য|প্রোডাক্ট|অর্ডার|সাইজ|কালার|রঙ|রং|product name|item name|product|item|order|size|colou?r',
        'called' => 'আমার নাম|my name is',
        'name' => 'ক্রেতার নাম|নাম|customer name|full name|name|nam',
        'address' => 'পূর্ণ ঠিকানা|পুরো ঠিকানা|ঠিকানা|full address|delivery address|address|thikana',
        'part' => 'গ্রাম|মহল্লা|ইউনিয়ন|ডাকঘর|পোস্ট অফিস|পোস্ট|উপজেলা|থানা|জেলা|village|post office|upazila|thana|district',
        'pieces' => 'পরিমাণ|সংখ্যা|quantity|qty',
        'phone' => 'মোবাইল নম্বর|মোবাইল নাম্বার|ফোন নম্বর|ফোন নাম্বার|মোবাইল|ফোন|phone number|mobile number|contact number|phone|mobile|contact',
    ];

    private const ADDRESS_WORDS = 'বাসা|বাড়ি|বাড়ী|রোড|গ্রাম|থানা|জেলা|উপজেলা|পোস্ট|সড়ক|ব্লক|সেক্টর|ফ্ল্যাট|হাউজিং|হাউসিং|হাউজ|হাউস|লেন|গলি|মোড়|বাজার|পাড়া|মহল্লা|ওয়ার্ড|টাওয়ার|সদর|house|road|village|thana|district|block|sector|flat|lane|floor|upazila|ward|tower|sadar|apartment|basa|bari|para|gram|jela|zila';

    /** These are also names or parts of names, so alone they do not make a first line an address. */
    private const WEAK_WORDS = 'সদর|বাসার|bari|sadar|para|gram|lane|tower|house';

    /** What a Bangla word may carry behind it. More than that makes it another word, often a name. */
    private const ENDINGS = '(?:টা|টি|র|ের|ে|তে|য়|ো)?\x{0983}?';

    private const GREETING = '(?:আসসালাম|আস্সালাম|assalam)[\p{L}\p{M}]*|হ্যালো|হাই(?! ?স্কুল| ?ওয়ে)|ধন্যবাদ|slm|hello|hi(?![ -]?(?:tech|school|way))|hey|dear|thanks|thank';

    private const SPOKEN_TO = 'সালাম|আলাইকুম|ওয়ালাইকুম|ভাইয়া|ভাই|আপু|আপা|স্যার|ম্যাম|ম্যাডাম|salam|alaikum|walaikum|bhai|vai|bhaiya|vaiya|apu|sir|madam|mam';

    /** Words before or instead of a greeting. A line of nothing else says no name. */
    private const POLITE = 'জি|জ্বি|জী|জ্বী|হ্যাঁ|হ্যা|হুম|হুঁ|আচ্ছা|ওকে|ঠিক আছে|প্লিজ|প্লীজ|শুভ (?:সকাল|দুপুর|বিকাল|সন্ধ্যা|রাত্রি)|ক্যাশ অন ডেলিভারি|অনেক|you|dhonnobad|dhonnobaad|ji|jee|jii|ha|hae|yes|ok|okay|hmm?|accha|acha|thik ache|plz|pls|please|good (?:morning|afternoon|evening|night)|cash on delivery|cod';

    /** Somebody who asks or wants something does not write a name or an address there. */
    private const TALK = 'চাইছি|চাই|চাচ্ছি|লাগবে|নিতে|নিব|নিবো|নেব|নেবো|দিবেন|দেবেন|দিন|দেন|দাম|কত|আছেন|আছে|চার্জ|পাঠান|পাঠাবেন|কনফার্ম|করতে|করব|করবো|করেছি|করছি|করুন|হবে|chai|lagbe|nite|nibo|nebo|diben|den|dam|koto|ache|korte|korbo|korechi|hobe|want|need|price|charge|please|send|confirm|available|টাকা|পেমেন্ট|taka|tk|bkash|nagad|rocket|trx|trxid|payment|paid';

    /** Also given names. With one of these alone, or with a number, it is about money. */
    private const MONEY = 'বিকাশ|নগদ|রকেট';

    private const PIECES = [
        'এক' => 1, 'দুই' => 2, 'দু' => 2, 'তিন' => 3, 'চার' => 4, 'পাঁচ' => 5, 'ছয়' => 6, 'সাত' => 7, 'আট' => 8, 'নয়' => 9, 'দশ' => 10,
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
    ];

    /** Fifty taka begin like fifty pieces. */
    private const NO_PIECES = '(?!কা|\x{09DF}|\x{09AF}\x{09BC})';

    private const HOUR = '(?:(?:1[0-2]|0?[1-9])(?:[:.]\d\d)?(?!\d)|এক|একটা|দুই|তিন|চার|পাঁচ|ছয়|সাত|আট|নয়|দশ|এগারো|বারো)';

    /** A time of the day is no number of pieces. "In the morning, 2 pieces" is: there the word has an ending. */
    private const CLOCK = [
        '/(?<![\p{L}\p{M}\d])'.self::HOUR.'(?: ?(?:টা|ta)? ?(?:থেকে|theke|to)| ?(?:টা|ta) ?-) ?'.self::HOUR.' ?(?:টা|ta)[\p{L}\p{M}]*/u',
        '/(?<![\p{L}\p{M}\d])'.self::HOUR.' ?(?:টা|ta) \d{1,2} ?(?:মিনিট|minute|min)[\p{L}\p{M}]*+(?! ?(?:পর|por|pore)(?![a-z]))/u',
        '/(?<![\p{L}\p{M}])(?:সকাল|ভোর|বেলা|দুপুর|বিকাল|বিকেল|সন্ধ্যা|সন্ধ্যে|রাত|সাড়ে|সোয়া|পৌনে|after|before|sokal|shokal|bela|vor|bhor|dupur|bikal|bikel|sondha|shondha|sondhya|rat|raat|share|sare|shoya|poune) ?'.self::HOUR.' ?(?:টা|ta)[\p{L}\p{M}]*/u',
        '/(?<![\p{L}\p{M}\d])'.self::HOUR.' ?(?:টার? ?(?:বাজে|বাজলে|নাগাদ|পর্যন্ত|অব্দি|অবধি|থেকে|সময়ে?)(?![\p{L}\p{M}])|টার (?:পর|আগে|দিকে|মধ্যে|সম)|টায়|ta (?:te(?!(?: [a-z]+){0,2} (?:koto|dam|price|charge|total|discount|offer|ache))|baje|bajle|nagad|porjonto|obdi|theke|somoy)(?![a-z])|ta[ry](?![a-z]))/u',
    ];

    /** Clothes that are sold as "three piece": the number belongs to the name. */
    private const SETS = ['1' => 'one|ওয়ান', '2' => 'two|টু', '3' => 'three|থ্রি|থ্রী', '4' => 'four|ফোর'];

    private const SET_PIECE = '[ -]?(?:piece|pis|পিস|পিছ|পিচ)(?!s)';

    /** Stands where a phone number was. */
    private const GONE = "\x01";

    private const MOST_PIECES = 1000;

    /**
     * @return array{name: ?string, phone: ?string, other: ?string, address: ?string, area: 'dhaka'|'outside'|null, lines: list<array{id: int, pieces: int}>, maybe: list<int>}
     */
    public function __invoke(string $message): array
    {
        $text = strtr(Phone::latinDigits(mb_substr($message, 0, self::LONGEST)), ["\r" => "\n", "\u{0964}" => "\n", '|' => "\n", "\t" => ' ']);
        // *Name:* is how a chat writes thick letters.
        // A star before a small number, as in "sari *2", is not one of those.
        $text = preg_replace('/\*([^*\n]{1,30}[:=]) \*/u', '$1 ', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{M}\d*])\*(?=\S)(?!1?\d\*)([^*\n]{0,79}\S)\*(?:(?<=[:=]\*)|(?![\p{L}\p{M}\d*]))/u', '$1', $text) ?? $text;
        // The empty lines of a form.
        $text = preg_replace('/_{2,}|\.{4,}/', ' ', $text) ?? $text;
        [$phones, $text] = $this->phones($text);
        [$name, $address, $goods, $pieces, $rest, $top] = $this->sort($text);

        if ($address === []) {
            [$address, $rest, $top] = $this->addressIn($rest);
        }
        if ($name === null) {
            [$name, $rest] = $this->nameIn($rest, $top);
        }
        $address = $this->tidy(mb_substr(implode(', ', $address), 0, 300));

        $lines = $maybe = [];
        // Last of all the address is searched too: some write everything in one breath.
        foreach ([implode("\n", [...$goods, ...$rest]), Places::without((string) $address)] as $where) {
            $where = mb_strtolower($where);
            [$lines, $maybe] = $this->each($where);
            if ($lines === [] && $maybe === []) {
                [$found, $maybe] = $this->goods($where);
                $lines = array_map(fn (int $id) => ['id' => $id, 'pieces' => $pieces ?? $this->pieces($where, $found) ?? 1], $found);
            }
            if ($lines !== [] || $maybe !== []) {
                break;
            }
        }

        return [
            'name' => $name, 'phone' => $phones[0] ?? null, 'other' => $phones[1] ?? null,
            'address' => $address, 'area' => $address === null ? null : Places::area($address),
            'lines' => $lines, 'maybe' => $maybe,
        ];
    }

    /**
     * "A red sari 1 pc, a quilt 2 pcs": every product with its own number. Only if each
     * part is clear by itself. Otherwise the message is read as a whole. A product that
     * is named in full without a number is offered, so nobody misses it.
     *
     * @return array{list<array{id: int, pieces: int}>, list<int>}
     */
    private function each(string $text): array
    {
        $lines = $offered = $short = [];
        $unclear = 0;
        foreach (preg_split('/[,\n;+&]|(?<!\S)\d{1,2}[).] | আর | এবং | ar | and /u', $text) ?: [] as $part) {
            [$found, $some] = $this->goods($part);
            $pieces = $this->pieces($part, $found);
            if ($pieces === null) {
                $named = [...$found, ...$some];
                if ($named !== [] && $this->inFull($named[0], $part) && array_diff($named, $offered) !== []) {
                    $offered = [...$offered, ...$named];
                    $unclear++;
                } elseif (count($this->words($part)) <= 4 && ! $this->has(self::TALK.'|'.self::ADDRESS_WORDS, $part)) {
                    $short = [...$short, ...$named];
                }

                continue;
            }
            if (count($found) !== 1 || isset($lines[$found[0]])) {
                return [[], []];
            }
            $lines[$found[0]] = ['id' => $found[0], 'pieces' => $pieces];
        }
        // A few words that fit a product are worth a look, but only next to clear ones.
        $offered = $lines === [] ? $offered : [...$offered, ...$short];
        $taken = array_map(fn (int $id) => $this->shelf()[$id]['product'], array_keys($lines));
        $offered = array_values(array_filter(array_unique($offered), fn (int $id) => ! in_array($this->shelf()[$id]['product'], $taken, true)));

        return count($lines) > 1 || ($lines !== [] && $offered !== []) || ($lines === [] && $unclear > 1)
            ? [array_values($lines), array_slice($offered, 0, 6)]
            : [[], []];
    }

    /** @return array{list<string>, string} the numbers, and the text without them */
    private function phones(string $text): array
    {
        $phones = [];
        $text = preg_replace_callback('/(?:(?<![\p{L}\p{M}])(?:(?:'.self::PHONE_WORDS.')[ :=\x{0983}.\/-]*){1,4})?('.self::PHONE.')/iu', function (array $found) use (&$phones): string {
            $phones[] = '+880'.substr((string) preg_replace('/\D/', '', $found[1]), -10);

            return "\n".self::GONE."\n";
        }, $text) ?? $text;

        return [array_values(array_unique($phones)), $text];
    }

    /**
     * Cuts the message at the labels.
     *
     * @return array{?string, list<string>, list<string>, ?int, list<string>, int} name, address, goods, pieces, what is left, and how much of that stood above the address
     */
    private function sort(string $text): array
    {
        $name = $pieces = $top = null;
        $address = $goods = [];
        preg_match_all($this->labels(), $text, $labels, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $rest = $this->lines(substr($text, 0, $labels[0][0][1] ?? strlen($text)));

        foreach ($labels as $i => $label) {
            $from = $label[0][1] + strlen((string) $label[0][0]);
            $said = substr($text, $from, ($labels[$i + 1][0][1] ?? strlen($text)) - $from);
            $lines = $this->lines($said);
            $kind = array_find(array_keys(self::LABELS), fn (string $one) => ($label[$one][0] ?? null) !== null);

            if ($this->isLeftOpen((string) $kind, $said, $lines[0] ?? '')) {
                $rest = [...$rest, ...$lines];

                continue;
            }
            if ($kind === 'address' || $kind === 'part') {
                if ($kind === 'part' && $lines !== []) {
                    $lines[0] = $label['part'][0].' '.$lines[0];
                }
                [$here, $lines] = $this->addressFrom($lines);
                $address = [...$address, ...$here];
                $top ??= count($rest);
            } elseif ($lines !== []) {
                $first = array_shift($lines);
                if ($kind === 'goods') {
                    $goods[] = $first;
                } elseif ($kind === 'pieces') {
                    // The first number is the answer, and what follows only explains it: "3 (2 red, 1 black)".
                    $sum = preg_match('/^\D{0,3}\d{1,4} ?(?:ডজন|dozen|সাইজ|size|[x\x{00D7}*])/iu', $first) === 1;
                    $pieces ??= ($sum ? null : $this->number($first)) ?? $this->pieces(mb_strtolower($first), []) ?? $this->number($first) ?? self::PIECES[mb_strtolower(trim($first, ' .'))] ?? 1;
                } elseif ($kind !== 'phone') {
                    // A dot ends the sentence, but not behind a short form like Md.
                    [$said, $more] = [...preg_split('/[,;]|(?<=\p{L}{4})\. |(?<=\S) (?=(?:আমার|আমি|বাসা|my|amar|ami(?= \S+ \S)|basa) )/iu', $first, 2) ?: [], '', ''];
                    $name ??= $this->tidy(mb_substr($said, 0, 80));
                    array_unshift($lines, ...$this->lines($more));
                }
            }
            $rest = [...$rest, ...$lines];
        }

        return [$name, $address, $goods, $pieces, $rest, $top ?? count($rest)];
    }

    /**
     * People send a form back and leave a line open. What stands below a phone number, or
     * is plainly something else, is not the answer then.
     */
    private function isLeftOpen(string $kind, string $said, string $first): bool
    {
        $own = explode(self::GONE, $said, 2)[0];
        if (trim($own, " ,;:.\n-") === '') {
            return true;
        }
        if (trim(explode("\n", $own, 2)[0]) !== '') {
            return false;
        }

        return match ($kind) {
            'name', 'called' => $this->opensAddress($first) || $this->has(self::TALK, $first) || $this->isGreeting($first) || $this->isOneOfOurs($first),
            'address' => ! $this->isAddress($first) && ($this->isGreeting($first) || $this->isOneOfOurs($first)),
            default => false,
        };
    }

    /** Goods with a number of pieces, or a product by its full name. One word could also be a person. */
    private function isOneOfOurs(string $line): bool
    {
        $line = mb_strtolower($line);
        if (! $this->names($line)) {
            return false;
        }
        [$found, $some] = $this->goods($line);
        $id = $found[0] ?? $some[0] ?? null;

        return $this->pieces($line, []) !== null || ($id !== null && count($this->shelf()[$id]['words']) > 1 && $this->inFull($id, $line));
    }

    /** A label has a sign behind it or stands at the start of a line. The word for "address" is enough anywhere. */
    private function labels(): string
    {
        $words = implode('|', array_map(fn (string $kind, string $words) => "(?<$kind>$words)", array_keys(self::LABELS), self::LABELS));

        return '/(?:(?<start>^[ *.-]*)|(?<![\p{L}\p{M}\p{N}]))(?:'.$words.')'
            .'(?:[ ]*[:=\x{0983}][ :=\x{0983}.-]*|[ ]+-[ ]*|(?(<start>)(?=\s|$)|(?(<address>)(?=\s|$)|(?(<called>)(?=\s)|(*FAIL)))))/imu';
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        return array_values(array_filter(array_map(fn (string $line) => trim($line, " ,;\n"), explode("\n", $text)), fn (string $line) => $line !== '' && $line !== self::GONE));
    }

    /**
     * The first line and those after it that still read like an address.
     *
     * @param  list<string>  $lines
     * @return array{list<string>, list<string>} the address, and the lines that are something else
     */
    private function addressFrom(array $lines): array
    {
        $address = $other = [];
        while ($lines !== [] && ($address === [] || $this->isAddress($lines[0]))) {
            foreach (explode(',', (string) array_shift($lines)) as $part) {
                if ($address !== [] && $this->isGoods($part)) {
                    $other[] = trim($part);
                } else {
                    $address[] = trim($part);
                }
            }
        }

        return [$address, [...$other, ...$lines]];
    }

    /**
     * @param  list<string>  $lines
     * @return array{list<string>, list<string>, int} the address, what is left, and how much of that stood above it
     */
    private function addressIn(array $lines): array
    {
        $top = true;
        foreach ($lines as $i => $line) {
            // The first thing somebody writes is mostly a name, and "Abdul Bari" is one.
            if ($top ? $this->opensAddress($line) : $this->isAddress($line)) {
                [$address, $after] = $this->addressFrom(array_slice($lines, $i));
                if (mb_strlen(implode(', ', $address)) >= 8) {
                    return [$address, [...array_slice($lines, 0, $i), ...$after], $i];
                }
            }
            $top = $top && $this->isGreeting($line);
        }

        return [[], $lines, count($lines)];
    }

    private function isAddress(string $line): bool
    {
        return $this->has(self::ADDRESS_WORDS, $line)
            || (Places::area($line) !== null && ! $this->isGoods($line) && ! $this->has(self::TALK.'|'.self::MONEY, $line));
    }

    private function opensAddress(string $line): bool
    {
        $strong = preg_match('/[\d,]/', $line) === 1 || count(explode(' ', $line)) > 4 ? $line : preg_replace('/(?<![\p{L}\p{M}])(?:'.self::WEAK_WORDS.')(?![\p{L}\p{M}])/iu', ' ', $line) ?? $line;

        return $this->isAddress($strong);
    }

    private function isGreeting(string $line): bool
    {
        return preg_match('/^(?:'.self::GREETING.')(?![\p{L}\p{M}])/iu', $line) === 1
            || preg_match('/^(?:(?:'.self::SPOKEN_TO.'|'.self::POLITE.'|'.self::GREETING.')(?![\p{L}\p{M}])[ .!]*)++$/iu', $line) === 1;
    }

    private function isGoods(string $part): bool
    {
        if ($this->has(self::ADDRESS_WORDS, $part)) {
            return false;
        }
        $part = mb_strtolower($part);

        // The name of a district is also the name of a famous sari.
        return $this->pieces($part, []) !== null || $this->names(Places::without($part));
    }

    /**
     * Many people send name, number and address on three lines without any label. The
     * name stands above the address. What stands below it is more likely the goods.
     *
     * @param  list<string>  $lines
     * @return array{string|null, list<string>}
     */
    private function nameIn(array $lines, int $top): array
    {
        foreach (array_slice($lines, 0, min(4, $top), true) as $i => $line) {
            if (preg_match('/^[\p{L}\p{M}\x{200C}\x{200D}. ()]{2,60}$/u', $line) === 1 && count(explode(' ', $line)) <= 6
                && ! $this->isGreeting($line) && ! $this->has(self::TALK, $line) && preg_match('/^(?:'.self::MONEY.'|(?:'.self::SPOKEN_TO.') .*)$/iu', $line) !== 1
                && ! $this->names(mb_strtolower($line))) {
                unset($lines[$i]);

                return [$this->tidy($line), array_values($lines)];
            }
        }

        return [null, $lines];
    }

    private function has(string $words, string $text): bool
    {
        return preg_match('/(?<![\p{L}\p{M}])(?:'.$words.')'.self::ENDINGS.'(?![\p{L}\p{M}])/iu', $text) === 1;
    }

    private function tidy(string $text): ?string
    {
        $text = preg_replace(['/ {2,}/', '/(?: ?, ?){2,}/', '/^[ ,.:-]+|[ ,:-]+$/'], [' ', ', ', ''], $text) ?? '';

        return $text === '' ? null : $text;
    }

    /** @param list<int> $found the product that is meant, if that is known */
    private function pieces(string $text, array $found): ?int
    {
        $text = preg_replace(self::CLOCK, ' ', $this->withoutSet($text, $found)) ?? $text;
        $text = preg_replace_callback('/(?<![\d.,\/-])(\d{1,4}) ?[x\x{00D7}*] ?(\d{1,4})(?![\d\p{L}])/u', $this->times(...), $text) ?? $text;
        if (preg_match('/(?<![\d.,\/-])(\d{1,2}|half|হাফ|আধা) ?(?:ডজন|dozen)/u', $text, $match) === 1) {
            return max(1, is_numeric($match[1]) ? (int) $match[1] * 12 : 6);
        }
        $count = '(\d{1,4})';
        $ways = [
            '/(?<![\d.,\/-])'.$count.' ?(?:(?:টা|টি|টো)'.self::NO_PIECES.'|পিস|পিছ|পিচ|pcs|pc|pieces?|(?:ta|ti)(?![a-z]))/u',
            '/(?<![\p{L}\p{M}\d])[x\x{00D7}*] ?'.$count.'(?![\d\p{L}])/u',
            '/(?<![\d.,\/-])'.$count.' ?[x\x{00D7}](?![\p{L}\d])/u',
        ];
        foreach ($ways as $way) {
            if (preg_match($way, $text, $match) === 1 && ($number = $this->number($match[1])) !== null) {
                return $number;
            }
        }
        foreach (self::PIECES as $word => $number) {
            // "Three piece" is a kind of dress. "Three pieces" is a number.
            if (preg_match('/(?<![\p{L}\p{M}])'.$word.'(?:(?:টা|টি|টো)'.self::NO_PIECES.'| পিস| pcs| pieces| piece of )/u', $text) === 1) {
                return $number;
            }
        }

        return null;
    }

    /**
     * "2 x 850" is two for 850 taka each, on whichever side the price stands. "42 x 2" is two of
     * size 42. "90 x 100" and "5 x 7" are sizes.
     *
     * @param  array<string>  $sides
     */
    private function times(array $sides): string
    {
        [$few, $many] = [min((int) $sides[1], (int) $sides[2]), max((int) $sides[1], (int) $sides[2])];

        return $few >= 1 && ($many >= 50 ? $few <= 20 : $many >= 20 && $few <= 9) ? " x $few " : ' ';
    }

    /**
     * Takes "3 piece" out once if the product itself is called "Three Piece".
     *
     * @param  list<int>  $found
     */
    private function withoutSet(string $text, array $found): string
    {
        foreach ($found as $id) {
            // Bangles that are sold as "1 dozen": two dozen are two of them.
            $dozens = match (true) {
                preg_match('/(?<!\d)(\d{1,2}) ?(?:ডজন|dozen)/u', $this->shelf()[$id]['name'], $set) === 1 => (int) $set[1],
                preg_match('/(?<!\d)(12|24|36) ?(?:pcs|pieces|পিস|পিছ|পিচ)/u', $this->shelf()[$id]['name'], $set) === 1 => intdiv((int) $set[1], 12),
                default => 0,
            };
            if ($dozens > 0 && preg_match('/\d ?(?:ডজন|dozen)/u', $text) === 1) {
                return preg_replace_callback('/(?<!\d)(\d{1,2}) ?(?:ডজন|dozen)/u', function (array $said) use ($dozens): string {
                    $times = (int) $said[1] / $dozens;

                    return is_int($times) && $times > 1 ? " x $times " : ' ';
                }, $text, 1) ?? $text;
            }
            // "Cup set 6 pcs" is what it is called, not how many are wanted.
            if (preg_match('/(?<!\d)(\d{1,3}) ?(pcs|pieces|পিস|পিছ|পিচ)/u', $this->shelf()[$id]['name'], $set) === 1) {
                $less = preg_replace("/(?<!\\d)$set[1] ?$set[2]/u", ' ', $text, 1, $times) ?? $text;
                if ($times > 0) {
                    return $less;
                }
            }
            foreach (self::SETS as $number => $words) {
                if (preg_match("/(?<![\\p{L}\\p{M}\\d])(?:$number|$words)".self::SET_PIECE.'/u', $this->shelf()[$id]['name']) !== 1) {
                    continue;
                }
                foreach ([$words, (string) $number] as $said) {
                    $less = preg_replace("/(?<![\\p{L}\\p{M}\\d])(?:$said)".self::SET_PIECE.'/u', ' ', $text, 1, $times) ?? $text;
                    if ($times > 0) {
                        return $less;
                    }
                }
            }
        }

        return $text;
    }

    private function number(string $text): ?int
    {
        $number = preg_match('/^\D{0,3}(\d{1,4})(?!\d| ?(?:ml|gm|g|gram|মিলি|গ্রাম)(?![a-z]))/iu', $text, $found) === 1 ? (int) $found[1] : 0;

        return $number >= 1 && $number <= self::MOST_PIECES ? $number : null;
    }

    /**
     * The one product whose words fit best. If several fit equally well, nobody
     * is chosen and all of them are offered.
     *
     * @return array{list<int>, list<int>}
     */
    private function goods(string $text): array
    {
        $said = $this->said($text);
        $fits = [];
        foreach ($said as $word => $yes) {
            foreach ($this->namedBy[$word] ?? [] as $id) {
                $fits[$id] = ($fits[$id] ?? 0) + 2;
            }
        }

        $best = 0;
        $ids = [];
        foreach ($fits as $id => $fit) {
            $fit += count(array_intersect_key($this->shelf()[$id]['label'], $said));
            if ($fit > $best) {
                [$best, $ids] = [$fit, []];
            }
            if ($fit === $best) {
                $ids[$this->shelf()[$id]['place']] = $id;
            }
        }
        ksort($ids);

        return count($ids) === 1 ? [array_values($ids), []] : [[], array_slice(array_values($ids), 0, 6)];
    }

    /** Whether any product has a word of this in its name. */
    private function names(string $text): bool
    {
        $said = $this->said($text);

        return array_intersect_key($said, $this->namedBy) !== [];
    }

    private function inFull(int $id, string $text): bool
    {
        return array_diff_key($this->shelf()[$id]['words'], $this->said($text)) === [];
    }

    /** @var array<int, array{product: int, place: int, name: string, words: array<string, true>, label: array<string, true>}>|null */
    private ?array $shelf = null;

    /** @var array<string, list<int>> every word of a name, with what is called so */
    private array $namedBy = [];

    /** @return array<int, array{product: int, place: int, name: string, words: array<string, true>, label: array<string, true>}> what is on sale, by its id */
    private function shelf(): array
    {
        if ($this->shelf !== null) {
            return $this->shelf;
        }
        $this->shelf = [];
        $onSale = Variant::query()->with('product:id,name')->where('active', true)
            ->whereHas('product', fn ($product) => $product->where('status', 'live'))
            ->orderByDesc('product_id')->orderBy('position')->limit(self::MOST_PRODUCTS)
            ->get(['id', 'product_id', 'option1', 'option2']);
        foreach ($onSale as $place => $variant) {
            $name = mb_strtolower(Phone::latinDigits($variant->product->name));
            $words = $this->words($name);
            $this->shelf[$variant->id] = ['product' => $variant->product_id, 'place' => (int) $place, 'name' => $name, 'words' => $words, 'label' => $this->words(mb_strtolower(Phone::latinDigits((string) $variant->label())))];
            foreach ($words as $word => $yes) {
                $this->namedBy[$word][] = $variant->id;
            }
        }

        return $this->shelf;
    }

    /**
     * The words of a text and the beginnings of them. A Bangla word may carry an ending:
     * the word for "the sari" starts with the word for "sari".
     *
     * @return array<string, true>
     */
    private function said(string $text): array
    {
        $this->shelf();
        $said = $this->words($text);
        foreach (array_keys($said) as $word) {
            for ($letters = mb_strlen((string) $word) - 1; $letters >= 3; $letters--) {
                $said[mb_substr((string) $word, 0, $letters)] = true;
            }
        }

        return $said;
    }

    /** @return array<string, true> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}\x{200C}\x{200D}]{2,40}/u', $text, $found);

        return array_fill_keys(array_slice(array_values(array_unique($found[0])), 0, 200), true);
    }
}

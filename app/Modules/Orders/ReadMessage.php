<?php

namespace App\Modules\Orders;

use App\Modules\Catalogue\Models\Variant;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Collection;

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

    private const ADDRESS_WORDS = 'বাসা|বাড়ি|বাড়ী|রোড|গ্রাম|থানা|জেলা|উপজেলা|পোস্ট|সড়ক|ব্লক|সেক্টর|ফ্ল্যাট|হাউজ|হাউস|লেন|গলি|মোড়|বাজার|পাড়া|মহল্লা|ওয়ার্ড|টাওয়ার|সদর|house|road|village|thana|district|block|sector|flat|lane|floor|upazila|ward|tower|sadar|apartment|basa|bari|para|gram|jela|zila';

    private const GREETING = 'আসসালাম|আস্সালাম|সালাম|হ্যালো|হাই|ভাইয়া|ভাই|আপু|আপা|স্যার|ম্যাম|ম্যাডাম|ধন্যবাদ|assalam|salam|slm|hello|hi|hey|dear|bhai|vai|bhaiya|apu|sir|madam|mam|thanks|thank';

    /** Somebody who asks or wants something does not write a name or an address there. */
    private const TALK = 'চাই|চাচ্ছি|লাগবে|নিব|নিবো|নেব|নেবো|দিবেন|দেবেন|দিন|দেন|দাম|কত|আছে|চার্জ|পাঠান|পাঠাবেন|কনফার্ম|chai|lagbe|nibo|nebo|diben|den|dam|koto|ache|want|need|price|charge|please|send|confirm|available|টাকা|বিকাশ|নগদ|taka|tk|bkash|nagad|rocket|trx|trxid';

    private const PIECES = [
        'এক' => 1, 'দুই' => 2, 'দু' => 2, 'তিন' => 3, 'চার' => 4, 'পাঁচ' => 5, 'ছয়' => 6, 'সাত' => 7, 'আট' => 8, 'নয়' => 9, 'দশ' => 10,
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
    ];

    /** Fifty taka and five o'clock begin like fifty pieces and five pieces. */
    private const NO_PIECES = '(?!কা|\x{09DF}|\x{09AF}\x{09BC}|র (?:পর|আগে|দিকে|মধ্যে|সম))';

    private const MOST_PIECES = 1000;

    /**
     * @return array{name: ?string, phone: ?string, other: ?string, address: ?string, area: 'dhaka'|'outside'|null, lines: list<array{id: int, pieces: int}>, maybe: list<int>}
     */
    public function __invoke(string $message): array
    {
        $text = strtr(Phone::latinDigits(mb_substr($message, 0, self::LONGEST)), ["\r" => "\n", "\u{0964}" => "\n", '|' => "\n", "\t" => ' ']);
        [$phones, $text] = $this->phones($text);
        [$name, $address, $goods, $pieces, $rest] = $this->sort($text);

        if ($address === []) {
            [$address, $rest] = $this->addressIn($rest);
        }
        if ($name === null) {
            [$name, $rest] = $this->nameIn($rest);
        }
        $address = $this->tidy(mb_substr(implode(', ', $address), 0, 300));

        $lines = $maybe = [];
        // Last of all the address is searched too: some write everything in one breath.
        foreach ([implode("\n", [...$goods, ...$rest]), Places::without((string) $address)] as $where) {
            $where = mb_strtolower($where);
            $lines = $this->each($where);
            if ($lines === []) {
                [$found, $maybe] = $this->goods($where);
                $lines = array_map(fn (int $id) => ['id' => $id, 'pieces' => $pieces ?? $this->pieces($where)], $found);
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
     * part is clear by itself. Otherwise the message is read as a whole.
     *
     * @return list<array{id: int, pieces: int}>
     */
    private function each(string $text): array
    {
        $lines = [];
        foreach (preg_split('/[,\n;+&]| আর | এবং | ar | and /u', $text) ?: [] as $part) {
            $pieces = $this->saidPieces($part);
            if ($pieces === null) {
                continue;
            }
            [$found] = $this->goods($part);
            if (count($found) !== 1 || isset($lines[$found[0]])) {
                return [];
            }
            $lines[$found[0]] = ['id' => $found[0], 'pieces' => $pieces];
        }

        return count($lines) > 1 ? array_values($lines) : [];
    }

    /** @return array{list<string>, string} the numbers, and the text without them */
    private function phones(string $text): array
    {
        $phones = [];
        $text = preg_replace_callback('/(?:(?<![\p{L}\p{M}])(?:(?:'.self::PHONE_WORDS.')[ :=\x{0983}.\/-]*){1,4})?('.self::PHONE.')/iu', function (array $found) use (&$phones): string {
            $phones[] = '+880'.substr((string) preg_replace('/\D/', '', $found[1]), -10);

            return "\n";
        }, $text) ?? $text;

        return [array_values(array_unique($phones)), $text];
    }

    /**
     * Cuts the message at the labels.
     *
     * @return array{?string, list<string>, list<string>, ?int, list<string>} name, address, goods, pieces and what is left
     */
    private function sort(string $text): array
    {
        $name = $pieces = null;
        $address = $goods = [];
        preg_match_all($this->labels(), $text, $labels, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $rest = $this->lines(substr($text, 0, $labels[0][0][1] ?? strlen($text)));

        foreach ($labels as $i => $label) {
            $from = $label[0][1] + strlen((string) $label[0][0]);
            $lines = $this->lines(substr($text, $from, ($labels[$i + 1][0][1] ?? strlen($text)) - $from));
            $kind = array_find(array_keys(self::LABELS), fn (string $one) => ($label[$one][0] ?? null) !== null);

            if ($kind === 'address' || $kind === 'part') {
                if ($kind === 'part' && $lines !== []) {
                    $lines[0] = $label['part'][0].' '.$lines[0];
                }
                [$here, $lines] = $this->addressFrom($lines);
                $address = [...$address, ...$here];
            } elseif ($lines !== []) {
                $first = array_shift($lines);
                if ($kind === 'goods') {
                    $goods[] = $first;
                } elseif ($kind === 'pieces') {
                    $pieces ??= $this->number($first) ?? $this->pieces(mb_strtolower($first));
                } elseif ($kind !== 'phone') {
                    // A dot ends the sentence, but not behind a short form like Md.
                    [$said, $more] = [...preg_split('/[,;]|(?<=\p{L}{4})\. /u', $first, 2) ?: [], '', ''];
                    $name ??= $this->tidy(mb_substr($said, 0, 80));
                    array_unshift($lines, ...$this->lines($more));
                }
            }
            $rest = [...$rest, ...$lines];
        }

        return [$name, $address, $goods, $pieces, $rest];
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
        return array_values(array_filter(array_map(fn (string $line) => trim($line, " ,;\n"), explode("\n", $text)), fn (string $line) => $line !== ''));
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
     * @return array{list<string>, list<string>}
     */
    private function addressIn(array $lines): array
    {
        foreach ($lines as $i => $line) {
            if ($this->isAddress($line)) {
                [$address, $after] = $this->addressFrom(array_slice($lines, $i));
                if (mb_strlen(implode(', ', $address)) >= 8) {
                    return [$address, [...array_slice($lines, 0, $i), ...$after]];
                }
            }
        }

        return [[], $lines];
    }

    private function isAddress(string $line): bool
    {
        return $this->has(self::ADDRESS_WORDS, $line)
            || (Places::area($line) !== null && ! $this->isGoods($line) && ! $this->has(self::TALK, $line));
    }

    private function isGoods(string $part): bool
    {
        if ($this->has(self::ADDRESS_WORDS, $part)) {
            return false;
        }
        $part = mb_strtolower($part);

        // The name of a district is also the name of a famous sari.
        return $this->saidPieces($part) !== null || $this->goods(Places::without($part)) !== [[], []];
    }

    /**
     * Many people send name, number and address on three lines without any label.
     *
     * @param  list<string>  $lines
     * @return array{string|null, list<string>}
     */
    private function nameIn(array $lines): array
    {
        foreach (array_slice($lines, 0, 4, true) as $i => $line) {
            if (preg_match('/^[\p{L}\p{M}\x{200C}\x{200D}. ()]{2,60}$/u', $line) === 1 && count(explode(' ', $line)) <= 6
                && ! $this->has(self::GREETING, $line) && ! $this->has(self::TALK, $line) && $this->goods(mb_strtolower($line)) === [[], []]) {
                unset($lines[$i]);

                return [$this->tidy($line), array_values($lines)];
            }
        }

        return [null, $lines];
    }

    /** A Bangla word may carry an ending. An English one stands alone. */
    private function has(string $words, string $text): bool
    {
        return preg_match('/(?<![\p{L}\p{M}])(?:'.$words.')(?![a-z])/iu', $text) === 1;
    }

    private function tidy(string $text): ?string
    {
        $text = preg_replace(['/ {2,}/', '/(?: ?, ?){2,}/', '/^[ ,.:-]+|[ ,:-]+$/'], [' ', ', ', ''], $text) ?? '';

        return $text === '' ? null : $text;
    }

    private function pieces(string $text): int
    {
        return $this->saidPieces($text) ?? 1;
    }

    private function saidPieces(string $text): ?int
    {
        $count = '(\d{1,4})';
        $ways = [
            '/(?<![\d.,\/-])'.$count.' ?(?:(?:টা|টি|টো)'.self::NO_PIECES.'|পিস|পিছ|পিচ|pcs|pc|pieces?|(?:ta|ti)(?![a-z]))/u',
            '/(?<![\p{L}\p{M}\d])[x\x{00D7}*] ?'.$count.'(?![\d\p{L}])/u',
            '/(?<![\d.,\/-])'.$count.' ?[x\x{00D7}](?![\p{L}\d])/u',
        ];
        foreach ($ways as $way) {
            if (preg_match($way, $text, $found) === 1 && ($number = $this->number($found[1])) !== null) {
                return $number;
            }
        }
        foreach (self::PIECES as $word => $number) {
            if (preg_match('/(?<![\p{L}\p{M}])'.$word.'(?:(?:টা|টি|টো)'.self::NO_PIECES.'| পিস| pcs| pieces?)/u', $text) === 1) {
                return $number;
            }
        }

        return null;
    }

    private function number(string $text): ?int
    {
        $number = preg_match('/^\D{0,3}(\d{1,4})(?!\d)/u', $text, $found) === 1 ? (int) $found[1] : 0;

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
        $said = $this->words($text);
        if ($said === []) {
            return [[], []];
        }

        $best = 0;
        $ids = [];
        foreach ($this->onSale() as $variant) {
            $fits = $this->fit($said, $variant->product->name);
            if ($fits === 0) {
                continue;
            }
            $fits = $fits * 2 + $this->fit($said, $variant->label());

            if ($fits > $best) {
                [$best, $ids] = [$fits, []];
            }
            if ($fits === $best) {
                $ids[] = $variant->id;
            }
        }

        return count($ids) === 1 ? [$ids, []] : [[], array_slice($ids, 0, 6)];
    }

    /** @var Collection<int, Variant>|null */
    private ?Collection $sale = null;

    /** @return Collection<int, Variant> */
    private function onSale(): Collection
    {
        return $this->sale ??= Variant::query()->with('product:id,name')->where('active', true)
            ->whereHas('product', fn ($product) => $product->where('status', 'live'))
            ->orderByDesc('product_id')->orderBy('position')->limit(self::MOST_PRODUCTS)
            ->get(['id', 'product_id', 'option1', 'option2']);
    }

    /**
     * How many words of the name were said. A Bangla word may carry an ending:
     * the word for "the sari" starts with the word for "sari".
     *
     * @param  list<string>  $said
     */
    private function fit(array $said, string $name): int
    {
        $fits = 0;
        foreach ($this->wordsOf[$name] ??= $this->words(mb_strtolower($name)) as $word) {
            foreach ($said as $one) {
                if ($one === $word || (mb_strlen($word) >= 3 && str_starts_with($one, $word))) {
                    $fits++;
                    break;
                }
            }
        }

        return $fits;
    }

    /** @var array<string, list<string>> names that were already cut into words */
    private array $wordsOf = [];

    /** @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}\x{200C}\x{200D}]{2,40}/u', $text, $found);

        return array_slice(array_values(array_unique($found[0])), 0, 200);
    }
}

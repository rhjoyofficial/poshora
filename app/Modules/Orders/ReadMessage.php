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

    private const ADDRESS_WORDS = 'বাসা|বাড়ি|বাড়ী|রোড|গ্রাম|থানা|জেলা|উপজেলা|পোস্ট|সড়ক|ব্লক|সেক্টর|ফ্ল্যাট|হাউজ|হাউস|লেন|গলি|মোড়|বাজার|house|road|village|thana|district|block|sector|flat|lane|floor|upazila';

    private const PIECES = ['এক' => 1, 'দুই' => 2, 'দু' => 2, 'তিন' => 3, 'চার' => 4, 'পাঁচ' => 5, 'ছয়' => 6, 'সাত' => 7, 'আট' => 8, 'নয়' => 9, 'দশ' => 10];

    /**
     * @return array{name: ?string, phone: ?string, address: ?string, area: 'dhaka'|'outside'|null, lines: list<array{id: int, pieces: int}>, maybe: list<int>}
     */
    public function __invoke(string $message): array
    {
        $text = Phone::latinDigits(mb_substr($message, 0, self::LONGEST));
        [$phone, $text] = $this->phone($text);
        [$name, $text] = $this->labelled($text, 'নাম|নামঃ|name', 80);
        [$address, $text] = $this->address($text);

        if ($name === null) {
            [$name, $text] = $this->firstLine($text);
        }

        [$found, $maybe] = $this->goods(mb_strtolower($text));
        $pieces = $this->pieces(mb_strtolower($text));

        return [
            'name' => $name, 'phone' => $phone, 'address' => $address,
            'area' => $address === null ? null : Places::area($address),
            'lines' => array_map(fn (int $id) => ['id' => $id, 'pieces' => $pieces], $found),
            'maybe' => $maybe,
        ];
    }

    /** @return array{string|null, string} the number, and the text without it */
    private function phone(string $text): array
    {
        if (preg_match('/(?<!\d)(?:\+?88)?[ -]?0[ -]?1[ -]?[3-9](?:[ -]?\d){8}(?!\d)/', $text, $found) !== 1) {
            return [null, $text];
        }

        return [Phone::normalise($found[0]), str_replace($found[0], "\n", $text)];
    }

    /** @return array{string|null, string} */
    private function labelled(string $text, string $words, int $longest): array
    {
        if (preg_match('/(?<![\p{L}\p{M}])(?:'.$words.')(?![\p{L}\p{M}])[ :=\x{0983}-]{0,5}([^,;|\x{0964}\n]{2,'.$longest.'})/iu', $text, $found) !== 1) {
            return [null, $text];
        }

        return [$this->tidy($found[1]), str_replace($found[0], "\n", $text)];
    }

    /** @return array{string|null, string} */
    private function address(string $text): array
    {
        // "Address:" and everything up to the end of the sentence.
        if (preg_match('/(?<![\p{L}\p{M}])(?:ঠিকানা|address)(?![\p{L}\p{M}])[ :=\x{0983}-]{0,5}([^\x{0964}\n]{5,300})/iu', $text, $found) === 1) {
            return [$this->tidy($found[1]), str_replace($found[0], "\n", $text)];
        }

        $parts = preg_split('/[\x{0964}\n]/u', $text) ?: [];
        foreach ($parts as $part) {
            $words = preg_match('/(?<![\p{L}\p{M}])(?:'.self::ADDRESS_WORDS.')/iu', $part) === 1;
            if (mb_strlen(trim($part)) >= 8 && ($words || Places::area($part) !== null)) {
                return [$this->tidy(mb_substr($part, 0, 300)), str_replace($part, "\n", $text)];
            }
        }

        return [null, $text];
    }

    /**
     * Many people send name, number and address on three lines without any label.
     *
     * @return array{string|null, string}
     */
    private function firstLine(string $text): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $text)), fn (string $line) => $line !== ''));
        $first = $lines[0] ?? '';

        return preg_match('/^[\p{L}\p{M}\x{200C}\x{200D}. ]{2,40}$/u', $first) === 1 && count(explode(' ', $first)) <= 4 && $this->goods(mb_strtolower($first)) === [[], []]
            ? [$this->tidy($first), str_replace($first, "\n", $text)]
            : [null, $text];
    }

    private function tidy(string $text): ?string
    {
        $text = preg_replace(['/ {2,}/', '/(?: ?, ?){2,}/', '/^[ ,.:-]+|[ ,:-]+$/'], [' ', ', ', ''], $text) ?? '';

        return $text === '' ? null : $text;
    }

    private function pieces(string $text): int
    {
        if (preg_match('/(?<!\d)([1-9]\d?) ?(?:টা|টি|পিস|পিছ|pcs|pc|piece)/u', $text, $found) === 1) {
            return (int) $found[1];
        }
        foreach (self::PIECES as $word => $number) {
            if (preg_match('/(?<![\p{L}\p{M}])'.$word.'(?:টা|টি|টো| পিস)/u', $text) === 1) {
                return $number;
            }
        }

        return 1;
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
        foreach ($this->words(mb_strtolower($name)) as $word) {
            foreach ($said as $one) {
                if ($one === $word || (mb_strlen($word) >= 3 && str_starts_with($one, $word))) {
                    $fits++;
                    break;
                }
            }
        }

        return $fits;
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}\x{200C}\x{200D}]{2,40}/u', $text, $found);

        return array_slice(array_values(array_unique($found[0])), 0, 200);
    }
}

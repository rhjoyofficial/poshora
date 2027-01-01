<?php

namespace App\Modules\Design;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Design\Models\Turn;
use App\Support\Money;
use App\Support\Words;

/** What the writer is told: the design, names of goods and the wish. No price, no stock, no order, no buyer. */
final class Brief
{
    private const PRODUCTS = 200;

    private const BEFORE = 6;

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private static function told(array $section): array
    {
        if (isset($section['photo'])) {
            $section['photo'] = true;
        }
        if (is_array($section['groups'] ?? null)) {
            // In taka, as the seller types them.
            $section['groups'] = array_map(fn (array $group) => ['lines' => array_map(fn (array $line) => ['price' => $line['price'] === null ? null : Money::plain($line['price'])] + $line, $group['lines'])] + $group, $section['groups']);
        }

        return $section;
    }

    /** @return array<string, mixed> */
    public static function of(Turn $turn, Design $design): array
    {
        return [
            'design' => [
                'look' => $design->look, 'colour' => $design->colour, 'headline' => $design->headline, 'intro' => $design->intro,
                'big_photo' => $design->photo !== null,
                'sections' => array_map(self::told(...), Tools::told($design->sections, (string) $turn->said)),
                'pages' => array_map(fn (array $one) => ['text' => Words::cut($one['text'], Carry::PAGE), 'cut_off' => mb_strlen($one['text']) > Carry::PAGE] + $one, $design->pages),
            ],
            'categories' => Carry::categories(),
            'products' => Product::query()->with('variants')->orderByRaw("status = 'live' desc")->orderByDesc('id')->limit(self::PRODUCTS)->get()
                ->map(fn (Product $one) => ['id' => $one->id, 'name' => mb_substr($one->name, 0, 80)] + ($one->variants->count() < 2 ? [] : [
                    'sizes' => $one->variants->map(fn (Variant $size) => ['id' => $size->id, 'name' => $size->label()])->all(),
                ]))->all(),
            'earlier_wishes' => array_values(Turn::open()->where('way', 'chat')->where('id', '<', $turn->id)->orderByDesc('id')->limit(self::BEFORE)->get()->reverse()
                ->map(fn (Turn $one) => ['said' => $one->said, 'became' => $one->state, 'changed' => array_column(array_filter($one->answer, fn (array $line) => ! str_starts_with((string) $line['say'], 'ask')), 'say')])->all()),
            'photo_came_with_it' => $turn->photo !== null,
            'the_seller_says' => $turn->said,
        ];
    }
}

<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Models\Tag;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Words;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Turns typed words into tags of the shop. A word that is new becomes one. */
final class TagNames
{
    /** On one order or one product. */
    public const MOST = 10;

    /**
     * Call it in a transaction, and before a product is locked: the design of a shop locks in that order too.
     *
     * @param  'order'|'product'  $kind
     * @param  list<string>  $names
     * @return list<int>
     */
    public static function ids(string $kind, array $names, string $field = 'names'): array
    {
        $wanted = [];
        foreach ($names as $name) {
            $name = Words::cut($name, Tag::LONGEST);
            $name === '' || $wanted[mb_strtolower($name)] ??= $name;
        }
        if ($wanted === []) {
            return [];
        }

        // One at a time for a shop, so the same new word does not come twice and nobody slips past the most.
        ShopFront::query()->lockForUpdate()->firstOrFail();
        $have = Tag::query()->where('kind', $kind)->get(['id', 'name'])->keyBy(fn (Tag $tag) => mb_strtolower($tag->name));
        $new = array_diff_key($wanted, $have->all());
        if ($have->count() + count($new) > Tag::MOST) {
            throw ValidationException::withMessages([$field => __('orders.tags_most', ['most' => Tag::MOST])]);
        }
        foreach ($new as $low => $name) {
            $have->put($low, self::make($kind, $name));
        }

        return array_values(array_unique(array_map(fn (int|string $low) => $have->get((string) $low)->id ?? 0, array_keys($wanted))));
    }

    /** The database has its own idea of small letters. Where it sees a word that is here already, that one is meant. */
    private static function make(string $kind, string $name): Tag
    {
        try {
            return DB::transaction(fn () => Tag::query()->create(['kind' => $kind, 'name' => $name]));
        } catch (UniqueConstraintViolationException) {
            return Tag::query()->where('kind', $kind)->whereRaw('lower(name) = lower(?)', [$name])->firstOrFail();
        }
    }
}

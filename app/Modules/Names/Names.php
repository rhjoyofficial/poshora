<?php

namespace App\Modules\Names;

use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Plans\Ours;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Which names we sell, and for how much. */
final class Names
{
    public function __construct(private readonly NameSeller $seller) {}

    /** Sold only if there is a seller, and a way to pay us. */
    public static function on(): bool
    {
        return config('poshora.names.driver') === 'practice' && ! app()->isProduction() && Ours::ready();
    }

    /** @return array<string, object{ending: string, first: int, later: int, most_first: int, most_later: int}&\stdClass> */
    public static function endings(): array
    {
        /** @var array<string, object{ending: string, first: int, later: int, most_first: int, most_later: int}&\stdClass> */
        return DB::table('name_endings')->orderBy('sort')->get()->keyBy('ending')->all();
    }

    /** @return array{string, string|null}|null the part before the dot, and the ending if one was typed that we sell */
    public static function read(string $typed): ?array
    {
        $word = strtolower(trim(preg_replace('#^(?:https?:)?/*(?:www\.)?#i', '', trim($typed)) ?? ''));
        $word = explode('/', $word)[0];
        [$label, $ending] = [...explode('.', $word, 2), ''];
        // People type the name of their shop, with a gap between the words.
        $label = preg_replace('/[\s_]+/', '', $label) ?? '';

        // Two hyphens at the third place mean another alphabet in disguise.
        return preg_match('/^(?!..--)[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?$/D', $label) === 1 ? [$label, isset(self::endings()[$ending]) ? $ending : null] : null;
    }

    /**
     * @return list<array{name: string, first: int, later: int, free: bool}>
     *
     * @throws NameFailed
     */
    public function look(string $label, ?string $wanted): array
    {
        $endings = self::endings();
        // The ending that was typed comes first.
        $order = $wanted === null ? array_keys($endings) : [$wanted, ...array_values(array_diff(array_keys($endings), [$wanted]))];
        $names = array_map(fn (string $ending) => "$label.$ending", $order);
        $offers = Cache::remember('names '.$label, 60, fn () => array_map(fn (Offer $one) => [$one->first, $one->later], $this->seller->look($names)));

        return array_map(function (string $ending) use ($label, $endings, $offers): array {
            [$one, $offer] = [$endings[$ending], $offers["$label.$ending"] ?? null];

            return ['name' => "$label.$ending", 'first' => $one->first, 'later' => $one->later, 'free' => $offer !== null && $offer[0] <= $one->most_first && $offer[1] <= $one->most_later];
        }, $order);
    }
}

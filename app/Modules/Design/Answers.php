<?php

namespace App\Modules\Design;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Dues;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Period;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Support\Money;
use App\Support\Words;

/**
 * Questions about the shop. The numbers come from the same classes as the pages, so an
 * answer is never another one than the page gives. The writer sees none of them.
 *
 * @phpstan-type Line array{say: string, with?: array<string, string|int>, needs?: string}
 */
final class Answers
{
    /** What can be asked, and the right it takes to hear the answer. */
    public const ABOUT = ['sales' => Permission::Reports, 'best' => Permission::Reports, 'low' => Permission::Products, 'courier' => Permission::CourierMoney, 'profit' => Permission::Costs];

    public const WHEN = ['today', 'yesterday', 'week', 'month', 'last_month'];

    private const ROWS = 5;

    public function __construct(private readonly Khata $khata, private readonly ByProduct $products, private readonly Dues $dues) {}

    /**
     * @return list<Line>
     *
     * @throws DesignRefused
     */
    public function to(mixed $about, mixed $when, Member $by): array
    {
        $needs = is_string($about) ? (self::ABOUT[$about] ?? null) : null;
        if ($needs === null) {
            throw new DesignRefused('step');
        }
        if (! $by->may($needs)) {
            throw new DesignRefused('no_right');
        }
        $when = in_array($when, self::WHEN, true) ? $when : ($about === 'profit' ? 'month' : 'today');
        $lines = match ($about) {
            'sales' => $this->sales($when), 'best' => $this->best($when), 'low' => $this->low(),
            'courier' => $this->courier(), default => $this->profit($when),
        };

        // Somebody else reads the same chat later, perhaps without this right.
        return array_map(fn (array $line) => $line + ['needs' => $needs->value], $lines);
    }

    /** @return list<Line> */
    private function sales(string $when): array
    {
        $in = self::period($when);
        $khata = $this->khata->of($in);
        $open = $khata['missing']['cost'] + $khata['missing']['charge'];
        $came = Order::query()->toBase()->where('created_at', '>=', $in->from)->where('created_at', '<', $in->to)->whereNotIn('state', ['cancelled'])
            ->selectRaw('count(*) as orders, coalesce(sum(total), 0) as total')->first();

        return [
            ['say' => 'ask.came', 'with' => ['when' => $when, 'orders' => (int) ($came->orders ?? 0), 'money' => Money::show((int) ($came->total ?? 0))]],
            ['say' => 'ask.delivered', 'with' => ['orders' => $khata['delivered'], 'money' => Money::show($khata['sales'])]],
            ...($open === 0 ? [] : [['say' => 'ask.uncounted', 'with' => ['orders' => $open]]]),
            ...($khata['back_orders'] === 0 ? [] : [['say' => 'ask.back', 'with' => ['orders' => $khata['back_orders']]]]),
        ];
    }

    /** @return list<Line> */
    private function best(string $when): array
    {
        $rows = array_filter($this->products->of(self::period($when))['products'], fn (array $row) => $row['pieces'] > 0);
        uksort($rows, fn (int $a, int $b) => [$rows[$b]['pieces'], $rows[$b]['sales'], $a] <=> [$rows[$a]['pieces'], $rows[$a]['sales'], $b]);
        $rows = array_slice($rows, 0, self::ROWS, true);
        if ($rows === []) {
            return [['say' => 'ask.nothing_sold', 'with' => ['when' => $when]]];
        }
        $names = Product::withBinned()->whereKey(array_keys($rows))->pluck('name', 'id');

        return [['say' => 'ask.best', 'with' => ['when' => $when]], ...array_map(fn (int $id) => ['say' => 'ask.best_row', 'with' => [
            'name' => (string) $names->get($id), 'pieces' => $rows[$id]['pieces'], 'money' => Money::show($rows[$id]['sales']),
        ]], array_keys($rows))];
    }

    /** @return list<Line> */
    private function low(): array
    {
        // The two lists of the product page together: under the number the seller set, and sold out.
        $low = Variant::query()->with(['product', 'level'])->where('active', true)
            ->whereHas('product', fn ($query) => $query->where('status', 'live'))
            ->whereHas('level', fn ($query) => $query->where('counted', true)
                ->whereRaw('(on_hand - held < variants.low_at or (not variants.sell_without_stock and on_hand <= held))'));
        $all = $low->clone()->count();
        if ($all === 0) {
            return [['say' => 'ask.none_low']];
        }
        $rows = $low->orderBy('product_id')->orderBy('position')->limit(self::ROWS)->get();

        return [['say' => 'ask.low', 'with' => ['count' => $all]], ...array_values($rows->map(fn (Variant $one) => ['say' => 'ask.low_row', 'with' => [
            'name' => trim("{$one->product->name} {$one->label()}"), 'pieces' => $one->free() ?? 0,
        ]])->all()), ...($all > self::ROWS ? [['say' => 'ask.more', 'with' => ['count' => $all - self::ROWS]]] : [])];
    }

    /** @return list<Line> */
    private function courier(): array
    {
        $all = array_values(array_filter($this->dues->all(), fn (array $one) => $one['parcels'] > 0));
        if ($all === []) {
            return [['say' => 'ask.none_owed']];
        }

        return array_map(fn (array $one) => ['say' => 'ask.owed', 'with' => [
            'courier' => $one['label'], 'money' => Money::show($one['owed']), 'parcels' => $one['parcels'], 'days' => $one['oldest'] ?? 0,
        ]], $all);
    }

    /** @return list<Line> */
    private function profit(string $when): array
    {
        $khata = $this->khata->of(self::period($when));
        $open = $khata['missing']['cost'] + $khata['missing']['charge'];

        return [
            ['say' => 'ask.left', 'with' => ['when' => $when, 'money' => Money::show($khata['left']), 'sales' => Money::show($khata['sales'])]],
            ...($open === 0 ? [] : [['say' => 'ask.left_open', 'with' => ['orders' => $open]]]),
        ];
    }

    private static function period(string $when): Period
    {
        $day = now('Asia/Dhaka');
        $one = fn (string $format, int $back = 0) => $day->copy()->subDays($back)->format($format);

        return match ($when) {
            'yesterday' => new Period($one('Y-m-d', 1), $one('Y-m-d', 1)),
            'week' => new Period($one('Y-m-d', 6), $one('Y-m-d')),
            'month' => Period::thisMonth(),
            'last_month' => Period::month($day->copy()->startOfMonth()->subMonth()->format('Y-m')) ?? Period::thisMonth(),
            default => new Period($one('Y-m-d'), $one('Y-m-d')),
        };
    }

    /** How people say the days. The first one that fits is taken, and there may be only one. */
    private const DAYS = [
        'yesterday' => 'গত ?কাল(?:কে|কের|ের)?|goto ?kal(?:ke|ker|er)?|yesterday(?:\'?s)?',
        'last_month' => 'গত মাস(?:ে|ের)?|goto mash?(?: ?(?:er|e))?|last month(?:\'?s)?',
        'month' => 'এই মাস(?:ে|ের)?|এ মাস(?:ে|ের)?|ei mash?(?: ?(?:er|e))?|e mash?(?: ?(?:er|e))|this month(?:\'?s)?',
        'week' => 'এই সপ্তাহ(?:ে|ের)?|গত (?:7|৭|সাত) দিন(?:ে|ের)?|ei sh?opta(?:he?|her)?|goto 7 din(?:e|er)?|this week(?:\'?s)?|(?:in )?(?:the )?last 7 days',
        'today' => 'আজ(?:কে|কের|ের)?|aj(?:ke|ker|er)?|today(?:\'?s)?',
    ];

    /** What counts as asking, and words that change nothing. */
    private const ASKS = 'কত কতো কতটা কতগুলো কয়টা কয়টি কোন কোনটা কোনটি কোনগুলো কী কি আমার আমাদের দোকানে দোকানের টাকা টাকার হলো হল হয়েছে হয় হচ্ছে আছে koto kotota kotogulo koyta kon konta kongulo ki amar amader dokane dokaner taka takar holo hoyeche hoyese hoise hoy hocche ache how much many what which is are was were the did do does have i we my our shop money er e r';

    /** Each needs one word of every group. A word that stands in none of the lists is one we do not understand. */
    private const PLAIN = [
        'profit' => [['লাভ', 'labh', 'lav', 'profit'], ['কত', 'কতো', 'কতটা', 'koto', 'kotota', 'much', 'what']],
        'courier' => [['কুরিয়ার', 'কুরিয়ারে', 'কুরিয়ারের', 'courier', 'couriers', 'kuriar', 'kuriare', 'kuriarer'], ['পাওনা', 'পাব', 'পাবো', 'বাকি', 'pabo', 'paona', 'baki', 'owe', 'owes'], ['', 'কাছে', 'থেকে', 'kache', 'theke', 'me', 'us']],
        'low' => [['স্টক', 'স্টকে', 'মাল', 'পণ্য', 'পণ্যের', 'প্রোডাক্ট', 'stock', 'mal', 'ponno', 'product', 'products', 'items'], ['কম', 'কমে', 'শেষ', 'kom', 'kome', 'shesh', 'low', 'out'], ['', 'গেছে', 'যাচ্ছে', 'হয়ে', 'gese', 'geche', 'jacche', 'hoye', 'running', 'in', 'of', 'on']],
        'best' => [['কোন', 'কোনটা', 'কোনটি', 'কোনগুলো', 'কী', 'kon', 'konta', 'kongulo', 'what', 'which', 'best', 'সবচেয়ে', 'sobcheye', 'shobcheye'], ['বেশি', 'beshi', 'best', 'most'], ['বিক্রি', 'bikri', 'sold', 'sell', 'sells', 'selling', 'seller', 'sellers'], ['', 'পণ্য', 'পণ্যটা', 'মাল', 'প্রোডাক্ট', 'জিনিস', 'ponno', 'mal', 'product', 'products', 'item', 'items']],
        'sales' => [['বিক্রি', 'বিক্রয়', 'সেল', 'বেচা', 'অর্ডার', 'bikri', 'becha', 'order', 'orders', 'sale', 'sales', 'sold', 'sell'], ['কত', 'কতো', 'কতটা', 'কতগুলো', 'কয়টা', 'কয়টি', 'koto', 'kotota', 'kotogulo', 'koyta', 'much', 'many'], ['', 'এসেছে', 'আসছে', 'এলো', 'esheche', 'asche', 'elo', 'came', 'come', 'get', 'got']],
    ];

    /** One of these turns the question into another one: who owes whom, and what is cheap and not what runs low. */
    private const NOT = [
        'courier' => ['i', 'we'],
        'low' => ['টাকা', 'টাকার', 'taka', 'takar', 'money', 'er'],
        'sales' => ['কোন', 'কোনটা', 'কোনটি', 'কোনগুলো', 'kon', 'konta', 'kongulo', 'which'],
    ];

    /**
     * A plain question is known by its words and needs no writer, so it costs nothing.
     * It has to be understood to the last word: a wish, a name of a product or a day we do
     * not know goes to the writer, because a quick wrong answer is worse than a slow one.
     *
     * @return array{string, string|null}|null what is asked, and of which days
     */
    public static function plain(string $said): ?array
    {
        $said = trim((string) preg_replace(['/[?।!.,]+/u', '/\s+/u'], ' ', mb_strtolower(Words::clean($said))));
        // "Than all", which is "most", and not "than last month".
        $said = (string) preg_replace('/(?:সব ?থেকে|sob ?theke|shob ?theke)(?![\p{L}\p{M}])/u', Words::clean('সবচেয়ে'), $said);
        // What the shop owes them is the other way round.
        if (preg_match('/\bowes?\b.*\bcourier|(?:আমার|আমাদের|দোকানের|amar|amader|dokaner) (?:কাছে|kache)/u', $said) === 1) {
            return null;
        }
        $when = null;
        foreach (self::DAYS as $day => $ways) {
            $said = (string) preg_replace('/(?<![\p{L}\p{M}\p{N}])(?:'.Words::clean($ways).')(?![\p{L}\p{M}\p{N}])/u', ' ', $said, -1, $times);
            if ($times > 1 || ($times === 1 && $when !== null)) {
                return null;
            }
            $times === 1 && $when = $day;
        }
        $words = preg_split('/\s+/u', $said, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (self::PLAIN as $about => $groups) {
            $known = array_map(Words::clean(...), [...explode(' ', self::ASKS), ...array_merge(...$groups)]);
            $has = fn (array $group): bool => $group[0] === '' || array_intersect(array_map(Words::clean(...), $group), $words) !== [];
            if (array_diff($words, $known) === [] && array_all($groups, $has) && array_intersect(array_map(Words::clean(...), self::NOT[$about] ?? []), $words) === []) {
                // What is low or owed is so now, and not of a day.
                return $when !== null && in_array($about, ['low', 'courier'], true) && $when !== 'today' ? null : [$about, $when];
            }
        }

        return null;
    }
}

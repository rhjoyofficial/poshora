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
        $came = Order::query()->toBase()->where('created_at', '>=', $in->from)->where('created_at', '<', $in->to)->whereNotIn('state', ['cancelled'])
            ->selectRaw('count(*) as orders, coalesce(sum(total), 0) as total')->first();

        return [
            ['say' => 'ask.came', 'with' => ['when' => $when, 'orders' => (int) ($came->orders ?? 0), 'money' => Money::show((int) ($came->total ?? 0))]],
            ['say' => 'ask.delivered', 'with' => ['orders' => $khata['delivered'], 'money' => Money::show($khata['sales'])]],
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
        $names = Product::query()->whereKey(array_keys($rows))->pluck('name', 'id');

        return [['say' => 'ask.best', 'with' => ['when' => $when]], ...array_map(fn (int $id) => ['say' => 'ask.best_row', 'with' => [
            'name' => (string) $names->get($id), 'pieces' => $rows[$id]['pieces'], 'money' => Money::show($rows[$id]['sales']),
        ]], array_keys($rows))];
    }

    /** @return list<Line> */
    private function low(): array
    {
        $low = Variant::query()->with(['product', 'level'])->where('active', true)->where('sell_without_stock', false)
            ->whereHas('product', fn ($query) => $query->where('status', 'live'))
            ->whereHas('level', fn ($query) => $query->where('counted', true)->whereRaw('on_hand - held < greatest(coalesce(variants.low_at, 1), 1)'));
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

    /**
     * A plain question is known by its words and needs no writer, so it costs nothing.
     *
     * @return array{string, string|null}|null what is asked, and of which days
     */
    public static function plain(string $said): ?array
    {
        $said = mb_strtolower($said);
        $has = fn (string $words): bool => preg_match("/(?<![\\p{L}\\p{M}])(?:$words)/u", $said) === 1;
        if (mb_strlen($said) > 80 || ! $has('কত|কতো|কেমন|কোন|কী কী|কি কি|koto|kemon|kon |how much|how many|what|which|show me') || $has('বদল|করো|করুন|করে দ|দাও|দিন(?![\p{L}\p{M}])|লেখ|লিখ|যোগ|সরা|bodl|koro|dao|likh|change|set |add |make|write|put |remove')) {
            return null;
        }
        $about = match (true) {
            $has('লাভ|labh|lav |profit') => 'profit',
            $has('কুরিয়ার|courier|kuriar|steadfast|pathao|redx|পাঠাও|স্টেডফাস্ট') && $has('টাকা|পাওনা|পাব|বাকি|taka|pabo|paona|baki|owe|money') => 'courier',
            $has('স্টক|মাল|stock|mal ') && $has('কম|শেষ|kom|shesh|low|out|running') => 'low',
            $has('বেশি বিক্রি|সবচেয়ে|beshi bikri|sobcheye|best|most') => 'best',
            $has('বিক্রি|বেচা|অর্ডার|bikri|becha|order|sale|sold|sell') => 'sales',
            default => null,
        };
        $when = match (true) {
            $has('গতকাল|gotokal|yesterday') => 'yesterday',
            $has('গত মাস|goto mas|last month') => 'last_month',
            $has('মাস|mas(?:e|er)|month') => 'month',
            $has('সপ্তাহ|soptah|shoptah|week|7 day|৭ দিন|7 din') => 'week',
            $has('আজ|aj|today') => 'today',
            default => null,
        };

        return $about === null ? null : [$about, $when];
    }
}

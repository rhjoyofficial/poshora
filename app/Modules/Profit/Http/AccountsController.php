<?php

namespace App\Modules\Profit\Http;

use App\Http\Controllers\Controller;
use App\Modules\Buying\Http\BuyingInput;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\History;
use App\Modules\Profit\Actions\TypeCharge;
use App\Modules\Profit\AdCosts;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Missing;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Profit\MonthFile;
use App\Modules\Profit\Period;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Typed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** What the shop really earned, for people who may see cost prices. */
final class AccountsController extends Controller
{
    private const COSTS_PER_PAGE = 40;

    public function month(Request $request, Shop $shop, Khata $khata): Response
    {
        $in = self::period($request);

        return Inertia::render('profit/month', [...self::frame($in), 'khata' => $khata->of($in)]);
    }

    public function products(Request $request, Shop $shop, ByProduct $products, Khata $khata): Response
    {
        $in = self::period($request);
        $found = $products->of($in);
        $all = Product::withBinned()->with('photos')->whereKey(array_keys($found['products']))->get()->keyBy('id');
        $rows = [];
        foreach ($found['products'] as $id => $row) {
            $product = $all->findOrFail($id);
            $rows[] = ['id' => $id, 'name' => $product->name, 'photo' => $product->photos->first()?->url(320), ...$row];
        }
        usort($rows, fn (array $a, array $b) => [$b['left'], $a['id']] <=> [$a['left'], $b['id']]);
        $month = $khata->of($in);

        return Inertia::render('profit/products', [
            ...self::frame($in), 'rows' => $rows, 'ads_left' => $found['ads_left'], 'missing' => $month['missing'],
            // How the products and the month come to the same end.
            'others' => ['damaged' => $month['damaged'], ...array_diff_key($month['costs'], ['ads' => 0])], 'left' => $month['left'],
        ]);
    }

    public function costs(Request $request, Shop $shop): Response
    {
        $in = self::period($request);
        $page = CostEntry::query()->with('product')->whereNull('undoes')->whereBetween('day', [$in->first, $in->last])
            ->orderByDesc('day')->orderByDesc('id')->simplePaginate(self::COSTS_PER_PAGE)->withQueryString();
        $undone = CostEntry::query()->whereIn('undoes', array_map(fn (CostEntry $row) => $row->id, $page->items()))->get()->keyBy('undoes');

        return Inertia::render('profit/costs', [
            ...self::frame($in), 'today' => BuyingInput::today(),
            'sum' => (int) CostEntry::query()->whereBetween('day', [$in->first, $in->last])->sum('amount') + ($campaigns = AdCosts::ofCampaigns($in)), 'campaigns' => $campaigns,
            'products' => Product::query()->where('status', 'live')->orderBy('name')->limit(500)->get(['id', 'name'])->map->only(['id', 'name']),
            'rows' => array_map(fn (CostEntry $row) => [
                ...$row->only(['id', 'day', 'kind', 'amount', 'note']), 'product' => $row->product?->name, 'by' => $row->by_name,
                'undone' => $undone->has($row->id) ? ['why' => $undone->get($row->id)?->note, 'by' => $undone->get($row->id)?->by_name] : null,
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function addCost(Request $request, Shop $shop): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'day' => ['required', 'string', 'max:10'], 'kind' => ['required', Rule::in(CostEntry::KINDS)],
            'amount' => ['required', 'string', 'max:20'], 'product' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:200'],
        ]);
        $product = $data['kind'] === 'ads' && isset($data['product']) ? Product::query()->find((int) $data['product']) : null;
        if ($data['kind'] === 'ads' && isset($data['product']) && $product === null) {
            throw ValidationException::withMessages(['product' => __('profit.product_gone')]);
        }
        $this->once($data['key'], [
            'day' => BuyingInput::day('day', $data['day']), 'kind' => $data['kind'], 'amount' => BuyingInput::money('amount', $data['amount'], mayBeZero: false),
            'product_id' => $product?->id, 'note' => $data['note'] ?? null,
        ]);

        return back()->with('note', __('profit.cost_saved'));
    }

    public function undoCost(Request $request, Shop $shop, int $cost): RedirectResponse
    {
        $why = $request->validate(['why' => ['required', 'string', 'max:200']], ['why.required' => __('buying.why_missing')])['why'];
        $first = CostEntry::query()->whereNull('undoes')->findOrFail($cost);
        // A second tap finds the counter line of the first one.
        if (! CostEntry::query()->where('undoes', $first->id)->exists()) {
            $this->once((string) Str::uuid(), [...$first->only(['day', 'kind', 'product_id']), 'amount' => -$first->amount, 'undoes' => $first->id, 'note' => $why]);
        }

        return back()->with('note', __('profit.cost_undone'));
    }

    public function missing(Request $request, Shop $shop, Missing $missing): Response
    {
        $in = self::period($request);

        return Inertia::render('profit/missing', [...self::frame($in), 'sizes' => $missing->sizes($in), 'orders' => $missing->charges($in), 'filled' => $missing->filled(), 'most' => Missing::MOST]);
    }

    /** The first cost price of a size. It also counts for what was sold before. */
    public function sizeCost(Request $request, Shop $shop, int $variant, StockBook $stock): RedirectResponse
    {
        $cost = BuyingInput::money('cost', Typed::text($request, 'cost'), mayBeZero: false);
        DB::transaction(function () use ($variant, $cost, $stock): void {
            $found = Variant::query()->with('level')->lockForUpdate()->findOrFail($variant);
            if ($found->level->cost() !== null) {
                throw ValidationException::withMessages(['cost' => __('profit.cost_there')]);
            }
            $stock->move($found->id, Kind::Cost, 0, $cost);
        });

        return back()->with('note', __('profit.cost_known'));
    }

    /** A first cost price that was typed wrong. What was sold before it counts with the right one from now on. */
    public function filledCost(Request $request, Shop $shop, int $move, StockBook $stock, Missing $missing): RedirectResponse
    {
        $cost = BuyingInput::money('cost', Typed::text($request, 'cost'), mayBeZero: false);
        $first = $missing->firstPrice($move);
        abort_if($first === null, 404);
        $stock->move($first->variant_id, Kind::Cost, 0, $cost, ref: ['cost', $first->id]);

        return back()->with('note', __('profit.cost_known'));
    }

    public function charges(Request $request, Shop $shop, TypeCharge $type): RedirectResponse
    {
        $data = $request->validate(['orders' => ['required', 'array', 'list', 'max:'.Missing::MOST], 'orders.*' => ['integer'], 'charge' => ['nullable', 'string', 'max:20']]);
        // Nothing is a real answer here: the seller brought it on foot. But it has to be said.
        $amount = trim($data['charge'] ?? '') === '' ? null : BuyingInput::money('charge', $data['charge']);
        if ($amount === null || $amount > 100_000_000) {
            throw ValidationException::withMessages(['charge' => __('products.money_wrong')]);
        }
        $done = $type(array_values(array_map(intval(...), $data['orders'])), $amount);

        return back()->with('note', __('profit.charges_saved', ['count' => $done]));
    }

    public function file(Request $request, Shop $shop, MonthFile $file): BinaryFileResponse
    {
        $in = self::period($request);
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member, 403);

        return response()->download($file->write($in, $shop->name, $member->may(Permission::Purchases)), "poshora-{$shop->slug}-".substr($in->first, 0, 7).'.xlsx')->deleteFileAfterSend();
    }

    public static function period(Request $request): Period
    {
        return Period::month(Typed::text($request, 'month')) ?? Period::thisMonth();
    }

    /** @return array{month: string, months: list<string>} the month that is shown and the last thirteen to choose from */
    public static function frame(Period $in): array
    {
        $first = now('Asia/Dhaka')->startOfMonth();
        $months = array_map(fn (int $back) => $first->copy()->subMonths($back)->format('Y-m'), range(0, 12));
        $month = substr($in->first, 0, 7);

        return ['month' => $month, 'months' => array_values(array_unique([...$months, $month]))];
    }

    /** @param array<string, mixed> $row */
    private function once(string $key, array $row): void
    {
        $same = fn (): ?CostEntry => CostEntry::query()->where('once_key', $key)->first();
        $before = $same();
        if ($before === null) {
            try {
                DB::transaction(fn () => CostEntry::query()->create([...$row, 'once_key' => $key, 'by_name' => History::person()]));

                return;
            } catch (UniqueConstraintViolationException) {
                // The same form, a moment earlier.
                $before = $same();
            }
        }
        // A counter line has no form of its own. A form that was put right in between must not vanish.
        if ($before !== null && $before->only(array_keys($row)) !== $row) {
            throw ValidationException::withMessages(['amount' => __('buying.refused.twice')]);
        }
    }
}

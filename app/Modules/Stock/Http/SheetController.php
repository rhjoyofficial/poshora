<?php

namespace App\Modules\Stock\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Actions\CloseSheet;
use App\Modules\Stock\Actions\OpenSheet;
use App\Modules\Stock\Actions\WriteCounts;
use App\Modules\Stock\Codes;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\SheetRefused;
use App\Modules\Stock\SheetSums;
use App\Support\Typed;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Counting the whole shelf with a camera or a scanner. */
final class SheetController extends Controller
{
    private const PER_PAGE = 50;

    public function index(): Response
    {
        return Inertia::render('stock/sheets', [
            'open' => Sheet::query()->where('state', 'open')->first()?->only(['id', 'category', 'by_name']),
            'categories' => Category::query()->orderBy('position')->orderBy('id')->get(['id', 'name']),
            'sheets' => Sheet::query()->where('state', 'closed')->orderByDesc('id')->limit(30)->withCount(['counts as sizes' => fn ($counts) => $counts->where('off', false)->selectRaw('count(distinct variant_id)')])->get()
                ->map(fn (Sheet $sheet) => ['id' => $sheet->id, 'category' => $sheet->category, 'by' => $sheet->by_name, 'at' => $sheet->ended_at?->toIso8601String(), 'sizes' => (int) $sheet->getAttribute('sizes')]),
        ]);
    }

    public function store(Request $request, Shop $shop, OpenSheet $open): RedirectResponse
    {
        $data = $request->validate(['category' => ['nullable', 'integer', 'min:1']]);
        try {
            $sheet = $open(isset($data['category']) ? (int) $data['category'] : null, (int) $request->user()?->getAuthIdentifier());
        } catch (SheetRefused) {
            // Somebody was a moment earlier: count together.
            $sheet = Sheet::query()->where('state', 'open')->firstOrFail();
        }

        return redirect()->route('sheets.show', [$shop, $sheet->id]);
    }

    /** The page with the camera. What this phone has counted, it knows itself. */
    public function show(Shop $shop, int $sheet): Response|RedirectResponse
    {
        $found = Sheet::query()->findOrFail($sheet);
        if ($found->state !== 'open') {
            return redirect()->route('sheets.review', [$shop, $found->id]);
        }

        $sums = SheetSums::of($found);

        return Inertia::render('stock/scan', ['sheet' => $found->only(['id', 'category']), 'done' => count($sums), 'sums' => (object) array_map(fn (array $sum) => $sum['found'], $sums), 'all' => $found->sizes()->count()]);
    }

    public function code(Request $request, Shop $shop, int $sheet): JsonResponse
    {
        $row = Sheet::query()->findOrFail($sheet);
        $found = Codes::find(Typed::text($request, 'c'));

        return match (true) {
            $found === null => response()->json(['message' => __('stock.code_unknown')], 404),
            ! $row->sizes()->whereKey($found->id)->exists() => response()->json(['message' => __('stock.code_elsewhere', ['name' => $found->product->name, 'category' => (string) $row->category])], 422),
            default => response()->json(self::size($found)),
        };
    }

    public function write(Request $request, Shop $shop, int $sheet, WriteCounts $write): JsonResponse
    {
        $data = $request->validate([
            'hand' => ['required', 'uuid'], 'found' => ['required', 'array', 'min:1', 'max:200'],
            'found.*.id' => ['required', 'integer', 'min:1', 'distinct'], 'found.*.pieces' => ['required', 'integer', 'between:0,1000000'], 'found.*.typed' => ['nullable', 'uuid'],
        ]);
        $row = Sheet::query()->findOrFail($sheet);
        [$found, $typed] = [[], []];
        foreach ($data['found'] as $one) {
            $found[(int) $one['id']] = (int) $one['pieces'];
            if (isset($one['typed'])) {
                $typed[(int) $one['id']] = (string) $one['typed'];
            }
        }
        abort_unless(Variant::query()->whereKey(array_keys($found))->count() === count($found), 404);

        try {
            $left = $write($row, $data['hand'], $found, $typed);
        } catch (SheetRefused $e) {
            return response()->json(['message' => __("stock.refused.$e->reason")], 409);
        }
        $sums = array_intersect_key(SheetSums::of($row), $found);

        return response()->json(['all' => array_map(fn (int $id, array $sum) => ['id' => $id, 'pieces' => $sum['found']], array_keys($sums), $sums), 'left' => array_map(fn (int $id, int $pieces) => ['id' => $id, 'pieces' => $pieces], array_keys($left), $left)]);
    }

    /** Everything that was found, the differences first, before it goes into the book. */
    public function review(Request $request, Shop $shop, int $sheet): Response
    {
        $found = Sheet::query()->findOrFail($sheet);
        $sums = SheetSums::of($found);
        $gaps = array_map(fn (array $sum) => $sum['found'] - $sum['book'], $sums);
        $missing = $found->state === 'open' ? $found->sizes()->whereNotIn('id', array_keys($sums))->count() : 0;
        $costs = $this->costs($request);

        // The largest differences first: those are looked at again.
        $order = array_keys($sums);
        usort($order, fn (int $a, int $b) => [abs($gaps[$b]), $a] <=> [abs($gaps[$a]), $b]);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $ids = array_slice($order, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $sizes = Variant::query()->with(['level', 'product.photos'])->whereKey($ids)->get()->keyBy('id');
        $pages = new LengthAwarePaginator($ids, count($order), self::PER_PAGE, $page, ['path' => $request->url()]);

        return Inertia::render('stock/review', [
            'sheet' => [...$found->only(['id', 'category', 'state']), 'by' => $found->by_name, 'at' => ($found->ended_at ?? $found->created_at)->toIso8601String()],
            'seen' => SheetSums::sign($sums), 'missing' => $missing, 'sizes' => count($sums),
            'more' => array_sum(array_filter($gaps, fn (int $gap) => $gap > 0)), 'fewer' => -array_sum(array_filter($gaps, fn (int $gap) => $gap < 0)),
            ...($costs && $found->state === 'open' ? ['worth' => self::worth($gaps)] : []),
            'rows' => array_values(array_filter(array_map(fn (int $id) => ($size = $sizes->get($id)) === null ? null : [
                ...self::size($size), 'found' => $sums[$id]['found'], 'book' => $sums[$id]['book'], 'first' => ! $size->level->counted,
            ], $ids))),
            'before' => $pages->previousPageUrl(), 'after' => $pages->nextPageUrl(),
        ]);
    }

    public function change(Request $request, Shop $shop, int $sheet, int $variant, WriteCounts $write): RedirectResponse
    {
        $data = $request->validate(['pieces' => ['nullable', 'string', 'max:12']]);
        $typed = $data['pieces'] ?? null;
        $pieces = $typed === null ? null : ProductForm::pieces($typed) ?? throw ValidationException::withMessages(['pieces' => __('products.pieces_wrong')]);
        $row = Sheet::query()->findOrFail($sheet);

        // One that stands on the sheet can be put right or taken off, also when it went out of use meanwhile.
        abort_unless($row->sizes()->whereKey($variant)->exists() || $row->counts()->where('variant_id', $variant)->exists(), 404);

        $this->try(fn () => $write->instead($row, (string) str()->uuid(), $variant, $pieces), 'pieces');

        return back();
    }

    /** "The rest is not there." Said by a person, never assumed. */
    public function rest(Shop $shop, int $sheet, WriteCounts $write): RedirectResponse
    {
        $row = Sheet::query()->findOrFail($sheet);

        $this->try(fn () => $write->nothingElse($row, (string) str()->uuid()), 'sheet');

        return back();
    }

    public function close(Request $request, Shop $shop, int $sheet, CloseSheet $close): RedirectResponse
    {
        $data = $request->validate(['seen' => ['required', 'string', 'max:40'], 'why' => ['required', Rule::in(['damaged', 'lost', 'corrected'])]], ['why.required' => __('products.why_missing')]);
        $changed = 0;
        $this->try(function () use ($close, $sheet, $data, &$changed): void {
            $changed = $close($sheet, Kind::from($data['why']), $data['seen']);
        }, 'sheet');

        return redirect()->route('stock', $shop)->with('note', __($changed === 0 ? 'stock.closed_same' : 'stock.closed', ['count' => $changed]));
    }

    public function leave(Shop $shop, int $sheet, CloseSheet $close): RedirectResponse
    {
        $this->try(fn () => $close->leave($sheet), 'sheet');

        return redirect()->route('sheets', $shop)->with('note', __('stock.left'));
    }

    /** The code of one size: read by a camera or typed. */
    public function give(Request $request, Shop $shop, int $variant): RedirectResponse
    {
        $data = $request->validate(['barcode' => ['nullable', 'string', 'max:48', 'regex:'.Codes::SHAPE]], ['barcode.regex' => __('stock.code_shape')]);
        $found = Variant::query()->where('active', true)->findOrFail($variant);
        if (! Codes::give($found, $data['barcode'] ?? null)) {
            throw ValidationException::withMessages(['barcode' => __('stock.code_taken')]);
        }

        return back();
    }

    /** Small stickers for one size, as many as there are pieces if nobody says otherwise. */
    public function labels(Request $request, Shop $shop, int $variant): View
    {
        $found = Variant::query()->with(['product', 'level'])->where('active', true)->findOrFail($variant);
        $typed = Typed::text($request, 'count');
        $many = $typed === '' ? max(1, $found->level->on_hand) : ProductForm::pieces($typed) ?? 1;

        return view('print.codes', ['size' => $found, 'code' => Codes::own($found), 'many' => min(200, max(1, $many)), 'back' => route('stock.show', [$shop, $found->id])]);
    }

    private function try(\Closure $work, string $field): void
    {
        try {
            $work();
        } catch (SheetRefused $e) {
            $name = $e->variantId === null ? '' : Variant::query()->with('product')->find($e->variantId);
            throw ValidationException::withMessages([$field => __("stock.refused.$e->reason", ['name' => $name instanceof Variant ? implode(', ', array_filter([$name->product->name, $name->label()])) : '', 'most' => WriteCounts::MOST])]);
        }
    }

    private function costs(Request $request): bool
    {
        $seat = $request->attributes->get('member');

        return $seat instanceof Member && $seat->may(Permission::Costs);
    }

    /**
     * @param  array<int, int>  $gaps
     * @return array{amount: int, unknown: int} what the differences are worth, in poisha
     */
    private static function worth(array $gaps): array
    {
        $gaps = array_filter($gaps);
        $amount = 0;
        $unknown = 0;
        foreach (Variant::query()->with('level')->whereKey(array_keys($gaps))->get() as $size) {
            $cost = $size->level->cost();
            $cost === null ? $unknown++ : $amount += $cost * $gaps[$size->id];
        }

        return ['amount' => $amount, 'unknown' => $unknown];
    }

    /** @return array{id: int, name: string, label: string, photo: string|null, code: string|null, held: int} */
    private static function size(Variant $size): array
    {
        return ['id' => $size->id, 'name' => $size->product->name, 'label' => $size->label(), 'photo' => $size->product->photos->first()?->url(320), 'code' => $size->barcode ?? $size->sku, 'held' => $size->level->held];
    }
}

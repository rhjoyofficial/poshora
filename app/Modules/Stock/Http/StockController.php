<?php

namespace App\Modules\Stock\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Help\LookIn;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Actions\WriteCounts;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Move;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\SheetRefused;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class StockController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $search = ProductController::searched($request);
        $like = LookIn::like($search);

        $page = $this->variants()
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('sku', 'ilike', $like)
                ->orWhereHas('product', fn (Builder $p) => $p->where('name', 'ilike', $like))))
            ->orderByDesc('product_id')->orderBy('position')->orderBy('id')
            ->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('stock/index', [
            'search' => $search,
            'variants' => array_map($this->line(...), $page->items()),
            'before' => $page->previousPageUrl(),
            'after' => $page->nextPageUrl(),
        ]);
    }

    public function show(Request $request, Shop $shop, int $variant): Response
    {
        $found = $this->variants()->findOrFail($variant);
        $seat = $request->attributes->get('member');
        $costs = $seat instanceof Member && $seat->may(Permission::Costs);

        $moves = Move::query()->where('variant_id', $found->id)
            ->when(! $costs, fn (Builder $q) => $q->where('kind', '<>', Kind::Cost->value))
            ->orderByDesc('id')->simplePaginate(self::PER_PAGE);

        return Inertia::render('stock/variant', [
            'variant' => [...$this->line($found), 'low_at' => $found->low_at, 'barcode' => $found->barcode, 'photo' => $found->product->photos->first()?->url(1200)],
            'moves' => array_map(fn (Move $m) => [
                'id' => $m->id, 'at' => $m->created_at->toIso8601String(), 'kind' => $m->kind, 'change' => $m->change,
                'left' => $m->left_after, 'by' => $m->by_name, 'note' => $m->note, 'counted' => $m->seen !== null,
                ...($costs ? ['cost' => $m->unit_cost] : []),
            ], $moves->items()),
            'before' => $moves->previousPageUrl(),
            'after' => $moves->nextPageUrl(),
        ]);
    }

    /** One variant at a time, in a fixed order, so a person can stop and go on later. */
    public function count(Request $request, Shop $shop): Response|RedirectResponse
    {
        $after = max(0, $request->integer('after'));
        $only = $request->integer('only');

        $next = $only > 0
            ? $this->variants()->findOrFail($only)
            : $this->variants()->where('id', '>', $after)->orderBy('id')->first();

        if ($next === null) {
            $left = $this->variants()->whereHas('level', fn (Builder $q) => $q->where('counted', false))->count();

            return redirect()->route('stock', $shop)
                ->with('note', $left === 0 ? __('products.count_done') : __('products.count_left', ['count' => $left]));
        }

        return Inertia::render('stock/count', [
            'variant' => [...$this->line($next), 'photo' => $next->product->photos->first()?->url(1200)],
            'place' => $only > 0 ? null : $this->variants()->where('id', '<=', $next->id)->count(),
            'total' => $only > 0 ? null : $this->variants()->count(),
        ]);
    }

    public function saveCount(Request $request, Shop $shop, int $variant, StockBook $book, WriteCounts $write): RedirectResponse
    {
        $data = $request->validate([
            'found' => ['required', 'string', 'max:12'],
            'seen' => ['required', 'integer', 'min:-1000000', 'max:1000000'],
            'why' => ['nullable', Rule::in(['damaged', 'lost', 'corrected'])],
            'one' => ['boolean'],
        ]);
        $found = ProductForm::pieces($data['found']) ?? throw ValidationException::withMessages(['found' => __('products.pieces_wrong')]);
        $row = $this->variants()->findOrFail($variant);
        $seen = (int) $data['seen'];

        if ($found < $seen && ! isset($data['why'])) {
            throw ValidationException::withMessages(['why' => __('products.why_missing')]);
        }

        try {
            DB::transaction(function () use ($book, $write, $row, $seen, $found, $data): void {
                // A count of the whole shelf that is going on takes the same number, or it would put the same difference right once more.
                $sheet = Sheet::query()->where('state', 'open')->sharedLock()->first();
                $book->count($row->id, $seen, $found, Kind::from($data['why'] ?? 'corrected'));
                if ($sheet !== null && ($sheet->sizes()->whereKey($row->id)->exists() || $sheet->counts()->where('variant_id', $row->id)->exists())) {
                    $write->instead($sheet, (string) str()->uuid(), $row->id, $found);
                }
            }, 3);
        } catch (SheetRefused $e) {
            throw ValidationException::withMessages(['found' => __("stock.refused.$e->reason", ['most' => WriteCounts::MOST])]);
        } catch (StockRefused) {
            throw ValidationException::withMessages(['found' => __('products.count_changed')]);
        }

        return $request->boolean('one')
            ? redirect()->route('stock.show', [$shop, $row->id])
            : redirect()->route('stock.count', ['shop' => $shop, 'after' => $row->id]);
    }

    public function warnAt(Request $request, Shop $shop, int $variant, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['low_at' => ['nullable', 'string', 'max:12']]);
        $typed = $data['low_at'] ?? null;
        $level = $typed === null ? 0 : ProductForm::pieces($typed);

        if ($level === null) {
            throw ValidationException::withMessages(['low_at' => __('products.pieces_wrong')]);
        }

        $row = $this->variants()->findOrFail($variant);
        $before = $row->low_at;
        $row->update(['low_at' => $level === 0 ? null : $level]);

        if ($before !== $row->low_at) {
            $audit->write('stock.low_changed', $row, ['low_at' => $before], ['low_at' => $row->low_at, 'name' => trim("{$row->product->name} {$row->label()}")]);
        }

        return back();
    }

    /** @return Builder<Variant> */
    private function variants(): Builder
    {
        return Variant::query()->with(['level', 'product.photos'])->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at'));
    }

    /** @return array<string, mixed> */
    private function line(Variant $variant): array
    {
        return [
            'id' => $variant->id,
            'product_id' => $variant->product_id,
            'name' => $variant->product->name,
            'label' => $variant->label(),
            'sku' => $variant->sku,
            'photo' => $variant->product->photos->first()?->url(320),
            'on_hand' => $variant->level->on_hand,
            'held' => $variant->level->held,
            'counted' => $variant->level->counted,
            'low' => $variant->level->counted && $variant->low_at !== null && $variant->level->free() < $variant->low_at,
        ];
    }
}

<?php

namespace App\Modules\Buying\Http;

use App\Http\Controllers\Controller;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Buying\Actions\SendBack;
use App\Modules\Buying\Actions\UndoPurchase;
use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\PurchaseLine;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\SentBack;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Help\LookIn;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class PurchaseController extends Controller
{
    private const PER_PAGE = 30;

    private const MOST_LINES = 50;

    public function index(Request $request, Shop $shop): Response
    {
        $search = ProductController::searched($request);
        $like = LookIn::like($search);

        $page = Purchase::query()->with(['supplier', 'lines'])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any->where('bill', 'ilike', $like)
                ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'ilike', $like))
                ->orWhereHas('lines', fn (Builder $line) => $line->where('name', 'ilike', $like))))
            ->orderByDesc('day')->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('buying/index', [
            'search' => $search,
            'due' => (int) Supplier::query()->where('due', '>', 0)->sum('due'),
            'rows' => array_map(fn (Purchase $row) => [
                'id' => $row->id, 'day' => $row->day, 'supplier' => $row->supplier?->name, 'total' => $row->total(), 'undone' => $row->undone_at !== null,
                'goods' => $row->lines->take(3)->map(fn (PurchaseLine $line) => $line->name)->unique()->values(), 'pieces' => $row->lines->sum('quantity'),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function create(Request $request, Shop $shop): Response
    {
        $lines = $this->variants()->where('active', true)->whereKey($request->integer('variant'))->get();
        $costs = self::mayCosts($request);

        return Inertia::render('buying/form', [
            'today' => BuyingInput::today(), 'lines' => $lines->map(fn (Variant $variant) => self::good($variant, $costs))->values(),
            'suppliers' => Supplier::query()->orderBy('name')->limit(500)->get(['id', 'name', 'due'])->map->only(['id', 'name', 'due']),
            'supplier' => $request->integer('supplier') ?: null,
        ]);
    }

    /** Every size of this shop, also of products that are not in the shop window yet. */
    public function goods(Request $request): JsonResponse
    {
        $like = '%'.addcslashes(ProductController::searched($request), '%_\\').'%';
        $costs = self::mayCosts($request);

        return response()->json($this->variants()->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at'))
            ->where(fn (Builder $either) => $either->where('sku', 'ilike', $like)
                ->orWhereRaw("concat_ws(' ', (select p.name from products p where p.id = variants.product_id), option1, option2) ilike ?", [$like]))
            ->orderByDesc('product_id')->orderBy('position')->limit(20)->get()->map(fn (Variant $variant) => self::good($variant, $costs)));
    }

    public function store(Request $request, Shop $shop, Buy $buy): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'day' => ['required', 'string', 'max:10'], 'supplier' => ['nullable', 'integer'], 'is_new' => ['boolean'], 'new_supplier' => ['nullable', 'required_if_accepted:is_new', 'string', 'max:80'],
            'transport' => ['nullable', 'string', 'max:20'], 'paid' => ['nullable', 'string', 'max:20'], 'how' => ['nullable', Rule::in(BuyingInput::WAYS)],
            'bill' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:200'],
            'lines' => ['required', 'array', 'list', 'max:'.self::MOST_LINES], 'lines.*.id' => ['required', 'integer', 'distinct'],
            'lines.*.pieces' => ['required', 'integer', 'between:1,1000000'], 'lines.*.amount' => ['required', 'string', 'max:20'],
        ], ['lines.required' => __('buying.no_goods'), 'new_supplier.required_if_accepted' => __('buying.supplier_name')], ['lines.*.pieces' => __('ui.buying.pieces'), 'lines.*.amount' => __('ui.buying.for_all')]);

        $lines = [];
        foreach ($data['lines'] as $i => $line) {
            $lines[(int) $line['id']] = ['quantity' => (int) $line['pieces'], 'amount' => BuyingInput::money("lines.$i.amount", $line['amount'], mayBeZero: false)];
        }
        $sum = array_sum(array_column($lines, 'amount'));
        $transport = BuyingInput::money('transport', $data['transport'] ?? null);
        if ($sum + $transport > Money::MOST) {
            throw ValidationException::withMessages(['lines' => __('products.money_wrong')]);
        }
        $day = BuyingInput::day('day', $data['day']);
        $known = $this->variants()->where('active', true)->whereKey(array_keys($lines))->pluck('id')->all();
        if (count($known) !== count($lines)) {
            throw ValidationException::withMessages(['lines' => __('buying.goods_gone')]);
        }

        // A new supplier comes with the purchase or not at all.
        $write = fn (): Purchase => DB::transaction(function () use ($data, $lines, $sum, $transport, $day, $buy): Purchase {
            $supplier = $this->supplier($data['supplier'] ?? null, trim($data['new_supplier'] ?? ''));
            // The market gives nothing on credit, so there nothing is asked.
            $paid = $supplier === null ? $sum + $transport : BuyingInput::money('paid', $data['paid'] ?? null);
            if ($paid > 0 && ! isset($data['how'])) {
                throw ValidationException::withMessages(['how' => __('buying.how_missing')]);
            }

            return $buy([
                'day' => $day, 'supplier_id' => $supplier?->id, 'transport' => $transport, 'paid' => $paid,
                'how' => $data['how'] ?? null, 'bill' => $data['bill'] ?? null, 'note' => $data['note'] ?? null,
            ], $lines, $data['key']);
        }, 3);
        try {
            try {
                $made = $write();
            } catch (UniqueConstraintViolationException) {
                // The same form at the same moment, or somebody just wrote this supplier. Both are there now.
                $made = $write();
            }
        } catch (BuyingRefused $e) {
            throw ValidationException::withMessages([$e->reason === 'twice' ? 'key' : 'paid' => BuyingInput::why($e)]);
        }

        return redirect()->route('purchases.show', [$shop, $made->id])->with('note', __('buying.saved'));
    }

    public function show(Shop $shop, int $purchase): Response
    {
        $found = Purchase::query()->with(['supplier', 'lines'])->findOrFail($purchase);
        $gone = $found->undone_at === null ? SentBack::of($found) : [];
        $photos = $this->variants()->whereKey($found->lines->pluck('variant_id'))->get()->keyBy('id');

        return Inertia::render('buying/one', ['purchase' => [
            ...$found->only(['id', 'day', 'goods', 'transport', 'paid', 'how', 'bill', 'note', 'undone_why', 'undone_by']),
            'total' => $found->total(), 'by' => $found->by_name, 'at' => $found->created_at->toIso8601String(), 'undone_at' => $found->undone_at?->toIso8601String(),
            'supplier' => $found->supplier?->only(['id', 'name', 'due']), 'gone' => array_sum(array_column($gone, 'pieces')), 'gone_amount' => array_sum(array_column($gone, 'amount')),
            'lines' => $found->lines->map(fn (PurchaseLine $line) => [
                'id' => $line->variant_id, 'name' => $line->name, 'label' => $line->label, 'pieces' => $line->quantity, 'amount' => $line->amount, 'share' => $line->share,
                'gone' => $gone[$line->variant_id]['pieces'] ?? 0, 'photo' => $photos->get($line->variant_id)?->product->photos->first()?->url(320),
            ]),
        ], 'today' => BuyingInput::today()]);
    }

    public function undo(Request $request, Shop $shop, int $purchase, UndoPurchase $undo): RedirectResponse
    {
        $why = $request->validate(['why' => ['required', 'string', 'max:200']], ['why.required' => __('buying.why_missing')])['why'];

        try {
            $undo($purchase, $why);
        } catch (BuyingRefused $e) {
            throw ValidationException::withMessages(['why' => BuyingInput::why($e)]);
        }

        return redirect()->route('purchases.show', [$shop, $purchase])->with('note', __('buying.undone'));
    }

    public function back(Request $request, Shop $shop, int $purchase, SendBack $send): RedirectResponse
    {
        $data = $request->validate([
            'seen' => ['required', 'integer', 'min:0'], 'day' => ['required', 'string', 'max:10'],
            'pieces' => ['required', 'array', 'max:'.self::MOST_LINES], 'pieces.*' => ['nullable', 'integer', 'between:0,1000000'],
        ], attributes: ['pieces.*' => __('ui.buying.pieces')]);
        $pieces = array_filter(array_map(intval(...), array_filter($data['pieces'], is_int(...), ARRAY_FILTER_USE_KEY)));
        if ($pieces === []) {
            throw ValidationException::withMessages(['pieces' => __('buying.nothing_back')]);
        }

        try {
            $send($purchase, $pieces, (int) $data['seen'], BuyingInput::day('day', $data['day']));
        } catch (BuyingRefused $e) {
            throw ValidationException::withMessages([$e->reason === 'early' ? 'day' : 'pieces' => BuyingInput::why($e)]);
        }

        return redirect()->route('purchases.show', [$shop, $purchase])->with('note', __('buying.sent_back'));
    }

    private function supplier(mixed $id, string $new): ?Supplier
    {
        if ($new !== '') {
            // The same name again is the same person.
            return Supplier::query()->whereRaw('lower(name) = lower(?)', [$new])->first() ?? Supplier::query()->create(['name' => $new]);
        }
        if ($id === null) {
            return null;
        }

        return Supplier::query()->find((int) $id) ?? throw ValidationException::withMessages(['supplier' => __('buying.supplier_gone')]);
    }

    /** @return Builder<Variant> */
    private function variants(): Builder
    {
        return Variant::query()->with(['product.photos', 'level']);
    }

    /** Who may buy sees the bills. What a piece costs on average is told only to those who may see costs. */
    private static function mayCosts(Request $request): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->may(Permission::Costs);
    }

    /** @return array{id: int, name: string, label: string, photo: string|null, free: int|null, cost: int|null} */
    private static function good(Variant $variant, bool $costs): array
    {
        return [
            'id' => $variant->id, 'name' => $variant->product->name, 'label' => $variant->label(), 'photo' => $variant->product->photos->first()?->url(320),
            'free' => $variant->level->on_hand, 'cost' => $costs ? $variant->level->cost() : null,
        ];
    }
}

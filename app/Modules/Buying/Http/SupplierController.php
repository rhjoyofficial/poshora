<?php

namespace App\Modules\Buying\Http;

use App\Http\Controllers\Controller;
use App\Modules\Buying\Actions\SupplierMoney;
use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Help\LookIn;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use App\Support\Stamp;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SupplierController extends Controller
{
    private const PER_PAGE = 30;

    private const FIELDS = ['name', 'phone', 'note'];

    public function index(Request $request, Shop $shop): Response
    {
        $search = ProductController::searched($request);
        $like = '%'.addcslashes($search, '%_\\').'%';
        $page = Supplier::query()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any->where('name', 'ilike', $like)->when(! LookIn::runs(), fn (Builder $or) => $or->orWhere('phone', 'like', $like))))
            // Whom the shop owes most comes first.
            ->orderByDesc('due')->orderBy('name')->orderBy('id')->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('buying/suppliers', [
            'search' => $search, 'due' => (int) Supplier::query()->where('due', '>', 0)->sum('due'),
            'rows' => array_map(fn (Supplier $row) => ['id' => $row->id, 'name' => $row->name, 'phone' => Phone::local($row->phone), 'due' => $row->due], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function show(Shop $shop, int $supplier): Response
    {
        $found = Supplier::query()->findOrFail($supplier);
        $page = SupplierMove::query()->where('supplier_id', $found->id)->orderByDesc('id')->simplePaginate(self::PER_PAGE);

        return Inertia::render('buying/supplier', [
            'supplier' => ['id' => $found->id, 'name' => $found->name, 'phone' => Phone::local($found->phone), 'note' => $found->note, 'due' => $found->due, 'seen' => Stamp::of($found, self::FIELDS)],
            'moves' => array_map(fn (SupplierMove $move) => [
                ...$move->only(['id', 'kind', 'amount', 'day', 'how', 'note', 'purchase_id']), 'after' => $move->due_after, 'by' => $move->by_name,
            ], $page->items()),
            'today' => BuyingInput::today(),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function store(Request $request, Shop $shop): RedirectResponse
    {
        $made = $this->once(fn () => Supplier::query()->create($this->read($request)));

        return redirect()->route('suppliers.show', [$shop, $made->id])->with('note', __('products.saved', ['name' => $made->name]));
    }

    public function update(Request $request, Shop $shop, int $supplier, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);
        $saved = $this->once(function () use ($request, $supplier, $new, $audit): Supplier {
            $found = Supplier::query()->lockForUpdate()->findOrFail($supplier);
            Stamp::check($found, self::FIELDS, $request->input('seen'));
            $before = $found->only(self::FIELDS);
            $found->fill($new);
            if ($found->isDirty()) {
                $found->save();
                $audit->write('supplier.changed', $found, $before, $found->only(self::FIELDS));
            }

            return $found;
        });

        return redirect()->route('suppliers.show', [$shop, $saved->id])->with('note', __('products.saved', ['name' => $saved->name]));
    }

    /** A payment, what was owed from before, or a due that was wrong. */
    public function money(Request $request, Shop $shop, int $supplier, SupplierMoney $money): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['payment', 'opening', 'corrected'])], 'amount' => ['required', 'string', 'max:20'], 'less' => ['boolean'],
            'day' => ['required', 'string', 'max:10'], 'how' => ['nullable', 'required_if:kind,payment', Rule::in(BuyingInput::WAYS)],
            'note' => ['nullable', 'required_if:kind,corrected', 'string', 'max:200'], 'key' => ['required', 'uuid'],
        ], ['how.required_if' => __('buying.how_missing'), 'note.required_if' => __('buying.why_missing')]);
        $found = Supplier::query()->findOrFail($supplier);
        $amount = BuyingInput::money('amount', $data['amount'], mayBeZero: false);

        try {
            $money($found, $data['kind'], $data['kind'] === 'payment' || $request->boolean('less') ? -$amount : $amount,
                BuyingInput::day('day', $data['day']), $data['how'] ?? null, $data['note'] ?? null, $data['key']);
        } catch (BuyingRefused $e) {
            throw ValidationException::withMessages(['amount' => BuyingInput::why($e)]);
        }

        return redirect()->route('suppliers.show', [$shop, $found->id])->with('note', __($data['kind'] === 'payment' ? 'buying.paid' : 'buying.due_saved'));
    }

    /** @return array{name: string, phone: string|null, note: string|null} */
    private function read(Request $request): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:200']], attributes: ['name' => __('ui.buying.supplier_name')]);
        $phone = isset($data['phone']) ? Phone::normalise($data['phone']) : null;
        if (isset($data['phone']) && $phone === null) {
            throw ValidationException::withMessages(['phone' => __('auth.phone_wrong')]);
        }

        return ['name' => trim($data['name']), 'phone' => $phone, 'note' => $data['note'] ?? null];
    }

    /** @param Closure(): Supplier $save */
    private function once(Closure $save): Supplier
    {
        try {
            return DB::transaction($save);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('buying.name_taken')]);
        }
    }
}

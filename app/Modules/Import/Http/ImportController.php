<?php

namespace App\Modules\Import\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Import\Actions\ChangeRow;
use App\Modules\Import\Actions\StartImport;
use App\Modules\Import\Jobs\BringRows;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Import\Sources\Sheet;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\StrangerSite;
use App\Support\Typed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Plain;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ImportController extends Controller
{
    private const TABS = ['look', 'fine', 'skip', 'here'];

    public function show(Request $request): Response
    {
        $import = Import::query()->latest('id')->first();
        // An old one that ended is history, unless the seller has just come from it.
        if ($import === null || $import->state === 'left' || ($import->state === 'done' && $import->moved_at->lt(now()->subDay()))) {
            return Inertia::render('catalogue/import', ['import' => null, 'counts' => null, 'tab' => 'look', 'rows' => [], 'before' => null, 'after' => null, 'typed' => mb_substr(Typed::text($request, 'address'), 0, 300)]);
        }

        $counts = [];
        foreach (self::TABS as $tab) {
            $counts[$tab] = $this->tab($import, $tab)->count();
        }
        $asked = $request->query('tab');
        $tab = is_string($asked) && in_array($asked, self::TABS, true) ? $asked : ($import->state === 'done' ? 'here' : array_key_first(array_filter($counts)) ?? 'fine');
        $page = $this->tab($import, $tab)->orderBy('id')->simplePaginate(30)->withQueryString();

        // What is in the shop by now has its proof.
        $drafts = Product::query()->whereKey(array_filter(array_map(fn (ImportRow $row) => $row->product_id, $page->items())))->where('status', 'draft')->pluck('id')->all();

        return Inertia::render('catalogue/import', [
            'import' => [
                'source' => $import->source, 'place' => $import->source === 'site' ? StrangerSite::host($import->place) : $import->place, 'state' => $import->state,
                'why' => $import->why, 'found' => array_sum($counts), 'uncounted' => $this->tab($import, 'fine')->whereRaw("jsonb_path_exists(about, '$.kinds[*] ? (@.stock == null)')")->count(),
                'missed' => (int) $import->rows()->sum('photos_missed'), 'live' => $import->live,
            ],
            'counts' => $counts, 'tab' => $tab, 'rows' => array_map(fn (ImportRow $row) => $this->line($row, $drafts), $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function start(Request $request, Shop $shop, StartImport $start): RedirectResponse
    {
        $request->validate([
            'address' => ['nullable', 'string', 'max:300', 'required_without:file'],
            'file' => ['nullable', 'file', 'max:5120'],
            'mine' => ['accepted'],
        ], ['mine.accepted' => __('import.mine_needed'), 'address.required_without' => __('import.address_needed'), 'file.max' => __('import.sheet_large')]);

        $person = (int) $request->user()?->getAuthIdentifier();
        $file = $request->file('file');
        if ($file instanceof UploadedFile) {
            $start->sheet($file, mb_substr($file->getClientOriginalName(), 0, 120), $person);
        } else {
            $address = StrangerSite::clean((string) $request->string('address'));
            if ($address === null || strlen($address) > 300) {
                throw ValidationException::withMessages(['address' => __('import.address_wrong')]);
            }
            $start->site($address, $person);
        }

        return redirect()->route('imports', $shop);
    }

    public function change(Request $request, Shop $shop, int $row, ChangeRow $change): RedirectResponse
    {
        $typed = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'], 'category' => ['sometimes', 'nullable', 'string', 'max:60'],
            'skip' => ['sometimes', 'boolean'], 'twin_ok' => ['sometimes', 'boolean'],
            'kinds' => ['sometimes', 'array', 'list', 'max:100'], 'kinds.*' => ['array:price,offer,stock'],
            'kinds.*.*' => ['nullable', 'string', 'max:20'],
        ]);
        $change($this->open(), $row, $typed);

        return back();
    }

    public function bring(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $live = (bool) $request->validate(['live' => ['required', 'boolean']])['live'];
        $import = $this->open();
        $many = $this->tab($import, 'fine')->count();
        if ($many === 0) {
            throw ValidationException::withMessages(['bring' => __('import.none_ready')]);
        }

        // Whoever turns it may start the work. A second press finds it turned.
        $import->update(['live' => $live]);
        $import->rows()->where('state', 'failed')->where('skip', false)->update(['state' => 'waiting', 'fault' => null]);
        if ($import->go('ready', 'bringing')) {
            $audit->write('import.brought', $import, null, ['name' => $import->place, 'count' => $many]);
            $seat = $request->attributes->get('member');
            assert($seat instanceof Member);
            BringRows::dispatch($import->shop_id, $import->id, $seat->id);
        }

        return redirect()->route('imports', $shop);
    }

    public function leave(Shop $shop): RedirectResponse
    {
        $import = Import::query()->whereIn('state', [...Import::ALIVE, 'failed', 'done'])->latest('id')->firstOrFail();
        // What came in is a product by now and stays.
        $import->go($import->state, 'left') && $import->rows()->where('state', '<>', 'here')->delete();

        return redirect()->route('imports', $shop);
    }

    public function sheet(): Plain
    {
        return response(Sheet::sample(), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="products.csv"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function open(): Import
    {
        return Import::query()->where('state', 'ready')->latest('id')->first() ?? throw ValidationException::withMessages(['row' => __('import.not_now')]);
    }

    /** @return Builder<ImportRow> */
    private function tab(Import $import, string $tab): Builder
    {
        $rows = ImportRow::query()->where('import_id', $import->id);

        return match ($tab) {
            'here' => $rows->where('state', 'here'),
            'skip' => $rows->where('state', '<>', 'here')->where('skip', true),
            'fine' => $rows->where('state', 'waiting')->where('skip', false)->whereNull('ask'),
            default => $rows->where('skip', false)->where(fn (Builder $q) => $q->where('state', 'failed')->orWhere(fn (Builder $w) => $w->where('state', 'waiting')->whereNotNull('ask'))),
        };
    }

    /**
     * @param  array<int>  $drafts
     * @return array<string, mixed>
     */
    private function line(ImportRow $row, array $drafts): array
    {
        $about = $row->about;
        $photo = $about['photos'][0] ?? null;

        return [
            'id' => $row->id, 'name' => $row->name, 'category' => $row->category, 'ask' => $row->ask, 'skip' => $row->skip, 'state' => $row->state, 'fault' => $row->fault,
            'product' => $row->product_id, 'money' => $about['money'], 'cut' => $about['cut'], 'photos' => count($about['photos']), 'missed' => $row->photos_missed,
            // Shown from where it stands now. An address without a lock would warn in the browser.
            'photo' => $photo !== null && str_starts_with($photo, 'https://') ? $photo : null, 'twin_ok' => $row->twin_ok,
            'claims' => $row->product_id === null || in_array($row->product_id, $drafts, true) ? $row->claims() : [],
            'kinds' => array_map(fn (array $kind) => [
                'label' => trim("{$kind['option1']} {$kind['option2']}"), 'code' => $kind['code'], 'price' => $kind['price'], 'offer' => $kind['offer'],
                'said' => $kind['said'], 'pieces' => $kind['pieces'], 'stock' => $kind['stock'],
            ], $about['kinds']),
        ];
    }
}

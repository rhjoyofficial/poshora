<?php

namespace App\Modules\Payouts\Http;

use App\Http\Controllers\Controller;
use App\Modules\Buying\Http\BuyingInput;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Payouts\Actions\ClosePayout;
use App\Modules\Payouts\Actions\LetGo;
use App\Modules\Payouts\Actions\OpenPayout;
use App\Modules\Payouts\Actions\TurnPayout;
use App\Modules\Payouts\Books;
use App\Modules\Payouts\Dues;
use App\Modules\Payouts\Look;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutColumns;
use App\Modules\Payouts\PayoutRefused;
use App\Modules\Payouts\Reading;
use App\Modules\Shops\Models\Shop;
use App\Support\Sheets\SheetFault;
use App\Support\Typed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Money that couriers hold: what they owe, what they paid, and whether it was right. */
final class PayoutController extends Controller
{
    private const PER_PAGE = 30;

    public function index(Shop $shop, Dues $dues): Response
    {
        $page = Payout::query()->select(['id', 'courier', 'reference', 'day', 'received', 'state'])->orderByDesc('day')->orderByDesc('id')->simplePaginate(self::PER_PAGE);

        return Inertia::render('payouts/index', [
            'dues' => $dues->all(),
            'rows' => array_map(fn (Payout $row) => [...$row->only(['id', 'reference', 'day', 'received', 'state']), 'courier' => $row->label()], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    /** The parcels behind the due of one courier, the longest waiting first. */
    public function owed(Request $request, Shop $shop, Books $books): Response
    {
        $courier = mb_substr(Typed::text($request, 'courier'), 0, 40);
        abort_if($courier === '', 404);

        return Inertia::render('payouts/owed', ['courier' => Payout::named($courier), 'dues' => PayoutView::owed(array_values($books->open($courier)), $request)]);
    }

    public function create(Request $request, Shop $shop): Response
    {
        return Inertia::render('payouts/form', ['couriers' => self::couriers(), 'courier' => Typed::text($request, 'courier') ?: null, 'today' => BuyingInput::today()]);
    }

    public function store(Request $request, Shop $shop, OpenPayout $open): RedirectResponse
    {
        $data = $request->validate([
            'courier' => ['required', 'string', 'max:40'], 'reference' => ['required', 'string', 'max:60'], 'day' => ['required', 'string', 'max:10'],
            'received' => ['required', 'string', 'max:20'], 'file' => ['required', 'file', 'max:5120'],
        ], ['file.required' => __('payouts.file_missing')], array_map(fn (string $name) => (string) __("ui.payouts.$name"), ['courier' => 'courier', 'reference' => 'reference', 'day' => 'day', 'received' => 'received', 'file' => 'file']));
        if (! in_array($data['courier'], array_column(self::couriers(), 'id'), true)) {
            throw ValidationException::withMessages(['courier' => __('payouts.courier_gone')]);
        }
        $about = [
            'courier' => $data['courier'], 'reference' => $data['reference'], 'day' => BuyingInput::day('day', $data['day']),
            'received' => BuyingInput::money('received', $data['received']),
        ];

        return $this->kept($shop, fn () => $open($about, $data['file']));
    }

    /** The wrong file was chosen. What was typed stays. */
    public function file(Request $request, Shop $shop, int $payout, OpenPayout $open): RedirectResponse
    {
        /** @var array{file: UploadedFile} $data */
        $data = $request->validate(['file' => ['required', 'file', 'max:5120']], ['file.required' => __('payouts.file_missing')], ['file' => __('ui.payouts.file')]);
        $old = Payout::query()->findOrFail($payout);

        return $this->kept($shop, fn () => $open(['courier' => $old->courier, 'reference' => $old->reference, 'day' => $old->day, 'received' => $old->received], $data['file'], $old));
    }

    public function show(Request $request, Shop $shop, int $payout, Look $look, Books $books): Response
    {
        $found = Payout::query()->findOrFail($payout);

        return Inertia::render('payouts/one', ['payout' => [
            ...$found->only(['id', 'reference', 'day', 'received', 'state', 'file_name', 'turned_why', 'turned_by']), 'courier' => $found->label(), 'by' => $found->by_name,
            'at' => ($found->closed_at ?? $found->created_at)->toIso8601String(), 'turned_at' => $found->turned_at?->toIso8601String(),
            ...($found->state === 'open' ? PayoutView::open($look->at($found), $found, $request) : PayoutView::closed($found, $books, $request)),
        ]]);
    }

    public function columns(Request $request, Shop $shop, int $payout): RedirectResponse
    {
        $data = $request->validate(array_fill_keys(array_map(fn (string $word) => "columns.$word", Reading::words()), ['nullable', 'string', 'max:200']));
        $found = Payout::query()->where('state', 'open')->findOrFail($payout);
        $said = array_map(fn ($heading) => (string) $heading, array_intersect_key($data['columns'] ?? [], array_flip(Reading::words())));
        $chosen = array_filter($said, fn (string $heading) => $heading !== '');
        if (count(array_unique($chosen)) !== count($chosen)) {
            throw ValidationException::withMessages(['columns' => __('payouts.refused.same_column')]);
        }
        if (! Reading::of($found->sheet ?? [], $said)->isEnough()) {
            throw ValidationException::withMessages(['columns' => __('payouts.refused.columns')]);
        }
        PayoutColumns::query()->updateOrCreate(['courier' => mb_strtolower($found->courier)], ['columns' => $said]);

        return redirect()->route('payouts.show', [$shop, $found->id]);
    }

    public function close(Request $request, Shop $shop, int $payout, ClosePayout $close): RedirectResponse
    {
        $seen = $request->validate(['seen' => ['required', 'string', 'max:40']])['seen'];

        return $this->tried('payout', fn () => $close($payout, $seen), fn () => redirect()->route('payouts.show', [$shop, $payout])->with('note', __('payouts.closed')));
    }

    public function turn(Request $request, Shop $shop, int $payout, TurnPayout $turn): RedirectResponse
    {
        $why = $request->validate(['why' => ['required', 'string', 'max:200']], ['why.required' => __('buying.why_missing')])['why'];

        return $this->tried('why', fn () => $turn($payout, $why), fn () => redirect()->route('payouts.show', [$shop, $payout])->with('note', __('payouts.turned')));
    }

    /** Only one that does not count yet. The database keeps the others. */
    public function remove(Shop $shop, int $payout): RedirectResponse
    {
        Payout::query()->whereKey($payout)->where('state', 'open')->delete();

        return redirect()->route('payouts', $shop)->with('note', __('payouts.removed'));
    }

    public function letGo(Request $request, Shop $shop, int $parcel, LetGo $let): RedirectResponse
    {
        $data = $request->validate(['seen' => ['required', 'integer'], 'why' => ['required', 'string', 'max:200']], ['why.required' => __('buying.why_missing')]);

        return $this->tried('why', fn () => $let($parcel, (int) $data['seen'], $data['why']), fn () => back()->with('note', __('payouts.let_go')));
    }

    /** @param callable(): Payout $open */
    private function kept(Shop $shop, callable $open): RedirectResponse
    {
        try {
            $made = DB::transaction(fn () => $open());
        } catch (SheetFault $e) {
            throw ValidationException::withMessages(['file' => __("payouts.sheet_$e->why")]);
        } catch (PayoutRefused $e) {
            throw ValidationException::withMessages(['file' => __("payouts.refused.$e->reason")]);
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(str_contains($e->getMessage(), 'payouts_file') ? ['file' => __('payouts.refused.same_file')] : ['reference' => __('payouts.refused.same_reference')]);
        }

        return redirect()->route('payouts.show', [$shop, $made->id]);
    }

    /**
     * @param  callable(): mixed  $work
     * @param  callable(): RedirectResponse  $then
     */
    private function tried(string $field, callable $work, callable $then): RedirectResponse
    {
        try {
            $work();
        } catch (PayoutRefused $e) {
            throw ValidationException::withMessages([$field => __("payouts.refused.$e->reason")]);
        }

        return $then();
    }

    /** @return list<array{id: string, name: string}> those that have had a parcel of this shop first */
    private static function couriers(): array
    {
        $used = Parcel::query()->toBase()->where('state', 'booked')->selectRaw('min(courier) as courier, count(*) as many')->groupByRaw('lower(courier)')->orderByDesc('many')->limit(50)->pluck('courier')->all();
        $all = [];
        foreach ([...$used, ...array_map(fn (CourierName $name) => $name->value, CourierName::cases())] as $courier) {
            $id = CourierName::tryFrom(mb_strtolower((string) $courier))->value ?? (string) $courier;
            $all[$id] = ['id' => $id, 'name' => Payout::named($id)];
        }

        return array_values($all);
    }
}

<?php

namespace App\Modules\Calls\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Calls\Actions\HearCall;
use App\Modules\Calls\Actions\StartCall;
use App\Modules\Calls\CallBox;
use App\Modules\Calls\CallRefused;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Outside\PracticePhones;
use App\Modules\Calls\Told;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use App\Support\Stamp;
use App\Support\Typed;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Who called, who was called, and who still waits to be called back. */
final class CallsController extends Controller
{
    private const PER_PAGE = 20;

    /** So many customers are looked through for a name. */
    private const NAMES = 50;

    public function index(Request $request, PhoneCompany $company): Response
    {
        abort_unless($company->isThere(), 404);
        $member = self::member($request);
        $line = CallLine::mine();
        $waiting = Call::waiting();
        $words = Words::cut(Typed::text($request, 'q'), 60);
        $tab = $words === '' && (Typed::text($request, 'tab') === 'missed' || (Typed::text($request, 'tab') !== 'all' && $waiting > 0)) ? 'missed' : 'all';
        $page = ($tab === 'missed'
            // Somebody who tried five times is called back once.
            ? Call::query()->whereIn('id', Call::missed()->toBase()->selectRaw('max(id)')->groupBy('phone'))
            : Call::query()->when($words !== '', fn (Builder $query) => $this->search($query, $words)))
            ->with('order')->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();
        $calls = array_values($page->items());
        $phones = array_values(array_unique(array_filter(array_map(fn (Call $call) => $call->phone, $calls))));
        $names = Customer::query()->whereIn('phone', $phones)->pluck('name', 'phone');
        $times = $tab === 'missed' ? Call::missed()->toBase()->selectRaw("coalesce(phone, '') as phone, count(*) as times")->groupBy('phone')->pluck('times', 'phone') : collect();
        $rows = CallBox::rows($calls, SoundController::mayHear($member));

        return Inertia::render('calls/index', [
            'tab' => $tab, 'q' => $words, 'waiting' => $waiting, 'start' => $line === null ? null : CallBox::start($line, $request),
            'rows' => array_map(fn (array $row, Call $call) => $row + [
                'name' => $names->get((string) $call->phone) ?? $call->order?->name, 'times' => (int) ($times->get((string) $call->phone) ?? 1),
                'order' => $call->order === null ? null : ['id' => $call->order->id, 'number' => $call->order->number],
            ], $rows, $calls),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
            'people' => $line !== null && $member->may(Permission::Settings) ? self::people($line) : null,
            'records' => $member->role === Role::Owner && $line !== null ? $line->record : null,
            'practice' => $company instanceof PracticePhones && $member->may(Permission::Settings),
        ]);
    }

    public function start(Request $request, Shop $shop, StartCall $start): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30'], 'order' => ['nullable', 'integer']]);
        $phone = Phone::normalise($data['phone']) ?? throw ValidationException::withMessages(['phone' => __('calls.wrong_number')]);
        $order = isset($data['order']) ? Order::query()->find((int) $data['order']) : null;
        $user = $request->user();
        assert($user instanceof User);

        try {
            // An order of somebody else gets no call that is not about it.
            $start($user, $phone, $order !== null && in_array($phone, [$order->phone, $order->phone2], true) ? $order : null);
        } catch (CallRefused $e) {
            throw ValidationException::withMessages(['phone' => __("calls.refused.$e->reason")]);
        }

        return back()->with('note', __('calls.rings'));
    }

    /** What was said, or that nobody needs to call back any more. */
    public function save(Request $request, Shop $shop, int $call): RedirectResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:300'], 'seen' => ['required_with:note', 'string', 'max:100'], 'done' => ['boolean']]);
        DB::transaction(function () use ($data, $call): void {
            $one = Call::query()->lockForUpdate()->findOrFail($call);
            if (array_key_exists('note', $data)) {
                Stamp::check($one, ['note'], $data['seen'] ?? '');
                $one->update(['note' => ($data['note'] ?? '') === '' ? null : Words::clean((string) $data['note'])]);
            }
            if ($data['done'] ?? false) {
                // All earlier ones of the same person too. What comes after this page was opened stays.
                Call::missed()->where('phone', $one->phone)->where('id', '<=', $one->id)->update(['seen_at' => now()]);
            }
        });

        return back();
    }

    /** Whose phone rings when somebody calls. */
    public function ring(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['ring' => ['present', 'array', 'list', 'max:'.CallLine::MOST_TO_RING], 'ring.*' => ['integer', 'distinct', Rule::in(array_column(self::people(CallLine::query()->firstOrFail()), 'id'))]], ['ring.max' => __('calls.three')]);
        DB::transaction(function () use ($data, $audit): void {
            $line = CallLine::query()->lockForUpdate()->firstOrFail();
            [$before, $after] = [$line->ring, array_values(array_map(intval(...), $data['ring']))];
            $line->update(['ring' => $after]);
            $before === $after || $audit->write('calls.ring', $line, ['ring' => $before], ['ring' => $after]);
        });

        return back()->with('note', __('seller.saved'));
    }

    /** Only with the company that exists in this program: gives a number, lets somebody call, or ends a call. */
    public function practice(Request $request, Shop $shop, HearCall $hear, PhoneCompany $company): RedirectResponse
    {
        abort_unless($company instanceof PracticePhones, 404);
        $member = self::member($request);
        $data = $request->validate(['what' => ['required', Rule::in(['line', 'in', 'took', 'nobody'])], 'call' => ['nullable', 'integer'], 'phone' => ['nullable', 'string', 'max:30']]);
        if ($data['what'] === 'line') {
            CallLine::mine() ?? CallLine::query()->create(['number' => '+8809600'.str_pad((string) ($shop->id % 1000000), 6, '0', STR_PAD_LEFT), 'ring' => [$member->id]]);

            return back();
        }
        if ($data['what'] === 'in') {
            $hear->ask(new Told((string) Str::uuid(), 'in', 'asks', null, $data['phone'] ?? null), $shop->status === 'closed');

            return back();
        }
        $call = Call::query()->findOrFail((int) ($data['call'] ?? 0));
        $hear->tell(new Told($call->key, $call->way, $data['what'] === 'took' ? 'done' : 'missed', null, $call->phone, 75, $data['what'] === 'took' ? $member->phone : null, $data['what'] === 'took' && $call->record ? 'practice' : null, true));

        return back();
    }

    /**
     * @param  Builder<Call>  $query
     * @return Builder<Call>
     */
    private function search(Builder $query, string $words): Builder
    {
        $digits = ltrim((string) preg_replace('/\D/', '', Phone::latinDigits($words)), '0');
        $named = Customer::query()->where('name', 'ilike', '%'.addcslashes($words, '\\%_').'%')->limit(self::NAMES)->pluck('phone')->all();

        return $query->where(fn (Builder $any) => $any->whereIn('phone', $named)->when(strlen($digits) > 3, fn (Builder $more) => $more->orWhere('phone', 'like', "%$digits%")));
    }

    private static function member(Request $request): Member
    {
        $member = $request->attributes->get('member');
        assert($member instanceof Member);

        return $member;
    }

    /** @return list<array{id: int, name: string|null, rings: bool}> */
    private static function people(CallLine $line): array
    {
        return array_values(Member::query()->with('adjustments')->where('status', 'active')->whereNotNull('user_id')->orderBy('id')->get()
            ->filter(fn (Member $one) => $one->role !== Role::Support && $one->may(Permission::Orders))
            ->map(fn (Member $one) => ['id' => $one->id, 'name' => $one->name, 'rings' => in_array($one->id, $line->ring, true)])->all());
    }
}

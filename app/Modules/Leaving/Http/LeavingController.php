<?php

namespace App\Modules\Leaving\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Modules\Leaving\CloseShop;
use App\Modules\Leaving\Jobs\MakeExport;
use App\Modules\Leaving\Jobs\TellOwner;
use App\Modules\Leaving\Models\Export;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Taking all data along, and closing the shop. For the owner alone. */
final class LeavingController extends Controller
{
    public function show(Request $request, Shop $shop, CloseShop $close): Response
    {
        return Inertia::render('leaving/index', ['file' => self::file($request), 'open' => $close->open(), 'days' => Shop::DAYS_TO_TURN_BACK]);
    }

    public function ask(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        DB::transaction(function () use ($request, $shop, $audit): void {
            // One at a time. And in the same moment the shop may have been deleted.
            Shop::query()->whereKey($shop->id)->whereNull('forgotten_at')->lockForUpdate()->first() ?? abort(404);
            if (Export::nextAt() !== null) {
                throw ValidationException::withMessages(['file' => __('leaving.once_a_day')]);
            }
            $export = Export::query()->create(['user_id' => $request->user()?->getAuthIdentifier()]);
            $audit->write('data.asked', $export);
            MakeExport::dispatch($shop->id, $export->id, app()->getLocale())->afterCommit();
            TellOwner::dispatch($shop->id, 'data_asked');
        });

        return back()->with('note', __('leaving.asked'));
    }

    public function take(Shop $shop, int $export, AuditLog $audit): StreamedResponse
    {
        $found = Export::query()->findOrFail($export);
        abort_unless($found->isThere() && Storage::disk('exports')->exists("$found->name.zip"), 404);
        $audit->write('data.taken', $found);

        return Storage::disk('exports')->download("$found->name.zip", "poshora-$shop->slug-".$found->created_at->setTimezone('Asia/Dhaka')->format('Y-m-d').'.zip', ['Cache-Control' => 'no-store, private']);
    }

    public function close(Request $request, Shop $shop, CloseShop $close): RedirectResponse
    {
        $typed = $request->validate(['address' => ['required', 'string', 'max:80']])['address'];
        if (strtolower(trim($typed)) !== $shop->slug) {
            throw ValidationException::withMessages(['address' => __('leaving.not_the_address', ['address' => $shop->slug])]);
        }
        $close->close($shop);

        return to_route('closed', $shop);
    }

    public function closed(Request $request, Shop $shop): Response|RedirectResponse
    {
        if ($shop->status !== 'closed') {
            return to_route('today', $shop);
        }
        $member = $request->attributes->get('member');
        $owner = $member instanceof Member && $member->may(Permission::CloseShop);

        return Inertia::render('leaving/closed', [
            'owner' => $owner, 'until' => $shop->closed_at?->copy()->addDays(Shop::DAYS_TO_TURN_BACK)->toIso8601String(), 'file' => $owner ? self::file($request) : null,
            'bills' => $owner ? Bill::query()->where('state', 'paid')->orderByDesc('id')->limit(100)->get(['id', 'number']) : [],
        ]);
    }

    public function reopen(Shop $shop, CloseShop $close): RedirectResponse
    {
        $close->reopen($shop);

        return to_route('today', $shop)->with('note', __('leaving.back'));
    }

    /** @return array{id: int|null, state: string|null, size: int|null, left_out: int, until: string|null, next: string|null, key: bool} key: whether the person has the second step that it takes */
    private static function file(Request $request): array
    {
        $last = Export::query()->orderByDesc('id')->first();

        return [
            'id' => $last?->id, 'state' => $last === null ? null : ($last->state === 'ready' && ! $last->isThere() ? 'gone' : $last->state), 'size' => $last?->size, 'left_out' => $last->left_out ?? 0,
            'until' => $last?->ready_at?->copy()->addHours(Export::HOURS)->toIso8601String(), 'next' => Export::nextAt()?->toIso8601String(),
            'key' => ($user = $request->user()) instanceof User && app(SecondStep::class)->isOn($user),
        ];
    }
}

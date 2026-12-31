<?php

namespace App\Modules\Bin\Http;

use App\Http\Controllers\Controller;
use App\Modules\Bin\Actions\PutInBin;
use App\Modules\Bin\Actions\TakeFromBin;
use App\Modules\Bin\BinKind;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class BinController extends Controller
{
    private const PER_PAGE = 30;

    public function index(Request $request): Response
    {
        $seat = self::seat($request);
        $kinds = array_values(array_filter(BinKind::cases(), fn (BinKind $one) => $seat->may($one->right())));
        $kind = BinKind::tryFrom(Typed::text($request, 'kind'));
        $kind = $kind !== null && in_array($kind, $kinds, true) ? $kind : $kinds[0] ?? abort(403);

        $query = match ($kind) {
            BinKind::Orders => Order::inBin()->with('lines'),
            BinKind::Products => Product::inBin()->with('photos'),
            BinKind::Pages => LandingPage::inBin(),
        };
        $page = $query->orderByDesc('binned_at')->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('shops/bin', [
            'kind' => $kind->value, 'kinds' => array_map(fn (BinKind $one) => $one->value, $kinds),
            'rows' => array_map(self::row(...), $page->items()),
            'may_empty' => $seat->role === Role::Owner, 'may_look' => $seat->may(Permission::Design),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function put(Request $request, Shop $shop, BinKind $kind, int $id, PutInBin $put): RedirectResponse
    {
        $this->allow($request, $kind);
        $seen = $request->validate(['seen' => ['nullable', 'integer']])['seen'] ?? null;
        $name = $put($kind, $id, $seen === null ? null : (int) $seen);

        $list = match ($kind) {
            BinKind::Orders => 'orders',
            BinKind::Products => 'products',
            BinKind::Pages => 'offers',
        };

        return redirect()->route($list, $shop)->with('note', __('bin.put', ['name' => $name, 'days' => BinKind::DAYS]));
    }

    public function back(Request $request, Shop $shop, BinKind $kind, int $id, TakeFromBin $take): RedirectResponse
    {
        $this->allow($request, $kind);
        $found = $take->back($kind, $id);

        return (match ($kind) {
            BinKind::Orders => redirect()->route('orders.show', [$shop, $found]),
            BinKind::Products => redirect()->route('products.edit', [$shop, $found]),
            BinKind::Pages => redirect()->route('landing.edit', [$shop, $found]),
        })->with('note', __("bin.back.$kind->value"));
    }

    public function drop(Request $request, Shop $shop, BinKind $kind, int $id, TakeFromBin $take): RedirectResponse
    {
        $this->allow($request, $kind);
        abort_unless(self::seat($request)->role === Role::Owner, 403);
        $gone = $take->drop($kind, $id);

        return redirect()->route('bin', ['shop' => $shop, 'kind' => $kind->value])->with('note', __($gone ? 'bin.gone' : 'bin.stays'));
    }

    private function allow(Request $request, BinKind $kind): void
    {
        abort_unless(self::seat($request)->may($kind->right()), 403);
    }

    private static function seat(Request $request): Member
    {
        $seat = $request->attributes->get('member');
        abort_unless($seat instanceof Member, 403);

        return $seat;
    }

    /** @return array<string, mixed> */
    private static function row(Order|Product|LandingPage $one): array
    {
        $since = $one->binned_at;

        return [
            'id' => $one->id, 'until' => $since?->addDays(BinKind::DAYS)->toIso8601String(),
            ...match (true) {
                $one instanceof Order => ['number' => $one->number, 'name' => $one->name, 'about' => $one->lines->map(fn ($line) => implode(', ', array_filter([$line->name, $line->label])))->implode(', '), 'total' => $one->total],
                $one instanceof Product => ['name' => $one->name, 'photo' => $one->photos->first()?->url(320)],
                default => ['name' => $one->headline, 'about' => "/offer/$one->slug"],
            },
        ];
    }
}

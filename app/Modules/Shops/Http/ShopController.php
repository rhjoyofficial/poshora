<?php

namespace App\Modules\Shops\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Http\AroundController;
use App\Modules\Orders\Models\FollowUp;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderList;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Returns\Waiting;
use App\Modules\Shopfront\Actions\SwitchShop;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Actions\SuggestAddresses;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Http\WooView;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ShopController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $invites = DB::select('select * from my_invites()');

        $shops = DB::select('select name, slug, status, role from my_shops()');
        // Asked for: who has one shop gets the list as well, to open another.
        $asked = $request->boolean('all');

        return match (true) {
            $invites !== [] => Inertia::render('shops/choose', ['shops' => $shops, 'invites' => $invites]),
            $shops === [] => to_route('start.name'),
            count($shops) === 1 && ! $asked => to_route('today', $shops[0]->slug),
            default => Inertia::render('shops/choose', ['shops' => $shops, 'invites' => []]),
        };
    }

    public function answer(Request $request, string $seat): RedirectResponse
    {
        $said = $request->validate(['yes' => ['required', 'boolean'], 'report' => ['nullable', 'boolean']]);
        $yes = (bool) $said['yes'];
        if (! $yes && ($said['report'] ?? false)) {
            DB::select('select report_invite(?)', [(int) $seat]);

            return to_route('shops');
        }
        $slug = DB::scalar('select answer_invite(?, ?)', [(int) $seat, $yes ? 'true' : 'false']);

        // A no to an invitation that is gone has nothing left to do.
        abort_if($yes && $slug === null, 404);

        return $yes ? to_route('today', $slug) : to_route('shops');
    }

    public function name(Request $request): Response
    {
        return Inertia::render('shops/name', ['name' => $request->session()->get('start.name', '')]);
    }

    public function keepName(Request $request): RedirectResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']])['name'];
        $request->session()->put('start.name', trim($name));
        $request->session()->forget('start.addresses');

        return to_route('start.address');
    }

    public function address(Request $request, SuggestAddresses $suggest): Response|RedirectResponse
    {
        $name = $request->session()->get('start.name');

        if (! is_string($name)) {
            return to_route('start.name');
        }

        return Inertia::render('shops/address', [
            'name' => $name,
            'domain' => config('poshora.shop_domain'),
            'addresses' => $request->session()->remember('start.addresses', fn () => $suggest($name)),
        ]);
    }

    public function open(Request $request, CreateShop $create): RedirectResponse
    {
        $user = $request->user();
        $name = $request->session()->get('start.name');

        if (! $user instanceof User || ! is_string($name)) {
            return to_route('start.name');
        }

        $data = $request->validate([
            'slug' => ['required', 'string', function (string $field, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! SuggestAddresses::isAllowed($value)) {
                    $fail(__('shops.address_shape'));
                } elseif (Shop::query()->where('slug', $value)->exists()) {
                    $fail(__('shops.address_taken'));
                }
            }],
        ]);

        $shop = $create($user, $name, $data['slug']);
        $request->session()->forget('start');

        return to_route('begin', $shop);
    }

    public function today(Request $request, OrderList $orders): Response
    {
        return Inertia::render('shops/today', [
            'work' => $this->work($request, $orders),
            'has_products' => Product::query()->exists(),
            'ready' => SwitchShop::ready($front = ShopFront::mine()),
            // Nothing set up yet: the page that does it in one go comes first.
            'fresh' => $front->headline === null && ! Category::query()->exists(),
        ]);
    }

    /** @return array<string, mixed>|null what waits for this person, or null if orders are not their work */
    private function work(Request $request, OrderList $orders): ?array
    {
        $member = $request->attributes->get('member');
        $all = $member instanceof Member && $member->may(Permission::Orders);
        if (! $member instanceof Member || (! $all && ! $member->may(Permission::Packing))) {
            return null;
        }

        $counts = $orders->counts();
        $books = $member->may(Permission::Couriers);
        $woo = $all && $member->may(Permission::Settings) ? WooView::today() : null;
        $oldest = fn (string $state, string $since) => Order::query()->where('state', $state)->toBase()->min($since);
        $moment = fn (?string $at) => $at === null ? null : Carbon::parse($at)->toIso8601String();

        return [
            'pack' => $counts['confirmed'], 'pack_since' => $moment($oldest('confirmed', 'confirmed_at')), 'packed' => $counts['packed'],
            ...($books ? ['look' => Parcel::query()->forAPerson()->count()] : []),
            ...($member->may(Permission::Packing) ? ['back' => Waiting::toOpen()->count()] : []),
            ...($all ? [
                'money' => PayTry::forAPerson()->count() + PayClaim::waiting()->count(),
                'asked' => Waiting::toAnswer()->count(), 'asked_since' => $moment(Waiting::toAnswer()->toBase()->min('created_at')),
                'any' => array_sum($counts) > 0 || ($woo !== null && ($woo['stopped'] || $woo['waits'] + $woo['ended'] > 0)), 'woo' => $woo, 'call' => $counts['new'], 'call_since' => $moment($oldest('new', 'created_at')),
                'unfinished' => UnfinishedOrder::query()->count(),
                'later' => FollowUp::query()->where('due_on', '<=', AroundController::today())->whereHas('order')->count(),
            ] : []),
        ];
    }
}

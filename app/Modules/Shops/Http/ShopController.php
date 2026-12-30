<?php

namespace App\Modules\Shops\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Actions\SwitchShop;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Actions\SuggestAddresses;
use App\Modules\Shops\Models\Shop;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ShopController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $invites = DB::select('select * from my_invites()');

        // No shop is chosen here, so this reads the person's own seats. The
        // database shows nothing else.
        $shops = DB::table('shop_members')
            ->join('shops', 'shops.id', '=', 'shop_members.shop_id')
            ->where('shop_members.user_id', $request->user()?->getAuthIdentifier())
            ->where('shop_members.status', 'active')
            ->orderBy('shops.name')
            ->get(['shops.name', 'shops.slug', 'shop_members.role']);

        return match (true) {
            $invites !== [] => Inertia::render('shops/choose', ['shops' => $shops, 'invites' => $invites]),
            $shops->isEmpty() => to_route('start.name'),
            $shops->count() === 1 => to_route('today', $shops->firstOrFail()->slug),
            default => Inertia::render('shops/choose', ['shops' => $shops, 'invites' => []]),
        };
    }

    public function answer(Request $request, string $seat): RedirectResponse
    {
        $yes = (bool) $request->validate(['yes' => ['required', 'boolean']])['yes'];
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

        return to_route('today', $shop);
    }

    public function today(): Response
    {
        return Inertia::render('shops/today', [
            'has_products' => Product::query()->exists(),
            'ready' => SwitchShop::ready(ShopFront::mine()),
        ]);
    }
}

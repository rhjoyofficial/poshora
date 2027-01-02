<?php

namespace App\Http\Middleware;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Modules\AdMaking\Making;
use App\Modules\Bookings\Booking;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Help\SupportLook;
use App\Modules\Help\Talk;
use App\Modules\Inbox\Models\Chat;
use App\Modules\News\Post;
use App\Modules\Plans\Room;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Site;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            // All texts of the seller side are big, so a browser gets them once, and again when the language changes.
            'texts' => Inertia::once(fn () => trans('ui'))->as('texts-'.app()->getLocale()),
            'note' => fn () => $request->session()->get('note'),
            'person' => fn () => $this->person($request->user()),
            // Read late: the shop is opened after this middleware has started.
            'shop' => fn () => $this->shop($request->attributes->get('shop')),
            'seat' => fn () => $this->seat($request->attributes->get('member')),
            // One of us is looking, until then.
            'looks_until' => fn () => ($look = $request->attributes->get('look')) instanceof SupportLook ? $look->until->toIso8601String() : null,
            'plan' => fn () => ($member = $request->attributes->get('member')) instanceof Member ? Room::notice($member->role === Role::Owner) : null,
            // To go from one to the other. One of us who is looking has none here.
            'shops' => fn () => ($member = $request->attributes->get('member')) instanceof Member && $member->role !== Role::Support ? DB::select('select name, slug, status from my_shops()') : [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function person(mixed $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }
        $ends = app(SecondStep::class)->losesAt($user);

        return ['name' => $user->name, 'phone' => $user->phone, 'losing' => $ends === null ? null : $ends->toIso8601String()];
    }

    /** @return array<string, string|list<string>>|null */
    private function shop(mixed $shop): ?array
    {
        return $shop instanceof Shop
            ? ['name' => $shop->name, 'slug' => $shop->slug, 'address' => $shop->address(), 'url' => Hosts::url($shop->address()), 'status' => $shop->status, 'menus_off' => config('poshora.inbox.driver') === 'off' ? [...$shop->menus_off, 'inbox'] : $shop->menus_off]
            : null;
    }

    /** How many wait. Null when this site has no form and never had one, so nobody gets a page for nothing. */
    private function bookings(): ?int
    {
        $waiting = Booking::waiting()->count();

        return $waiting > 0 || ShopFront::mine()->form() !== null || Booking::query()->exists() ? $waiting : null;
    }

    /** @return array<string, mixed>|null */
    private function seat(mixed $member): ?array
    {
        return $member instanceof Member
            ? ['name' => $member->name, 'role' => $member->role->value, 'may' => $member->permissions(), 'news' => $member->role !== Role::Support && $member->may(Permission::Settings) && Talk::hasNews(),
                'chats' => $member->may(Permission::Inbox) ? Chat::query()->where('unread', '>', 0)->count() : 0,
                'bookings' => $member->role !== Role::Support && $member->may(Permission::Orders) ? $this->bookings() : null,
                // Null when the shop has no number to be called on.
                'calls' => $member->role !== Role::Support && $member->may(Permission::Orders) && CallLine::live() !== null ? Call::waiting() : null,
                'ads' => $member->may(Permission::Design) && Making::isOffered(),
                'posts' => $member->may(Permission::Design) && (Post::query()->exists() || ShopFront::mine()->site === Site::News)]
            : null;
    }
}

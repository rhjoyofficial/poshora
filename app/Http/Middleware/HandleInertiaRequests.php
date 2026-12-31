<?php

namespace App\Http\Middleware;

use App\Modules\Help\Talk;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\Request;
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
            'texts' => fn () => trans('ui'),
            'note' => fn () => $request->session()->get('note'),
            'person' => fn () => $request->user()?->only('name', 'phone'),
            // Read late: the shop is opened after this middleware has started.
            'shop' => fn () => $this->shop($request->attributes->get('shop')),
            'seat' => fn () => $this->seat($request->attributes->get('member')),
        ];
    }

    /** @return array<string, string|list<string>>|null */
    private function shop(mixed $shop): ?array
    {
        return $shop instanceof Shop
            ? ['name' => $shop->name, 'slug' => $shop->slug, 'address' => $shop->address(), 'url' => Hosts::url($shop->address()), 'status' => $shop->status, 'menus_off' => config('poshora.inbox.driver') === 'off' ? [...$shop->menus_off, 'inbox'] : $shop->menus_off]
            : null;
    }

    /** @return array<string, mixed>|null */
    private function seat(mixed $member): ?array
    {
        return $member instanceof Member
            ? ['name' => $member->name, 'role' => $member->role->value, 'may' => $member->permissions(), 'news' => $member->may(Permission::Settings) && Talk::hasNews(),
                'chats' => $member->may(Permission::Inbox) ? Chat::query()->where('unread', '>', 0)->count() : 0]
            : null;
    }
}

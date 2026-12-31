<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Claims;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Models\Tag;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use App\Support\Words;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** What a shop switches on for its daily work, and its tags. */
final class DailyController extends Controller
{
    private const FIELDS = ['marks', 'ask_phone2'];

    public function show(Shop $shop): Response
    {
        $front = ShopFront::mine();
        // What lies in the bin is on no list, so it is not counted here either.
        $used = fn (string $table, string $of) => DB::table($table.' as t')->join($of.'s as o', 'o.id', '=', "t.{$of}_id")->whereNull('o.binned_at')->where('t.shop_id', $shop->id)->groupBy('tag_id')->selectRaw('tag_id, count(*) as used')->pluck('used', 'tag_id');
        $counts = ['order' => $used('order_tags', 'order'), 'product' => $used('product_tags', 'product')];
        $tags = Tag::query()->orderByRaw('lower(name)')->get()->groupBy('kind')
            ->map(fn ($some, $kind) => $some->map(fn (Tag $tag) => ['id' => $tag->id, 'name' => $tag->name, 'shown' => $tag->shown, 'used' => (int) ($counts[$kind][$tag->id] ?? 0)])->values()->all());

        return Inertia::render('orders/daily', [
            'values' => ['seen' => Stamp::of($front, self::FIELDS), 'marks' => $front->marks, 'ask_phone2' => $front->ask_phone2],
            'all' => Mark::values(),
            'menus' => Shop::MENUS,
            'tags' => $tags['order'] ?? [],
            'product_tags' => $tags['product'] ?? [],
        ]);
    }

    public function save(Request $request, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate([
            'marks' => ['present', 'array', 'list', 'max:'.count(Mark::cases())], 'marks.*' => ['distinct', Rule::enum(Mark::class)],
            'ask_phone2' => ['required', 'boolean'], 'seen' => ['required', 'string'],
        ]);
        // Always in one order, so the same choice is the same value.
        $new = ['marks' => array_values(array_intersect(Mark::values(), $data['marks'])), 'ask_phone2' => (bool) $data['ask_phone2']];

        DB::transaction(function () use ($new, $data, $audit): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            Stamp::check($front, self::FIELDS, $data['seen']);
            $before = $front->only(self::FIELDS);
            if ($before !== $new) {
                $front->update($new);
                $audit->write('settings.daily_changed', $front, $before, $new);
            }
        });

        return back()->with('note', __('seller.saved'));
    }

    /** Hides, and locks nothing: an address still opens for who has the right. */
    public function menu(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['off' => ['present', 'array', 'list', 'max:'.count(Shop::MENUS)], 'off.*' => ['distinct', Rule::in(Shop::MENUS)]]);
        $new = array_values(array_intersect(Shop::MENUS, $data['off']));

        DB::transaction(function () use ($shop, $new, $audit): void {
            $found = Shop::query()->lockForUpdate()->findOrFail($shop->id);
            $before = $found->menus_off;
            if ($before !== $new) {
                $found->update(['menus_off' => $new]);
                $audit->write('settings.menu_changed', $found, ['off' => $before], ['off' => $new]);
            }
        });

        return back()->with('note', __('seller.saved'));
    }

    /** The name of a tag, or whether buyers see it. */
    public function change(Request $request, Shop $shop, int $tag): RedirectResponse
    {
        $data = $request->validate(['name' => ['required_without:shown', 'string', 'max:'.Tag::LONGEST], 'shown' => ['boolean']]);

        DB::transaction(function () use ($tag, $data): void {
            ShopFront::query()->lockForUpdate()->firstOrFail();
            $found = Tag::query()->findOrFail($tag);
            $name = isset($data['name']) ? Words::cut((string) $data['name'], Tag::LONGEST) : $found->name;
            $shown = $found->kind === 'product' && (bool) ($data['shown'] ?? $found->shown);
            if ($name === '' || Tag::query()->where('kind', $found->kind)->whereKeyNot($found->id)->whereRaw('lower(name) = lower(?)', [$name])->exists()) {
                throw ValidationException::withMessages(['name' => __('orders.tag_twice')]);
            }
            // What buyers read may not promise what the shop cannot prove. A tag has no place for papers.
            if ($shown && ($claims = Claims::inTag($name)) !== []) {
                throw ValidationException::withMessages(['name' => __('orders.tag_claim', ['words' => implode(', ', $claims)])]);
            }
            $found->update(['name' => $name, 'shown' => $shown]);
        });

        return back()->with('note', __('seller.saved'));
    }

    public function remove(Shop $shop, int $tag, AuditLog $audit): RedirectResponse
    {
        DB::transaction(function () use ($tag, $audit): void {
            $found = Tag::query()->find($tag);
            if ($found !== null) {
                $audit->write('tag.removed', $found, ['name' => $found->name, 'kind' => $found->kind], null);
                $found->delete();
            }
        });

        return back();
    }
}

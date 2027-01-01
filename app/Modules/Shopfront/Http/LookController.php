<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Colour;
use App\Modules\Design\Design;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Drafts;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Domains\Models\Domain;
use App\Modules\Help\SupportLook;
use App\Modules\Shopfront\Chat;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Preview;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use App\Support\Typed;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The looks of a shop. Everything goes into a draft first, and one button puts it live.
 *
 * @phpstan-import-type Photo from Design
 */
final class LookController extends Controller
{
    /** How many products can be picked from by name. */
    private const NAMES = 300;

    private const VERSIONS = 20;

    public function __construct(private readonly Drafts $drafts, private readonly LiveDesign $live) {}

    public function show(Request $request, Shop $shop, Chat $chat): Response
    {
        $turn = Turn::withDraft();
        $design = $this->drafts->now();
        $domain = Domain::query()->first();

        return Inertia::render('shopfront/look', [
            'looks' => ShopFront::LOOKS,
            'design' => $this->view($design),
            'draft' => [
                'seen' => $turn->id ?? 0,
                'changes' => $turn === null ? 0 : Turn::open()->where('state', 'done')->whereNotNull('draft')->count(),
                'busy' => Turn::busy(),
            ],
            // Typed by hand it is the word of the seller. We only say that it needs a proof.
            'claims' => fn () => Claims::flat(Claims::in(...$design->texts())),
            'chat' => fn () => $chat->view($this->member($request), $shop),
            'categories' => Category::query()->orderBy('position')->orderBy('id')->get(['id', 'name'])->toArray(),
            'goods' => fn () => Product::query()->where('status', 'live')->orderByDesc('id')->limit(self::NAMES)->get(['id', 'name'])->toArray(),
            'versions' => fn () => Version::query()->orderByDesc('id')->limit(self::VERSIONS)->get(['id', 'by_name', 'created_at'])
                ->map(fn (Version $one) => ['id' => $one->id, 'by' => $one->by_name, 'at' => $one->created_at->toIso8601String()])->all(),
            'addresses' => [
                ['host' => $shop->address(), 'url' => Hosts::url($shop->address()), 'state' => 'live', 'own' => false],
                ...($domain === null ? [] : [['host' => $domain->host, 'url' => Hosts::url($domain->host), 'state' => $domain->state, 'own' => true]]),
            ],
        ]);
    }

    public function step(Request $request, Shop $shop, Library $library): RedirectResponse
    {
        $typed = $request->validate([
            'seen' => ['required', 'integer', 'min:0'],
            // One text, so that numbers stay numbers also when a photo comes along.
            'step' => ['required', 'string', 'json', 'max:60000'],
            'file' => ['nullable', 'file', 'max:8192'],
            // One that is in the library already.
            'picture' => ['nullable', 'integer', 'min:1'],
        ], attributes: ['file' => __('ui.photo')]);
        $step = json_decode($typed['step'], true);
        if (! is_array($step) || array_is_list($step)) {
            $this->say(new DesignRefused('step'));
        }

        $file = $typed['file'] ?? null;
        $photo = null;
        if ($file instanceof UploadedFile) {
            $photo = $library->add($file) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);
        }

        try {
            DB::transaction(function () use ($request, $library, $step, $photo, $typed): void {
                $chosen = $photo === null && isset($typed['picture'])
                    ? $library->choose((int) $typed['picture']) ?? throw ValidationException::withMessages(['file' => __('seller.picture_missing')])
                    : $photo;
                $this->drafts->hand($this->member($request), $step, $chosen, (int) $typed['seen']);
            });
        } catch (Throwable $e) {
            $photo === null || $library->drop($photo['path']);

            $e instanceof DesignRefused ? $this->say($e) : throw $e;
        }

        return back();
    }

    public function undo(Request $request, Shop $shop): RedirectResponse
    {
        return $this->try(fn () => $this->drafts->undo($request->integer('seen')));
    }

    public function live(Request $request, Shop $shop): RedirectResponse
    {
        return $this->try(fn () => $this->live->publish($request->integer('seen'), (string) $this->member($request)->name))->with('note', __('design.live'));
    }

    public function drop(Request $request, Shop $shop): RedirectResponse
    {
        return $this->try(fn () => $this->live->drop($request->integer('seen')))->with('note', __('design.dropped'));
    }

    public function back(Request $request, Shop $shop): RedirectResponse
    {
        $version = Version::query()->find($request->integer('version')) ?? abort(404);

        return $this->try(fn () => $this->drafts->back($this->member($request), $version, $request->integer('seen')))->with('note', __('design.is_back'));
    }

    /** Where the frame on the page begins. The pass is made at this moment, so it is never an old one. */
    public function frame(Request $request, Shop $shop, string $shows, ?string $page = null): RedirectResponse
    {
        return redirect()->away(Preview::frame($shop, $shows, $page, self::look($request)));
    }

    /** Opens the shop in a tab of its own. The pass lasts an hour and only works for this shop. */
    public function preview(Request $request, Shop $shop): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless($member->may(Permission::Design) || $member->may(Permission::Products) || $member->may(Permission::Settings), 403);

        // Who may not write the news sees no draft of it either, so the pass names the one it is for.
        $news = $member->may(Permission::Design) ? $request->integer('news') : 0;
        if ($news > 0) {
            return redirect()->away(Preview::link($shop, "news-$news", null, self::look($request)));
        }

        $turn = $request->boolean('draft') && $member->may(Permission::Design) ? Turn::withDraft() : null;
        // A new shop looks at the looks before it takes one.
        $look = array_find(ShopFront::LOOKS, fn (string $look) => $look === $request->query('look')) ?? Preview::LIVE;

        return redirect()->away(Preview::link($shop, $turn === null ? $look : "draft-$turn->id", Typed::text($request, 'offer') ?: null, self::look($request)));
    }

    private static function look(Request $request): ?SupportLook
    {
        $look = $request->attributes->get('look');

        return $look instanceof SupportLook ? $look : null;
    }

    private function member(Request $request): Member
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member ? $member : abort(403);
    }

    private function try(Closure $work): RedirectResponse
    {
        try {
            $work();
        } catch (DesignRefused $e) {
            $this->say($e);
        }

        return back();
    }

    private function say(DesignRefused $e): never
    {
        throw ValidationException::withMessages(['step' => __("design.refused.$e->reason")]);
    }

    /** @return array<string, mixed> the design with an address for each photo */
    private function view(Design $design): array
    {
        $see = fn (?array $photo): ?string => $photo === null ? null : PhotoStore::url($photo['path'], 480);

        return [
            'photo' => $see($design->photo),
            // What is really used when the chosen colour would be hard to read.
            'colour_used' => $design->colour === null ? null : Colour::on($design->look, $design->colour)->hex,
            'sections' => array_map(fn (array $section) => isset($section['photo']) ? ['photo' => $see($section['photo'])] + $section : $section, $design->sections),
        ] + $design->kept();
    }
}

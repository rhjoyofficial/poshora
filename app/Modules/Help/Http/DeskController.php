<?php

namespace App\Modules\Help\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Help\HelpMessage;
use App\Modules\Help\SupportLook;
use App\Modules\Help\Talk;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as Page;
use stdClass;

/** Our side. Nothing of a shop is read here but its name, its talk with us, and whether we may look. */
final class DeskController extends Controller
{
    private const MOST = 100;

    public function __construct(private readonly Talk $talk, private readonly Tenant $tenant) {}

    public function index(): Page
    {
        return Inertia::render('help/desk', ['talks' => array_map(fn (stdClass $row) => [
            'name' => $row->name, 'slug' => $row->slug, 'body' => $row->body, 'photo' => $row->photo,
            'at' => Carbon::parse($row->at)->toIso8601String(), 'waiting' => $row->waiting,
        ], DB::select('select * from help_talks(?)', [self::MOST]))]);
    }

    public function show(Request $request, Shop $shop): Page
    {
        $page = $this->tenant->run($shop, fn () => [
            ...$this->talk->page($request, true, fn (HelpMessage $one) => route('desk.photo', [$shop, $one->id], false)),
            'waiting' => HelpMessage::query()->orderByDesc('id')->limit(1)->get()->contains(fn (HelpMessage $last) => ! $last->from_us && ! $last->done),
            'look' => $shop->status === 'closed' ? null : SupportLook::current()?->until->toIso8601String(),
        ]);

        return Inertia::render('help/talk', ['of' => ['name' => $shop->name, 'slug' => $shop->slug], ...$page]);
    }

    public function say(Request $request, Shop $shop): RedirectResponse
    {
        $user = $request->user();
        $this->tenant->run($shop, fn () => $this->talk->say($request, true, $user instanceof User ? $user->name : null));

        return redirect()->route('desk.talk', $shop);
    }

    /** "Thank you" needs no answer. */
    public function done(Shop $shop): RedirectResponse
    {
        $this->tenant->run($shop, fn () => HelpMessage::query()->where('from_us', false)->where('done', false)->update(['done' => true]));

        return redirect()->route('desk');
    }

    public function photo(Shop $shop, int $message): Response
    {
        return $this->tenant->run($shop, fn () => $this->talk->photo($message));
    }
}

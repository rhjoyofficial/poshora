<?php

namespace App\Modules\Help\Http;

use App\Http\Controllers\Controller;
use App\Modules\Help\HelpMessage;
use App\Modules\Help\Talk;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as Page;

/** The shop's side of the talk with us. */
final class HelpController extends Controller
{
    public function __construct(private readonly Talk $talk) {}

    public function index(Request $request, Shop $shop): Page
    {
        $member = $request->attributes->get('member');

        return Inertia::render('help/ask', [
            ...$this->talk->page($request, false, fn (HelpMessage $one) => route('help.photo', [$shop, $one->id], false)),
            'look' => $member instanceof Member && $member->may(Permission::Staff) ? LetInController::state() : null,
        ]);
    }

    public function say(Request $request, Shop $shop): RedirectResponse
    {
        $member = $request->attributes->get('member');
        $this->talk->say($request, false, $member instanceof Member ? $member->name : null);

        return redirect()->route('help', $shop);
    }

    public function photo(Shop $shop, int $message): Response
    {
        return $this->talk->photo($message);
    }
}

<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Proved;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** What a person decides about their own sign-in. */
final class SecurityController extends Controller
{
    public function __construct(private readonly SecondStep $second) {}

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        // Who reads this text can make every later code, so a computer left open does not show it.
        $secret = Proved::isFresh($request) ? $this->second->waiting($user) : null;
        $on = $this->second->isOn($user);
        $onward = $request->session()->get('url.intended');

        return Inertia::render('accounts/security', [
            'on' => $on,
            'left' => $on ? $this->second->codesLeft($user) : 0,
            'way' => $secret === null ? null : [
                'secret' => $secret,
                'link' => 'otpauth://totp/'.rawurlencode('Poshora:'.Phone::local($user->phone)).'?'.http_build_query(['secret' => $secret, 'issuer' => 'Poshora']),
            ],
            // Shown once. The next page load no longer has them.
            'codes' => $request->session()->get('recovery_codes'),
            'onward' => is_string($onward) ? $onward : route('shops'),
        ]);
    }

    public function begin(Request $request): RedirectResponse
    {
        $this->second->begin($this->user($request));

        return to_route('security');
    }

    public function on(Request $request): RedirectResponse
    {
        $typed = $request->validate(['code' => ['required', 'string', 'max:30']])['code'];
        $user = $this->user($request);
        $codes = $this->second->confirm($user, $typed);
        // Who was signed in somewhere with the phone alone has to come through both doors.
        $this->second->signOutOthers($user, $request);

        return to_route('security')->with('recovery_codes', $codes);
    }

    public function codes(Request $request): RedirectResponse
    {
        return to_route('security')->with('recovery_codes', $this->second->newCodes($this->user($request)));
    }

    public function off(Request $request): RedirectResponse
    {
        $this->second->off($this->user($request));

        return to_route('security')->with('note', __('auth.second_is_off'));
    }

    public function keep(Request $request): RedirectResponse
    {
        $this->second->notLost($this->user($request));

        return back()->with('note', __('auth.second_kept'));
    }

    public function signOutOthers(Request $request): RedirectResponse
    {
        $this->second->signOutOthers($this->user($request), $request);

        return to_route('security')->with('note', __('auth.others_out'));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}

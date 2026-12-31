<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Proved;
use App\Modules\Accounts\Actions\CheckSignInCode;
use App\Modules\Accounts\Actions\SendSignInCode;
use App\Modules\Accounts\Actions\SignIn;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Support\Phone;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SecondStepController extends Controller
{
    public function __construct(private readonly SecondStep $second, private readonly Tenant $tenant) {}

    /** After the phone, before the door opens. */
    public function show(Request $request): Response|RedirectResponse
    {
        $user = $this->atTheDoor($request);
        $ends = $user === null ? null : $this->second->losesAt($user);

        return $user === null
            ? to_route('sign-in')
            : Inertia::render('accounts/second', ['at' => 'sign-in', 'sms' => null, 'lost' => $ends === null ? null : ['until' => $ends->toIso8601String(), 'over' => $ends->isPast()]]);
    }

    public function check(Request $request, SignIn $signIn): RedirectResponse
    {
        $typed = $request->validate(['code' => ['required', 'string', 'max:30']])['code'];
        $user = $this->atTheDoor($request);

        if ($user === null) {
            return to_route('sign-in');
        }
        $this->second->check($user, $typed, (string) $request->session()->get('second.way'));

        return $this->open($request, $user, $signIn);
    }

    public function lost(Request $request): RedirectResponse
    {
        $user = $this->atTheDoor($request);

        if ($user === null) {
            return to_route('sign-in');
        }
        $this->second->lose($user);

        return to_route('sign-in.second');
    }

    public function without(Request $request, SignIn $signIn): RedirectResponse
    {
        $user = $this->atTheDoor($request);

        if ($user === null) {
            return to_route('sign-in');
        }

        return $this->second->goOnWithout($user) ? $this->open($request, $user, $signIn) : to_route('sign-in.second');
    }

    /** Already inside, but what comes next needs a new proof. */
    public function ask(Request $request): Response|RedirectResponse
    {
        if (Proved::isFresh($request)) {
            return redirect()->intended(route('shops'));
        }

        $user = $this->user($request);
        $sent = $request->session()->get('prove');

        return Inertia::render('accounts/second', ['at' => 'inside', 'lost' => null, 'sms' => $this->second->isOn($user) ? null : [
            'phone' => Phone::local($user->phone),
            'sent' => $sent !== null,
            'long' => (bool) ($sent['long'] ?? false),
            'wait' => max(0, 60 - (now()->getTimestamp() - (int) ($sent['sent_at'] ?? 0))),
        ]]);
    }

    /** Who has no second step yet proves the phone again. */
    public function send(Request $request, SendSignInCode $send): RedirectResponse
    {
        $user = $this->user($request);

        if (! $this->second->isOn($user)) {
            try {
                $code = $send($user->phone, (string) $request->ip(), $request->session()->token(), true);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['code' => $e->errors()['phone'][0] ?? __('auth.sms_failed')]);
            }
            $request->session()->put('prove', ['code' => $code->id, 'long' => $code->kind === 'long', 'sent_at' => now()->getTimestamp()]);
        }

        return to_route('prove');
    }

    public function prove(Request $request, CheckSignInCode $checkSms): RedirectResponse
    {
        $typed = $request->validate(['code' => ['required', 'string', 'max:30']])['code'];
        $user = $this->user($request);

        if ($this->second->isOn($user)) {
            $this->second->check($user, $typed, SecondStep::INSIDE);
        } else {
            $id = $request->session()->get('prove.code');

            if (! is_int($id)) {
                return to_route('prove');
            }
            $checkSms($id, $user->phone, (string) preg_replace('/\D/', '', Phone::latinDigits($typed)));
        }

        $request->session()->forget('prove');
        $request->session()->put('proved_at', now()->getTimestamp());

        return redirect()->intended(route('shops'));
    }

    private function open(Request $request, User $user, SignIn $signIn): RedirectResponse
    {
        $way = (string) $request->session()->pull('second.way');
        $request->session()->forget('second');
        $signIn->open($user, $request, "$way+second");

        return SignInController::onward($request, $user);
    }

    /** Whoever proved the phone or Google a moment ago and still owes the second step. */
    private function atTheDoor(Request $request): ?User
    {
        $waits = $request->session()->get('second');

        if (! is_array($waits) || now()->getTimestamp() - (int) $waits['at'] > SecondStep::FRESH) {
            $request->session()->forget('second');

            return null;
        }

        $user = User::query()->find((int) $waits['user']);
        // From here on the database shows this person's own key, and nothing else is open yet.
        $this->tenant->actAs($user?->id);

        return $user;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}

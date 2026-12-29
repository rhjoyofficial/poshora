<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Actions\CheckSignInCode;
use App\Modules\Accounts\Actions\SendSignInCode;
use App\Modules\Accounts\Actions\SignIn;
use App\Modules\Accounts\Models\User;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SignInController extends Controller
{
    public function phone(Request $request): Response
    {
        return Inertia::render('accounts/phone', [
            'google' => GoogleController::isReady(),
            'fromGoogle' => $request->session()->has('google.id'),
            'phone' => Phone::local($request->session()->get('sign_in.phone')),
        ]);
    }

    public function send(Request $request, SendSignInCode $send): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:30']]);

        $phone = Phone::normalise($request->string('phone')->toString())
            ?? throw ValidationException::withMessages(['phone' => __('auth.phone_wrong')]);

        $send($phone, (string) $request->ip());
        $request->session()->put(['sign_in.phone' => $phone, 'sign_in.sent_at' => time()]);

        return to_route('sign-in.code');
    }

    public function code(Request $request): Response|RedirectResponse
    {
        $phone = $request->session()->get('sign_in.phone');

        if (! is_string($phone)) {
            return to_route('sign-in');
        }

        return Inertia::render('accounts/code', [
            'phone' => Phone::local($phone),
            'wait' => max(0, 60 - (time() - (int) $request->session()->get('sign_in.sent_at', 0))),
        ]);
    }

    public function check(Request $request, CheckSignInCode $check, SignIn $signIn): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $phone = $request->session()->get('sign_in.phone');

        if (! is_string($phone)) {
            return to_route('sign-in');
        }

        $check($phone, Phone::latinDigits($request->string('code')->toString()));

        $user = User::query()->firstOrCreate(['phone' => $phone], ['locale' => app()->getLocale()]);
        $this->linkGoogle($request, $user);

        $request->session()->forget(['sign_in', 'google']);
        $signIn($user, $request, 'phone');

        return redirect()->intended(route('shops'));
    }

    public function out(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('sign-in');
    }

    /** Google was opened first and the phone has now been proved as well. */
    private function linkGoogle(Request $request, User $user): void
    {
        $google = $request->session()->get('google');

        if (is_array($google) && isset($google['id']) && $user->google_id === null) {
            $user->update([
                'google_id' => $google['id'],
                'email' => $user->email ?? $google['email'],
                'name' => $user->name ?? $google['name'],
            ]);
        }
    }
}

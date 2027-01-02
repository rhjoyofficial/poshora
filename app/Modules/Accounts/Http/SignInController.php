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
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SignInController extends Controller
{
    /** Encrypted cookie: the last five phones that this browser has proved. */
    private const KNOWN = 'known_phone';

    public function phone(Request $request): Response
    {
        return Inertia::render('accounts/phone', [
            'google' => GoogleController::isReady(),
            'googleEmail' => GoogleController::pending($request)['email'] ?? null,
            'phone' => Phone::local($request->session()->get('sign_in.phone')),
        ]);
    }

    public function send(Request $request, SendSignInCode $send): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:30']]);

        $phone = Phone::normalise($request->string('phone')->toString())
            ?? throw ValidationException::withMessages(['phone' => __('auth.phone_wrong')]);

        $known = in_array(self::mark($phone), self::marks($request), true);
        $code = $send($phone, (string) $request->ip(), $request->session()->token(), $known);
        $request->session()->put(['sign_in' => [
            'phone' => $phone, 'code' => $code->id, 'long' => $code->kind === 'long', 'sent_at' => time(),
        ]]);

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
            'long' => (bool) $request->session()->get('sign_in.long', false),
            'wait' => max(0, 60 - (time() - (int) $request->session()->get('sign_in.sent_at', 0))),
        ]);
    }

    public function check(Request $request, CheckSignInCode $check, SignIn $signIn): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $phone = $request->session()->get('sign_in.phone');

        $id = $request->session()->get('sign_in.code');

        if (! is_string($phone) || ! is_int($id)) {
            return to_route('sign-in');
        }

        $check($id, $phone, (string) preg_replace('/\D/', '', Phone::latinDigits($request->string('code')->toString())));

        $user = User::query()->firstOrCreate(['phone' => $phone], ['locale' => app()->getLocale()]);

        $request->session()->forget('sign_in');
        $isIn = $signIn($user, $request, 'phone');
        Cookie::queue(self::KNOWN, implode('.', array_slice(array_unique([self::mark($phone), ...self::marks($request)]), 0, 5)), 60 * 24 * 365);

        return $isIn ? self::onward($request, $user) : to_route('sign-in.second');
    }

    /** Where a person goes who has just come in. */
    public static function onward(Request $request, User $user): RedirectResponse
    {
        if ($user->google_id === null && GoogleController::pending($request) !== null) {
            return to_route('google.ask');
        }

        $request->session()->forget('google');

        return redirect()->intended(route('shops'));
    }

    public function out(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return to_route('sign-in');
    }

    /** @return list<string> */
    private static function marks(Request $request): array
    {
        $cookie = $request->cookie(self::KNOWN);

        return is_string($cookie) && $cookie !== '' ? explode('.', $cookie) : [];
    }

    private static function mark(string $phone): string
    {
        return hash_hmac('sha256', "known|$phone", (string) config('app.key'));
    }
}

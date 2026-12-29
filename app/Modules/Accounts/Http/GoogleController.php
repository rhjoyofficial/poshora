<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Actions\SignIn;
use App\Modules\Accounts\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Socialite\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as Redirect;
use Throwable;

final class GoogleController extends Controller
{
    public static function isReady(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function go(): Redirect
    {
        abort_unless(self::isReady(), 404);

        return Socialite::driver('google')->redirect();
    }

    public function back(Request $request, SignIn $signIn): RedirectResponse
    {
        abort_unless(self::isReady(), 404);

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            report($e);

            return to_route('sign-in')->with('note', __('auth.google_failed'));
        }

        $user = User::query()->where('google_id', $google->getId())->first();

        if ($user !== null) {
            $signIn($user, $request, 'google');

            return redirect()->intended(route('shops'));
        }

        // No account is made yet. It is made once the phone is proved, so every
        // account has a phone and one person does not end up with two accounts.
        $request->session()->put('google', [
            'id' => $google->getId(),
            'email' => Str::limit((string) $google->getEmail(), 255, '') ?: null,
            'name' => Str::limit((string) $google->getName(), 80, '') ?: null,
        ]);

        return to_route('sign-in');
    }
}

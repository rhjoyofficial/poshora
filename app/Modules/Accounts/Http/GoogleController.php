<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Actions\SignIn;
use App\Modules\Accounts\Models\User;
use App\Support\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as Redirect;
use Throwable;

final class GoogleController extends Controller
{
    private const WAIT_SECONDS = 600;

    public static function isReady(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * A Google account that was opened here and belongs to nobody yet.
     *
     * @return array{id: string, email: string|null, name: string|null, at: int}|null
     */
    public static function pending(Request $request): ?array
    {
        /** @var array{id: string, email: string|null, name: string|null, at: int}|null $google */
        $google = $request->session()->get('google');

        if ($google === null || time() - $google['at'] > self::WAIT_SECONDS) {
            $request->session()->forget('google');

            return null;
        }

        return $google;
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

        $request->session()->forget(['google', 'sign_in']);
        $user = User::query()->where('google_id', $google->getId())->first();

        if ($user !== null) {
            return $signIn($user, $request, 'google') ? redirect()->intended(route('shops')) : to_route('sign-in.second');
        }

        // No account is made yet. It is made once the phone is proved, so every
        // account has a phone and one person does not end up with two accounts.
        $request->session()->put('google', [
            'id' => $google->getId(),
            'email' => Str::limit((string) $google->getEmail(), 255, '') ?: null,
            'name' => Str::limit((string) $google->getName(), 80, '') ?: null,
            'at' => time(),
        ]);

        return to_route('sign-in');
    }

    /** "Not me": the next person at a shared computer starts clean. */
    public function forget(Request $request): RedirectResponse
    {
        $request->session()->forget('google');

        return to_route('sign-in');
    }

    public function ask(Request $request): Response|RedirectResponse
    {
        $google = self::pending($request);

        return $google === null
            ? redirect()->intended(route('shops'))
            : Inertia::render('accounts/google', ['email' => $google['email']]);
    }

    /**
     * Joined only on a clear yes. Whoever proved the phone may not be the
     * person who opened Google on this computer a few minutes earlier.
     */
    public function answer(Request $request, AuditLog $audit): RedirectResponse
    {
        $yes = $request->validate(['yes' => ['required', 'boolean']])['yes'];
        $google = self::pending($request);
        $request->session()->forget('google');
        $user = $request->user();

        if ($yes && $google !== null && $user instanceof User && $user->google_id === null) {
            try {
                DB::transaction(function () use ($user, $google, $audit): void {
                    $user->update([
                        'google_id' => $google['id'],
                        'email' => $user->email ?? $google['email'],
                        'name' => $user->name ?? $google['name'],
                    ]);
                    $audit->write('person.google_joined', $user, after: ['email' => $google['email']]);
                });
            } catch (UniqueConstraintViolationException) {
                return redirect()->intended(route('shops'))->with('note', __('auth.google_failed'));
            }
        }

        return redirect()->intended(route('shops'));
    }
}

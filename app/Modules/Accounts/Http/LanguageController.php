<?php

namespace App\Modules\Accounts\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class LanguageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = $request->validate(['locale' => ['required', 'in:bn,en']])['locale'];
        $request->session()->put('locale', $locale);

        $user = $request->user();
        if ($user instanceof User) {
            $user->update(['locale' => $locale]);
        }

        // Only back to our own pages.
        $from = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        return $from === $request->getHost() ? back() : redirect('/');
    }
}

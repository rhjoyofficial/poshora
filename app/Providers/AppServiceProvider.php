<?php

namespace App\Providers;

use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\Senders\LogSmsSender;
use App\Modules\Shops\Models\Shop;
use App\Support\Network;
use App\Support\Tenancy\Tenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Tenant::class);

        $this->app->bind(SmsSender::class, fn () => match (true) {
            config('poshora.sms') === 'log' && ! $this->app->isProduction() => new LogSmsSender,
            default => throw new RuntimeException('No SMS sender is set up.'),
        });
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Bound by name, so a page is checked even if its method does not ask for the shop.
        Route::model('shop', Shop::class);

        // The visitor's address and https only. A name sent by the visitor must
        // never decide which site this is.
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        if (filled(config('poshora.trusted_proxies'))) {
            TrustProxies::at((string) config('poshora.trusted_proxies'));
        }

        // A worker lives for hours. The last job's shop must never leak into the next.
        Queue::before(fn () => $this->app->make(Tenant::class)->forget());

        RateLimiter::for('sign-in', fn (Request $request) => Limit::perMinute(20)->by(Network::of((string) $request->ip())));
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute(60)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}

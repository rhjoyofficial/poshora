<?php

namespace App\Providers;

use App\Http\Middleware\QuietWords;
use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Outside\MetaMaker;
use App\Modules\AdMaking\Outside\NoMaker;
use App\Modules\AdMaking\Outside\PracticeMaker;
use App\Modules\Ads\AdDesk;
use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\Outside\MetaSpend;
use App\Modules\Ads\Outside\PracticeSpend;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Outside\NoPhones;
use App\Modules\Calls\Outside\PracticePhones;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Outside\CloudflareDomainHost;
use App\Modules\Domains\Outside\LocalDomainHost;
use App\Modules\Domains\Outside\SystemDns;
use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\Outside\MetaMailbox;
use App\Modules\Inbox\Outside\PracticeMailbox;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\Senders\LogSmsSender;
use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Outside\NoSeller;
use App\Modules\Names\Outside\PracticeDns;
use App\Modules\Names\Outside\PracticeSeller;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Outside\Bkash;
use App\Modules\Payments\Outside\NoPay;
use App\Modules\Payments\Outside\PracticePay;
use App\Modules\Payouts\Charges;
use App\Modules\Shops\Models\Shop;
use App\Modules\Signs\NoSigns;
use App\Modules\Signs\PracticeSigns;
use App\Modules\Signs\RealSigns;
use App\Modules\Signs\SignMaker;
use App\Modules\Watching\LogCount;
use App\Modules\Writing\NoWriter;
use App\Modules\Writing\PracticeWriter;
use App\Modules\Writing\RealWriter;
use App\Modules\Writing\Writer;
use App\Support\FailedJobs;
use App\Support\KeptConnector;
use App\Support\Network;
use App\Support\QuietJobs;
use App\Support\StrangerSite;
use App\Support\Tenancy\Tenant;
use App\Support\Visits;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Horizon;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('db.connector.pgsql', KeptConnector::class);
        $this->app->scoped(Tenant::class);
        $this->app->extend('queue.failer', fn (object $usual, Application $app) => $usual instanceof DatabaseUuidFailedJobProvider ? new FailedJobs($app->make('db'), config('queue.failed.database'), (string) config('queue.failed.table')) : $usual);

        $this->app->singleton(JobRepository::class, QuietJobs::class);

        $this->app->bind(SmsSender::class, fn () => match (true) {
            config('poshora.sms') === 'log' && ! $this->app->isProduction() => new LogSmsSender,
            default => throw new RuntimeException('No SMS sender is set up.'),
        });

        $this->app->bind(CourierDesk::class, fn () => match (true) {
            config('poshora.couriers.driver') === 'practice' && ! $this->app->isProduction() => new CourierDesk(practice: true),
            config('poshora.couriers.driver') === 'real' => new CourierDesk,
            default => throw new RuntimeException('No couriers are set up.'),
        });

        $this->app->bind(AdDesk::class, fn () => match (true) {
            config('poshora.ads.driver') === 'practice' && ! $this->app->isProduction() => new AdDesk(practice: true),
            config('poshora.ads.driver') === 'real' => new AdDesk,
            default => throw new RuntimeException('No ad accounts are set up.'),
        });

        $this->app->bind(SpendReader::class, fn () => match (true) {
            config('poshora.ads.driver') === 'practice' && ! $this->app->isProduction() => new PracticeSpend,
            config('poshora.ads.driver') === 'real' => new MetaSpend,
            default => throw new RuntimeException('No ad accounts are set up.'),
        });

        $this->app->bind(AdMaker::class, fn () => match (true) {
            config('poshora.ads.make') === 'practice' && ! $this->app->isProduction() => new PracticeMaker,
            config('poshora.ads.make') === 'real' => new MetaMaker,
            default => new NoMaker,
        });

        $this->app->bind(Mailbox::class, fn () => match (true) {
            config('poshora.inbox.driver') === 'practice' && ! $this->app->isProduction() => new PracticeMailbox,
            config('poshora.inbox.driver') === 'real' => $this->app->make(MetaMailbox::class),
            default => throw new RuntimeException('No inbox is set up.'),
        });

        $this->app->bind(PayDoor::class, fn () => match (true) {
            config('poshora.pay.driver') === 'practice' && ! $this->app->isProduction() => new PracticePay,
            config('poshora.pay.driver') === 'real' && filled(config('poshora.pay.bkash')) => $this->app->make(Bkash::class),
            default => new NoPay,
        });

        // Nobody is stopped if there is no writer, so this one never throws.
        $this->app->bind(SignMaker::class, fn () => match (true) {
            config('poshora.signs.driver') === 'practice' && ! $this->app->isProduction() => new PracticeSigns,
            config('poshora.signs.driver') === 'real' && isset(RealSigns::ASKED[(string) config('poshora.signs.company')]) && filled(config('poshora.signs.model')) => new RealSigns((string) config('poshora.signs.company'), (string) config('poshora.signs.model')),
            default => new NoSigns,
        });
        $this->app->bind(Writer::class, fn () => match (true) {
            config('poshora.writer.driver') === 'practice' && ! $this->app->isProduction() => new PracticeWriter,
            config('poshora.writer.driver') === 'real' && isset(RealWriter::KEEPS_NOTHING[(string) config('poshora.writer.company')]) && filled(config('poshora.writer.model')) => new RealWriter((string) config('poshora.writer.company'), (string) config('poshora.writer.model')),
            default => new NoWriter,
        });

        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(StrangerSite::addressesOf(...)));
        $this->app->bind(PhoneCompany::class, fn () => config('poshora.calls.driver') === 'practice' && ! $this->app->isProduction() ? new PracticePhones : new NoPhones);
        $names = fn (): bool => config('poshora.names.driver') === 'practice' && ! $this->app->isProduction();
        $this->app->bind(NameSeller::class, fn () => $names() ? new PracticeSeller : new NoSeller);
        $this->app->bind(Dns::class, fn () => $names() ? new PracticeDns(new SystemDns) : new SystemDns);
        $this->app->bind(DomainHost::class, fn () => match (true) {
            config('poshora.domains.driver') === 'local' && ! $this->app->isProduction() => new LocalDomainHost,
            config('poshora.domains.driver') === 'cloudflare' && filled(config('services.cloudflare.token')) && filled(config('services.cloudflare.zone')) => new CloudflareDomainHost((string) config('services.cloudflare.token'), (string) config('services.cloudflare.zone')),
            default => throw new RuntimeException('No domain service is set up.'),
        });
    }

    public function boot(): void
    {
        QuietWords::forPages();
        // As the framework makes its own, with our keeper in it.
        Session::extend('redis', function (Application $app): Visits {
            $on = function (string $connection): Repository {
                $cache = clone Cache::store('redis');
                $store = $cache->getStore();
                $store instanceof RedisStore && $store->setConnection($connection);

                return $cache;
            };

            return new Visits($on((string) config('session.connection', 'default')), (int) config('session.lifetime'), $on('strangers'));
        });
        Horizon::auth(fn (): bool => false);
        Model::shouldBeStrict(! $this->app->isProduction());

        // What a payment has said about a courier's charge has to follow the order.
        OrderEvent::created(fn (OrderEvent $event) => app(Charges::class)->follow($event));

        // Bound by name, so a page is checked even if its method does not ask for the shop.
        Route::model('shop', Shop::class);

        // The visitor's address and https only. A name sent by the visitor must
        // never decide which site this is.
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        if (filled(config('poshora.trusted_proxies'))) {
            TrustProxies::at((string) config('poshora.trusted_proxies'));
        }

        Event::listen(MessageLogged::class, LogCount::note(...));
        // "/up" says no when the database or the memory of the server is gone.
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');
            Cache::get('watch:beat:clock');
        });

        // A worker lives for hours. The last job's shop must never leak into the next.
        Queue::before(fn () => $this->app->make(Tenant::class)->forget());

        // A page number is typed by strangers too. A giant one cannot even be counted with.
        Paginator::currentPageResolver(function (string $name = 'page'): int {
            $page = request()->query($name);

            return is_string($page) && preg_match('/^[1-9]\d{0,5}$/D', $page) === 1 ? (int) $page : 1;
        });

        RateLimiter::for('looks', fn (Request $request) => Limit::perMinute(6)->by((string) $request->user()?->getAuthIdentifier()));
        // Each one is a question to another company.
        RateLimiter::for('names', fn (Request $request) => Limit::perMinute(20)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('sign-in', fn (Request $request) => Limit::perMinute(20)->by(Network::of((string) $request->ip())));
        // One courier may have a lot to say, a stranger who guesses addresses may not.
        // Many phones share one address on mobile internet, so each key is counted by itself.
        RateLimiter::for('hooks', fn (Request $request) => $request->is('hooks/pay-phone', 'hooks/pay-phone/leave')
            ? [Limit::perMinute(120)->by('pay-phone '.hash('sha256', (string) $request->bearerToken())), Limit::perMinute(6000)->by('pay-phone '.$request->ip())]
            : Limit::perMinute($request->is('hooks/meta') ? 6000 : 600)->by($request->path().'|'.$request->ip()));
        // Eight signs for ten minutes are too many to guess at this pace, from one place or from everywhere together.
        // The limit for all is wide, or a few places with wrong codes could keep every shop from adding a phone.
        RateLimiter::for('codes', fn (Request $request) => [Limit::perMinute(10)->by(Network::of((string) $request->ip())), Limit::perMinute(6000)->by('codes')]);
        // Small questions a form asks while somebody types.
        RateLimiter::for('typing', fn (Request $request) => Limit::perMinute(120)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('help', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute(60)->by((string) ($request->user()?->getAuthIdentifier() ?? Network::of((string) $request->ip()))));
    }
}

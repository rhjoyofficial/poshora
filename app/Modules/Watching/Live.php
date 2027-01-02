<?php

namespace App\Modules\Watching;

use App\Support\Hosts;
use Illuminate\Support\Str;

/** The settings of a live server, read before a release is switched on. A forgotten one is found here and not by a seller. */
final class Live
{
    private const MAY_BE_PRACTICE = [
        'couriers.driver' => 'COURIER_DRIVER', 'names.driver' => 'NAME_DRIVER', 'pay.driver' => 'PAY_DRIVER', 'inbox.driver' => 'INBOX_DRIVER',
        'ads.driver' => 'ADS_DRIVER', 'ads.make' => 'ADS_MAKE_DRIVER', 'writer.driver' => 'WRITER_DRIVER', 'signs.driver' => 'SIGNS_DRIVER',
        'woo' => 'WOO_DRIVER', 'calls.driver' => 'CALLS_DRIVER',
    ];

    /** @return list<string> what has to be put right first */
    public static function faults(): array
    {
        $url = self::text('app.url');
        $faults = [
            'APP_ENV is not production' => ! app()->isProduction(),
            'APP_DEBUG is on, so an error shows our code and settings' => (bool) config('app.debug'),
            'APP_KEY is empty' => self::text('app.key') === '',
            'APP_URL does not begin with https://' => ! str_starts_with($url, 'https://'),
            'APP_URL is a name for this computer only' => self::isLocal((string) parse_url($url, PHP_URL_HOST)),
            'SHOP_DOMAIN is a name for this computer only' => self::isLocal(self::text('poshora.shop_domain')),
            'DOMAIN_TARGET is a name for this computer only' => self::isLocal(self::text('poshora.domains.target')),
            'DOMAIN_BARE_IP is this computer' => str_starts_with(self::text('poshora.domains.bare_ip'), '127.'),
            'DOMAIN_DRIVER says yes to every name' => self::text('poshora.domains.driver') === 'local',
            'SESSION_SECURE_COOKIE is off' => config('session.secure') !== true,
            'SESSION_ENCRYPT is off' => config('session.encrypt') !== true,
            'TRUSTED_PROXIES is empty, so all visitors look like one' => self::text('poshora.trusted_proxies') === '',
            'TRUSTED_PROXIES trusts everybody' => preg_match('~\*|/0\b|REMOTE_ADDR~', self::text('poshora.trusted_proxies')) === 1,
            'SESSION_DRIVER, CACHE_STORE and QUEUE_CONNECTION have to be redis' => [config('session.driver'), config('cache.default'), config('queue.default')] !== ['redis', 'redis', 'redis'],
            'REDIS_PASSWORD is empty' => self::text('database.redis.default.password') === '',
            'DB_PASSWORD is empty or the one from the example' => in_array(self::text('database.connections.pgsql.password'), ['', 'local_only'], true),
            'DB_OWNER_PASSWORD stands in the settings of the website, which must never own the tables' => self::text('database.connections.owner.password') !== '',
            'APP_MAINTENANCE_DRIVER has to be cache and its store redis, or only one container hears it' => [config('app.maintenance.driver'), config('app.maintenance.store')] !== ['cache', 'redis'],
            'LOG_LEVEL is debug' => self::text('logging.channels.daily.level') === 'debug',
            'SMS_DRIVER only writes into a file, so nobody can sign in' => self::text('poshora.sms') === 'log',
            'WATCH is off or has no phone, so nobody hears when something breaks' => config('poshora.watch.on') !== true || self::text('poshora.watch.phones') === '',
            'WATCH_BACKUP is empty, so nobody hears when the backup stops' => self::text('poshora.watch.backup') === '',
        ];
        foreach (self::MAY_BE_PRACTICE as $key => $name) {
            $faults["$name is practice"] = self::text("poshora.$key") === 'practice';
        }

        return array_keys(array_filter($faults));
    }

    /** @return list<string> allowed, but somebody should know it */
    public static function notes(): array
    {
        return array_keys(array_filter([
            'WATCH_BEAT is empty: if the whole server dies, nobody is told' => self::text('poshora.watch.beat') === '',
            'MAIL_MAILER only writes into the log' => self::text('mail.default') === 'log',
            'COMPANY_ADDRESS is empty, and it stands on the bills' => self::text('poshora.company.address') === '',
            'SHOP_DOMAIN and the name of the app belong to one bought name: for a browser every shop is then the same site as the seller side' => self::bought(Hosts::admin()) === self::bought(self::text('poshora.shop_domain')),
            'OUR_BKASH_... is not complete: no shop can pay its plan, so all are free' => in_array('', array_map(strval(...), array_values((array) config('poshora.bills.keys'))), true),
        ]));
    }

    private static function text(string $key): string
    {
        $value = config($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** example.com of app.example.com, and example.com.bd of app.example.com.bd. */
    private static function bought(string $host): string
    {
        $parts = explode('.', $host);
        $two = strlen((string) end($parts)) === 2 && in_array($parts[count($parts) - 2] ?? '', ['com', 'net', 'org', 'edu', 'gov', 'co', 'ac', 'info'], true);

        return implode('.', array_slice($parts, $two ? -3 : -2));
    }

    private static function isLocal(string $host): bool
    {
        return $host === '' || Str::endsWith(".$host", ['.localhost', '.test', '.local', '.example', '.example.com']) || filter_var($host, FILTER_VALIDATE_IP) !== false;
    }
}

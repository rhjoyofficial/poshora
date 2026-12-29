<?php

namespace App\Support;

/** Admin pages and shops live on different names, so a shop page never gets an admin cookie. */
final class Hosts
{
    public static function admin(): string
    {
        return (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    /** A full address with the scheme and port that we run on. */
    public static function url(string $host, string $path = '/'): string
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';
        $port = parse_url((string) config('app.url'), PHP_URL_PORT);

        return "$scheme://$host".($port ? ":$port" : '').'/'.ltrim($path, '/');
    }

    public static function isOurs(string $host): bool
    {
        foreach ([self::admin(), config('poshora.shop_domain'), config('poshora.domains.target')] as $ours) {
            if ($host === $ours || str_ends_with($host, ".$ours")) {
                return true;
            }
        }

        return false;
    }
}

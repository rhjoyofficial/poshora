<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;

/**
 * Where visits are kept. Whoever is signed in stays so for a month. A stranger gets two hours and little room, and only
 * so many are begun: otherwise somebody fills the memory with empty visits, and then real people are thrown out.
 */
final class Visits extends CacheBasedSessionHandler
{
    public const STRANGER_MINUTES = 120;

    /** Of one network. Many phones can share one address. */
    public const NEW_A_MINUTE = 300;

    public const NEW_AN_HOUR = 2000;

    /** Of all strangers together. Who is signed in already notices nothing when they are used up. */
    public const ALL_AN_HOUR = 15_000;

    /** Of one person. A browser that never brings its visit back gets a new one each time. */
    public const OWN_AN_HOUR = 120;

    /** Letters, as they are kept. */
    public const STRANGER_ROOM = 8000;

    public const ROOM = 300_000;

    public function __construct(Repository $cache, int $minutes)
    {
        parent::__construct($cache, $minutes);
    }

    /**
     * @param  string  $sessionId
     * @param  string  $data
     */
    public function write($sessionId, $data): bool
    {
        $person = Auth::guard('web')->hasUser() ? (string) Auth::guard('web')->id() : null;
        if (strlen($data) > ($person === null ? self::STRANGER_ROOM : self::ROOM) || (! $this->cache->has($sessionId) && ! $this->mayBegin($person))) {
            return true;
        }

        return $this->cache->put($sessionId, $data, ($person === null ? min($this->minutes, self::STRANGER_MINUTES) : $this->minutes) * 60);
    }

    private function mayBegin(?string $person): bool
    {
        if ($person !== null) {
            return Counter::hit("visits-of:$person", 3600) <= self::OWN_AN_HOUR;
        }
        $network = Network::of((string) request()->ip());

        return Counter::hit("visits:$network", 60) <= self::NEW_A_MINUTE
            && Counter::hit("visits-hour:$network", 3600) <= self::NEW_AN_HOUR
            && Counter::hit('visits-all', 3600) <= self::ALL_AN_HOUR;
    }
}

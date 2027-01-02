<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;

/**
 * Where visits are kept. Whoever is signed in stays so for a month. A stranger gets two hours, and one network can
 * begin only so many: otherwise somebody fills the memory with empty visits, and then real people are thrown out.
 */
final class Visits extends CacheBasedSessionHandler
{
    public const STRANGER_MINUTES = 120;

    public const NEW_A_MINUTE = 300;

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
        if (Auth::guard('web')->hasUser()) {
            return parent::write($sessionId, $data);
        }
        if (! $this->cache->has($sessionId) && Counter::hit('visits:'.Network::of((string) request()->ip()), 60) > self::NEW_A_MINUTE) {
            return true;
        }

        return $this->cache->put($sessionId, $data, min($this->minutes, self::STRANGER_MINUTES) * 60);
    }
}

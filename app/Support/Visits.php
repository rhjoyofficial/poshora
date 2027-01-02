<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;

/**
 * Where visits are kept. Whoever is signed in stays so for a month. A stranger gets two hours and little room, in a
 * memory of their own where the oldest make place (server/compose.yaml). Somebody who begins endless empty visits then
 * pushes out their own, and never one of a person who is signed in.
 */
final class Visits extends CacheBasedSessionHandler
{
    public const STRANGER_MINUTES = 120;

    /** Of one network. Many phones can share one address. */
    public const NEW_A_MINUTE = 300;

    /** Of one person. A browser that never brings its visit back gets a new one each time. */
    public const OWN_AN_HOUR = 120;

    public const OWN_A_DAY = 300;

    /** Letters, as they are kept. */
    public const STRANGER_ROOM = 8000;

    public const ROOM = 120_000;

    public function __construct(Repository $cache, int $minutes, private readonly Repository $strangers)
    {
        parent::__construct($cache, $minutes);
    }

    /** @param  string  $sessionId */
    public function read($sessionId): string
    {
        return (string) ($this->cache->get($sessionId) ?? $this->strangers->get("stranger:$sessionId", ''));
    }

    /** @param  string  $sessionId */
    public function destroy($sessionId): bool
    {
        $this->strangers->forget("stranger:$sessionId");

        return $this->cache->forget($sessionId);
    }

    /**
     * @param  string  $sessionId
     * @param  string  $data
     */
    public function write($sessionId, $data): bool
    {
        $person = $this->person();
        if ($person !== null) {
            return strlen($data) > self::ROOM || (! $this->cache->has($sessionId) && ! $this->mayBegin($person))
                || $this->cache->put($sessionId, $data, $this->minutes * 60);
        }
        $name = "stranger:$sessionId";
        if (strlen($data) > self::STRANGER_ROOM
            || (! $this->strangers->has($name) && Counter::hit('visits:'.Network::of((string) request()->ip()), 60) > self::NEW_A_MINUTE)) {
            return true;
        }
        // Somebody who was signed in until now. What is read first must not be the old one.
        $this->cache->forget($sessionId);

        return $this->strangers->put($name, $data, min($this->minutes, self::STRANGER_MINUTES) * 60);
    }

    /** Also when a page ended before anybody asked who it is: the visit still says it. */
    private function person(): ?string
    {
        $guard = Auth::guard('web');
        $id = $guard->hasUser() ? $guard->id() : (request()->hasSession() ? request()->session()->get($guard->getName()) : null);

        return is_int($id) || is_string($id) ? (string) $id : null;
    }

    private function mayBegin(string $person): bool
    {
        return Counter::hit("visits-of:$person", 3600) <= self::OWN_AN_HOUR && Counter::hit("visits-day:$person", 86400) <= self::OWN_A_DAY;
    }
}

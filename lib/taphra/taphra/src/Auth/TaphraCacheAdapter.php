<?php
namespace Taphra\Auth;

/**
 * PSR-16 adapter over Taphra\Cache\Cache.
 *
 * Used automatically by Services::cache() when no explicit PSR-16 driver has
 * been configured. This is the zero-config path for apps running inside the
 * Taphra framework. Standalone usage requires calling Auth::setCacheDriver()
 * with any PSR-16 implementation.
 *
 * It also offers add() (AddIfAbsentInterface) and deleteIfEquals()
 * (CompareAndDeleteInterface), atomic on the framework's cachers, which TOTP
 * and webhook replay protection use to claim a code or an event id once and
 * to release only their own claim.
 */
class TaphraCacheAdapter implements \Psr\SimpleCache\CacheInterface, \Taphra\Cache\AddIfAbsentInterface, \Taphra\Cache\CompareAndDeleteInterface
{
    /**
     * The framework cache configured by app.caching.method.
     *
     * @throws AuthException When that cache is not available (its PHP extension is missing).
     */
    private function store(): \Taphra\Cache\Cache
    {
        $cache = \Taphra\Cache\Cache::getInstance();
        if ($cache === null) {
            throw new AuthException(
                'Auth needs a cache (TOTP replay protection, JWT revocation, reset and verification tokens), '
                . 'but the cache app.caching.method selects is not available. Install its PHP extension, '
                . 'choose another caching method, or call Auth::setCacheDriver() with a PSR-16 cache.'
            );
        }
        return $cache;
    }

    /**
     * Read a value, or $default on a miss. The framework cache reports a miss
     * as false, so a stored false also comes back as $default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->store()->read($key);
        return $value === false ? $default : $value;
    }

    /**
     * Store a value. $ttl is in seconds or a DateInterval; null means no
     * expiry. As PSR-16 requires, a TTL of zero or less stores nothing and
     * deletes the key (the item is already expired).
     */
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        if ($ttl === null) {
            return $this->store()->write($key, $value, 0);
        }
        $seconds = $ttl instanceof \DateInterval
            ? (int) \DateTime::createFromFormat('U', '0')->add($ttl)->format('U')
            : $ttl;
        if ($seconds <= 0) {
            $this->store()->delete($key);
            return true;
        }
        return $this->store()->write($key, $value, $seconds);
    }

    /**
     * Store a value only when the key holds none, in one atomic step (see
     * AddIfAbsentInterface). $ttl is in seconds and 0 means no expiry, as for
     * every add(); unlike set(), 0 does not expire the item.
     *
     * @throws AuthException When the framework cache is not available.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        return $this->store()->add($key, $value, max(0, $ttl));
    }

    /**
     * Delete the key only while it holds $value, in one atomic step (see
     * CompareAndDeleteInterface).
     *
     * @throws AuthException When the framework cache is not available.
     */
    public function deleteIfEquals(string $key, mixed $value): bool
    {
        return $this->store()->deleteIfEquals($key, $value);
    }

    /** Remove one entry; always reports success. */
    public function delete(string $key): bool
    {
        $this->store()->delete($key);
        return true;
    }

    /** Flush the framework cache (see Cache::clear()), not only the Auth entries; always reports success. */
    public function clear(): bool
    {
        $this->store()->clear();
        return true;
    }

    /**
     * Read several keys; each missing one maps to $default.
     *
     * @param  iterable<string> $keys
     * @return array<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    /**
     * Store several key => value pairs with the same TTL (see set(): zero or
     * less deletes them); always reports success.
     *
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }
        return true;
    }

    /**
     * Remove several entries; always reports success.
     *
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }

    /** Whether the key is cached (an entry holding false counts as missing). */
    public function has(string $key): bool
    {
        return $this->store()->read($key) !== false;
    }
}

<?php
namespace Taphra\Cache;

use Taphra\TaphraObject;
use Taphra\Cache\InvalidCacheKeyException;
use Taphra\Cache\CacheStats;

/**
 * Abstract base for all Taphra cache backends.
 *
 * Implements PSR-16 SimpleCache (`Psr\SimpleCache\CacheInterface`) so that
 * any backend can be passed to third-party libraries that typehint against
 * the standard interface.
 *
 * ## Internal API (implement in subclasses)
 *
 *   write($key, $value, int $ttl = 0): bool   // ttl 0 = no expiry
 *   read($key, &$found): mixed
 *   delete($key): bool
 *   clear($app = ''): bool
 *
 * ## PSR-16 API (concrete, delegates to internal API)
 *
 *   get($key, $default = null): mixed
 *   set($key, $value, $ttl = null): bool
 *   getMultiple($keys, $default = null): iterable
 *   setMultiple($values, $ttl = null): bool
 *   deleteMultiple($keys): bool
 *   has($key): bool
 *
 * ## Convenience
 *
 *   remember($key, $ttl, callable $callback): mixed
 */
abstract class AbstractCacher extends TaphraObject
    implements \Psr\SimpleCache\CacheInterface
{
    protected $config;

    abstract public function __construct(mixed $config = '');

    /**
     * Write a value to the cache.
     *
     * @param  string $key
     * @param  mixed  $value
     * @param  int    $ttl   Seconds until expiry; 0 means no expiry.
     * @return bool
     */
    abstract public function write(mixed $key, mixed $value, mixed $ttl = 0): bool;

    /**
     * Read a value from the cache.
     *
     * @param  string $key
     * @param  bool   $found  Set to true on hit, false on miss (by reference).
     * @return mixed          Cached value, or false on miss.
     */
    abstract public function read(mixed $key, bool &$found): mixed;

    /**
     * Delete a single key.
     *
     * @param  string $key
     * @return bool
     */
    abstract public function delete(mixed $key): bool;

    /**
     * Flush all cache entries for the given app (or the current app).
     *
     * @param  string $app  App directory name; defaults to current app.
     * @return bool
     */
    abstract public function clear(mixed $app = ''): bool;

    // -------------------------------------------------------------------------
    // PSR-16 CacheInterface
    // -------------------------------------------------------------------------

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function get(mixed $key, mixed $default = null): mixed
    {
        $this->assertValidKey($key);
        $found  = false;
        $result = $this->read($key, $found);
        return $found ? $result : $default;
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function set(mixed $key, mixed $value, mixed $ttl = null): bool
    {
        $this->assertValidKey($key);
        return $this->write($key, $value, $this->normalizeTtl($ttl));
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function getMultiple(mixed $keys, mixed $default = null): iterable
    {
        $this->assertIterable($keys, 'keys');
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function setMultiple(mixed $values, mixed $ttl = null): bool
    {
        $this->assertIterable($values, 'values');
        $ttlSeconds = $this->normalizeTtl($ttl);
        $ok = true;
        foreach ($values as $key => $value) {
            $this->assertValidKey($key);
            if (!$this->write($key, $value, $ttlSeconds)) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function deleteMultiple(mixed $keys): bool
    {
        $this->assertIterable($keys, 'keys');
        $ok = true;
        foreach ($keys as $key) {
            $this->assertValidKey($key);
            if (!$this->delete($key)) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidCacheKeyException
     */
    public function has(mixed $key): bool
    {
        $this->assertValidKey($key);
        $found = false;
        $this->read($key, $found);
        return $found;
    }

    // -------------------------------------------------------------------------
    // Convenience
    // -------------------------------------------------------------------------

    /**
     * Get a cached value, or compute and cache it if absent.
     *
     * @param  string                   $key
     * @param  int|\DateInterval|null   $ttl       Seconds, DateInterval, or null (no expiry).
     * @param  callable                 $callback  Called with no arguments when the key is missing.
     * @return mixed
     * @throws InvalidCacheKeyException
     */
    public function remember(string $key, mixed $ttl, callable $callback): mixed
    {
        $found  = false;
        $cached = $this->read($key, $found);
        if ($found) {
            return $cached;
        }
        $value = $callback();
        $this->write($key, $value, $this->normalizeTtl($ttl));
        return $value;
    }

    // -------------------------------------------------------------------------
    // Instrumentation helpers (call from subclass read()/write())
    // -------------------------------------------------------------------------

    /**
     * Record a cache read result in CacheStats.
     *
     * @param bool $hit
     */
    protected function statRead(bool $hit): void
    {
        CacheStats::recordRead(static::class, $hit);
    }

    /**
     * Record a cache write in CacheStats.
     */
    protected function statWrite(): void
    {
        CacheStats::recordWrite(static::class);
    }

    // -------------------------------------------------------------------------
    // Key utilities (kept for internal use)
    // -------------------------------------------------------------------------

    public function genKey(mixed $name): string
    {
        return md5($name);
    }

    public function genUniqKey(mixed $name): string
    {
        return uniqid(md5($name));
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Convert a PSR-16 TTL value to an integer number of seconds.
     *
     * @param  int|\DateInterval|null $ttl
     * @return int  0 means no expiry.
     */
    protected function normalizeTtl(mixed $ttl): int
    {
        if ($ttl === null) {
            return 0;
        }
        if ($ttl instanceof \DateInterval) {
            $now = new \DateTimeImmutable();
            return (int) $now->add($ttl)->getTimestamp() - (int) $now->getTimestamp();
        }
        return (int) $ttl;
    }

    /**
     * Validate a PSR-16 cache key.
     *
     * PSR-16 forbids the characters: { } ( ) / \ @ :
     *
     * @param  mixed $key
     * @throws InvalidCacheKeyException
     */
    protected function assertValidKey(mixed $key): void
    {
        if (!is_string($key) || $key === '') {
            throw new InvalidCacheKeyException(
                'Cache key must be a non-empty string, got: ' . gettype($key)
            );
        }
        if (preg_match('/[{}()\/@:\\\\]/', $key)) {
            throw new InvalidCacheKeyException(
                "Cache key contains reserved characters ({}()/\\@:): {$key}"
            );
        }
    }

    /**
     * @param  mixed  $value
     * @param  string $label
     * @throws \InvalidArgumentException
     */
    private function assertIterable(mixed $value, string $label): void
    {
        if (!is_array($value) && !($value instanceof \Traversable)) {
            throw new InvalidCacheKeyException(
                "Cache {$label} must be an array or Traversable."
            );
        }
    }
}

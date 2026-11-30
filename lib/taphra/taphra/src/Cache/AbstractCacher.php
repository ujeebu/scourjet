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
 *   add($key, $value, int $ttl = 0): bool     // store only when absent; override atomically
 *   deleteIfEquals($key, $value): bool        // delete only while it holds $value; override atomically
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
    implements \Psr\SimpleCache\CacheInterface, AddIfAbsentInterface, CompareAndDeleteInterface
{
    /**
     * The classes a cached value may contain when it is read back: the rows
     * and collections DataStore queries return, so they round-trip. A row
     * holds column values (DateTime objects for datetime casts) and its
     * preloaded relations as DataStoreCollection; a collection holds rows.
     * Any other object comes back as __PHP_Incomplete_Class: cache contents
     * never make unserialize() build an arbitrary class.
     *
     * @var list<string>
     */
    public const ALLOWED_CLASSES = [
        'Taphra\\DataStoreRow',
        'Taphra\\DataStoreCollection',
        \DateTime::class,
        \DateTimeImmutable::class,
    ];

    protected $config;

    /**
     * Set up the backend from its settings (for example
     * ['servers' => ...] for Redis and Memcache); backends without settings
     * ignore $config.
     */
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
    // Fixed-window counters (RateLimiter)
    // -------------------------------------------------------------------------

    /**
     * Add one to a counter that lives $window seconds from its first hit and
     * return it as ['count' => n, 'reset' => unix time it expires].
     *
     * FileCacher (file lock) and RedisCacher (INCR) make this atomic, so
     * parallel requests never count the same hit twice. This default reads
     * and writes, which is enough for one process (APCu, Memcache: override
     * it for strict limits under concurrency).
     *
     * @return array{count: int, reset: int}
     */
    public function increment(string $key, int $window): array
    {
        $now     = time();
        $counter = self::liveCounter($this->counterRead($key), $now) ?? ['count' => 0, 'reset' => $now + max(1, $window)];
        $counter['count']++;
        $this->write($key, $counter, max(1, $counter['reset'] - $now));
        return $counter;
    }

    /**
     * The current counter for $key, or null when there is none (or it expired).
     *
     * @return array{count: int, reset: int}|null
     */
    public function counter(string $key): ?array
    {
        return self::liveCounter($this->counterRead($key), time());
    }

    /** Remove a counter. */
    public function forgetCounter(string $key): void
    {
        $this->delete($key);
    }

    // -------------------------------------------------------------------------
    // Add if absent (claims)
    // -------------------------------------------------------------------------

    /**
     * Store $value under $key only when the key holds no live value (see
     * AddIfAbsentInterface); $ttl in seconds, 0 for no expiry.
     *
     * This default reads, then writes: it is not atomic, so two parallel
     * calls can both return true. FileCacher, RedisCacher, MemcacheCacher and
     * APCCacher override it with an atomic operation; a custom cacher used to
     * claim something once (TOTP codes, webhook event ids) must do the same.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        $found = false;
        $this->read($key, $found);
        return $found ? false : $this->write($key, $value, $ttl);
    }

    /**
     * Delete $key only while it holds $value (see CompareAndDeleteInterface).
     *
     * This default never deletes and returns false: a get() then delete()
     * could remove a newer value written in between, so a claim stays until
     * it expires. FileCacher, RedisCacher, MemcacheCacher and APCCacher
     * override it with an atomic version; a custom cacher should too.
     */
    public function deleteIfEquals(string $key, mixed $value): bool
    {
        return false;
    }

    /** unserialize() for cached values, limited to ALLOWED_CLASSES. */
    protected static function unserializeValue(string $data): mixed
    {
        return unserialize($data, ['allowed_classes' => self::ALLOWED_CLASSES]);
    }

    /** The raw stored counter value, or null on a miss (so a stored false is not mistaken for a hit). */
    private function counterRead(string $key): mixed
    {
        $found = false;
        $value = $this->read($key, $found);
        return $found ? $value : null;
    }

    /** @return array{count: int, reset: int}|null */
    protected static function liveCounter(mixed $value, int $now): ?array
    {
        if (is_array($value) && isset($value['count'], $value['reset']) && (int) $value['reset'] > $now) {
            return ['count' => (int) $value['count'], 'reset' => (int) $value['reset']];
        }
        return null;
    }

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

    /** md5 of $name followed by a uniqid() suffix: a different key on each call (time based, not random). */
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

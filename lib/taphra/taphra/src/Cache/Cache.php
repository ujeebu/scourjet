<?php
namespace Taphra\Cache;

use Taphra\TaphraObject;
use Taphra\TaphraException;
use Taphra\Config;
use Taphra\Event;
use Taphra\Logger;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Cache facade — singleton that wraps a pluggable cache driver.
 *
 * The active driver is selected from `app.caching.method` in `app.yml`:
 *   - `file`      — filesystem cache (default, no external service needed)
 *   - `apc`       — APCu in-memory cache (requires `ext-apcu`)
 *   - `memcache`  — Memcache (requires `ext-memcache` and `app.caching.servers`)
 *   - `redis`     — Redis via a RedisCacher (requires `app.caching.servers`)
 *
 * Caching is event-driven: DataStore `find()` calls pass a `CacheRules` object
 * that declares invalidation events and a TTL.  When `triggerCacheEvent()` is
 * called, all cache entries that subscribed to that event are deleted atomically.
 *
 * ## Quick usage
 *
 *   // Remember pattern (most common):
 *   $user = Cache::getInstance()->remember('user-' . $id, 3600, function () use ($id) {
 *       return (new UserDataStore())->findOne(['id' => $id]);
 *   });
 *
 *   // Manual read/write:
 *   Cache::getInstance()->write('key', $value, 600);
 *   $value = Cache::getInstance()->read('key');
 *   Cache::getInstance()->delete('key');
 */
class Cache extends TaphraObject
{
    /** @var CacheRules|null  Application-level cache rules loaded from cache.yml. */
    private static $appCacheRules = null;

    /** @var bool|null  Cached result of hasCacheConfig() — avoids repeated file-stat calls. */
    private static $hasCacheConfig = null;

    /** @var AbstractCacher|false  The active cache driver. */
    protected $cacheDriver = false;

    /** @var static|null  Singleton instance. */
    protected static $instance = null;

    /**
     * Key under which the invalidation event → hash registry is stored.
     * All event subscriptions share this single registry entry.
     */
    const INVALIDATION_EVENTS_HOLDER_KEY = '__CACHE_CONSUMERS__';

    /**
     * Load application cache rules from cache.yml into the static cache.
     * Called lazily on first use of `getActionCacheRules()`.
     */
    static protected function init(): void
    {
        self::$appCacheRules = \Taphra\Framework::getInstance()->getConfigManager('cache');
    }

    /**
     * @param AbstractCacher $driver  The backing cache driver.
     */
    protected function __construct(AbstractCacher &$driver)
    {
        $this->cacheDriver = $driver;
    }

    // ── Factory / singleton ───────────────────────────────────────────────────

    /**
     * Returns true if `cache.yml` exists with controller-level rules, without
     * initialising the full Cache/FileCacher stack.
     *
     * The result is stored in a static property for the lifetime of the request
     * so subsequent calls cost no I/O.
     *
     * @return bool
     */
    public static function hasCacheConfig(): bool
    {
        if (self::$hasCacheConfig !== null) {
            return self::$hasCacheConfig;
        }

        if (self::$instance !== null) {
            return self::$hasCacheConfig = true;
        }

        if (defined('TPHR_OPTIMIZED')) {
            return self::$hasCacheConfig = (bool) ($GLOBALS['__tphr_frozen']['has_cache_config'] ?? false);
        }

        return self::$hasCacheConfig = (
            defined('APP_CONFIG_PATH') &&
            file_exists(APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'cache.yml')
        );
    }

    /**
     * Return the Cache singleton, creating it (and the underlying driver) on first call.
     *
     * @param  string $type     Override the driver type (uses `app.caching.method` when empty).
     * @param  bool   $nocache  Pass true to bypass the config cache when reading settings.
     * @return static|null      Returns null when the requested driver is unavailable
     *                          (e.g. APCu not installed) and falls through to no-op.
     */
    public static function getInstance(string $type = '', bool $nocache = false): ?self
    {
        if (self::$instance) {
            return self::$instance;
        }

        if (!$type) {
            $type = Config::get('app.caching.method', 'file', $nocache);
        }

        switch ($type) {
            case 'apc':
                if (function_exists('apcu_add')) {
                    $driver = new APCCacher();
                    self::$instance = new static($driver);
                } else {
                    Logger::entry('APCu is not installed', Logger::TYPE_WARNING, 'Cache');
                }
                break;

            case 'memcache':
                if (function_exists('memcache_connect')) {
                    $settings = ['servers' => Config::get('app.caching.servers')];
                    $driver   = new MemcacheCacher($settings);
                    self::$instance = new static($driver);
                } else {
                    Logger::entry('Memcache extension not installed', Logger::TYPE_WARNING, 'Cache');
                }
                break;

            case 'redis':
                $settings = ['servers' => Config::get('app.caching.servers')];
                $driver   = new RedisCacher($settings);
                self::$instance = new static($driver);
                break;

            default:
                $driver = new FileCacher();
                self::$instance = new static($driver);
                break;
        }

        // Wire Event::emit() → triggerCacheEvent() once, on first instantiation.
        if (self::$instance !== null) {
            $instance = self::$instance;
            Event::onAny(function (string $event) use ($instance): void {
                $instance->triggerCacheEvent($event);
            });
        }

        return self::$instance;
    }

    // ── Action / controller caching ───────────────────────────────────────────

    /**
     * Return the CacheRules declared in `cache.yml` for a given controller/action pair.
     *
     * Reads the `events` and `ttl` keys from the YAML structure
     * `<controller>.<action>`.  Returns a `CacheRules` with empty events and
     * zero TTL (i.e. no caching) when no rules are defined for that pair.
     *
     * @param  string $controller  Controller name (case-insensitive).
     * @param  string $action      Action name (case-insensitive).
     * @return CacheRules
     */
    public function getActionCacheRules(string $controller, string $action): CacheRules
    {
        if (!self::$appCacheRules) {
            self::init();
        }

        $rawRules = self::$appCacheRules->get(strtolower($controller) . '.' . strtolower($action));

        $cacheRules = new CacheRules();

        $events = [];
        if (!empty($rawRules['events']) && is_array($rawRules['events'])) {
            foreach ($rawRules['events'] as $ev => &$params) {
                $params = is_array($params) ? $params : [];
            }
            $events = $rawRules['events'];
        }

        $ttl = (isset($rawRules['ttl']) && $rawRules['ttl'] !== false && !is_array($rawRules['ttl']))
            ? (int) $rawRules['ttl']
            : 0;

        $cacheRules->setRules($events, $ttl);

        return $cacheRules;
    }

    /**
     * Return the cached output for a controller action, or false on cache miss.
     *
     * @param  string     $controller
     * @param  string     $action
     * @param  mixed      $params   Request parameters used to differentiate cache keys.
     * @param  bool       $found    Set to true by reference on cache hit.
     * @return mixed|false
     */
    public function getCachedAction(string $controller, string $action, mixed $params = false, bool &$found = false): mixed
    {
        $hash = $this->getActionHash($controller, $action, $params);
        return $this->getCachedObject($hash, $found);
    }

    /**
     * Store the output of a controller action in the cache.
     *
     * @param  string|array $output    The rendered output to cache (FrontController
     *                                 stores the body with its status and headers).
     * @param  CacheRules $cacheRules  TTL and invalidation event subscriptions.
     * @param  string     $controller
     * @param  string     $action
     * @param  mixed      $params
     * @return bool
     */
    public function cacheAction(string|array $output, CacheRules $cacheRules, string $controller, string $action, mixed $params = false): bool
    {
        $hash = $this->getActionHash($controller, $action, $params);
        return $this->cacheObject($hash, $output, $cacheRules);
    }

    // ── Generic object caching ────────────────────────────────────────────────

    /**
     * Store an arbitrary value in the cache under $hash, registering any
     * invalidation event subscriptions declared in $cacheRules.
     *
     * @param  string     $hash        Cache key.
     * @param  mixed      $value       Value to store.
     * @param  CacheRules $cacheRules  TTL and invalidation events.
     * @return bool
     * @throws TaphraException  If the underlying driver fails to write.
     */
    public function cacheObject(string $hash, mixed $value, CacheRules $cacheRules): bool
    {
        $invalidationEvents = $cacheRules->getInvalidationEvents();
        $cacheExpiry        = $cacheRules->getTtl();

        if ($invalidationEvents) {
            foreach ($invalidationEvents as $event => $params) {
                $this->addInvalidatorToObject([$event => $params], $hash);
            }
        }

        if (!$this->cacheDriver->write($hash, $value, $cacheExpiry)) {
            throw new TaphraException('Could not write to Cache');
        }

        return true;
    }

    /**
     * Read an arbitrary cached value by hash.
     *
     * @param  string $hash   Cache key.
     * @param  bool   $found  Set to true by reference on cache hit.
     * @return mixed|false    Cached value, or false on miss.
     */
    public function getCachedObject(string $hash, bool &$found = false): mixed
    {
        return $this->cacheDriver->read($hash, $found);
    }

    /**
     * Execute $func with $params, caching its return value under a stable hash.
     *
     * On a cache miss, the function is called, its result is cached, and any
     * invalidation event subscriptions declared in $cacheRules are registered.
     * On a cache hit, the function is never called.
     *
     * When $cacheRules is null, the function is always called and the result
     * is never cached.
     *
     * @param  callable        $func        Callable to invoke on cache miss.
     * @param  array|false     $params      Arguments forwarded to $func.
     * @param  CacheRules|null $cacheRules  Null = no caching.
     * @param  bool            $found       Set to true by reference on cache hit.
     * @return mixed
     */
    public function getCachedFunctionOutput(mixed $func, mixed $params = false, ?CacheRules $cacheRules = null, bool &$found = false): mixed
    {
        $params = $params ?: [];

        if (!$cacheRules) {
            return call_user_func_array($func, $params);
        }

        $funcHash = self::getFunctionHash($func, $params);

        $invalidationEvents = $cacheRules->getInvalidationEvents();
        $cacheExpiry        = $cacheRules->getTtl();

        $cached = $this->cacheDriver->read($funcHash, $found);

        if ($found) {
            return $cached;
        }

        $funcReturn = call_user_func_array($func, $params);

        if ($invalidationEvents) {
            foreach ($invalidationEvents as $event => $eventParams) {
                $this->addInvalidatorToObject([$event => $eventParams], $funcHash);
            }
        }

        $this->cacheDriver->write($funcHash, $funcReturn, $cacheExpiry);

        return $funcReturn;
    }

    // ── Event-based invalidation ──────────────────────────────────────────────

    /**
     * Invalidate all cache entries that subscribed to the given event.
     *
     * When an application event fires (e.g. `user.updated`), call this method
     * with the same event name to delete every cache entry that declared that
     * event in its `CacheRules`.  The cache entries themselves are deleted;
     * the invalidation registry is left intact for future subscriptions.
     *
     * @param  string $event   Event name (must match what was declared in CacheRules).
     * @param  array  $params  Event parameters (must match what was declared).
     * Called automatically for every `Event::emit()` call via the `onAny` bridge
     * registered in `getInstance()`.  You rarely need to call this directly.
     *
     * @return bool  True when at least one entry was invalidated, false otherwise.
     */
    public function triggerCacheEvent(string $event, array $params = []): bool
    {
        $eventHash = $this->getEventHash($event, $params);

        $found       = false;
        $invalidators = $this->cacheDriver->read(self::INVALIDATION_EVENTS_HOLDER_KEY, $found);

        if ($found && isset($invalidators[$eventHash])) {
            foreach ($invalidators[$eventHash] as $hash) {
                $this->cacheDriver->delete($hash);
            }
            return true;
        }

        return false;
    }

    /**
     * Register $hash as a cache entry that should be deleted when $event fires.
     *
     * The registry is stored under INVALIDATION_EVENTS_HOLDER_KEY.  Each event
     * maps to a list of cache hashes; duplicate hashes are silently ignored.
     *
     * @param  array  $eventAndParams  Single-entry array: [eventName => paramsArray]
     * @param  string $hash            Cache key to invalidate on event.
     * @return bool
     */
    protected function addInvalidatorToObject(array $eventAndParams, string $hash): bool
    {
        $event     = (string) array_key_first($eventAndParams);
        $params    = $eventAndParams[$event];
        $eventHash = $this->getEventHash($event, $params);

        $found        = false;
        $invalidators = $this->cacheDriver->read(self::INVALIDATION_EVENTS_HOLDER_KEY, $found);
        if (!$found) {
            $invalidators = [];
        }

        if (!is_array($invalidators[$eventHash] ?? null)) {
            $invalidators[$eventHash] = [];
        }

        if (!in_array($hash, $invalidators[$eventHash], true)) {
            $invalidators[$eventHash][] = $hash;
        }

        return (bool) $this->cacheDriver->write(self::INVALIDATION_EVENTS_HOLDER_KEY, $invalidators);
    }

    // ── Hash helpers ──────────────────────────────────────────────────────────

    /**
     * Build a stable cache key for a controller action + params combination.
     *
     * @param  string $controller
     * @param  string $action
     * @param  mixed  $params
     * @return string
     */
    public function getActionHash(string $controller, string $action, mixed $params = false): string
    {
        $serialized = $params ? serialize($params) : '';
        return "__Controller_{$controller}::Action_{$action}__" . hash('sha256', $serialized);
    }

    /**
     * Build a stable cache key for a named object in an optional context.
     *
     * The $contextOrType qualifier must be unique across all objects of the
     * same name — the onus is on the caller to choose a collision-free value.
     *
     * @param  string $name           Object identifier.
     * @param  string $contextOrType  Optional type or context qualifier.
     * @return string
     */
    public function getObjectHash(string $name, string $contextOrType = ''): string
    {
        return "__Object__{$name}__{$contextOrType}";
    }

    /**
     * Build a stable cache key for a callable + params combination.
     *
     * @param  callable|array $func
     * @param  mixed          $params
     * @return string
     */
    public function getFunctionHash(mixed $func, mixed $params = false): string
    {
        $serializedParams = $params ? serialize($params) : '';
        $funcKey = (is_array($func) && is_object($func[0]))
            ? '_withparams_' . get_class($func[0]) . $func[1]
            : '_withparams_' . serialize($func);

        return $funcKey . '_' . hash('sha256', $serializedParams);
    }

    /**
     * Build a stable cache key for a template + params combination.
     *
     * @param  string $elementName  Template identifier.
     * @param  mixed  $params
     * @return string
     */
    public function getTemplateHash(string $elementName, mixed $params = false): string
    {
        $serialized = $params ? serialize($params) : '';
        return "__Template_{$elementName}__" . hash('sha256', $serialized);
    }

    /**
     * Build a stable hash for an event + params combination.
     * Used as the registry key for the invalidation event registry.
     *
     * @param  string $event
     * @param  array  $params
     * @return string
     */
    protected function getEventHash(string $event, array $params = []): string
    {
        return '__Event_' . ($params ? ($event . hash('sha256', serialize($params))) : $event);
    }

    // ── Low-level driver pass-throughs ────────────────────────────────────────

    /**
     * Write a value to the cache directly (no event registration).
     *
     * @param  string $key
     * @param  mixed  $value
     * @param  int    $ttl   Seconds until expiry; 0 = no expiry.
     * @return bool
     */
    public function write(string $key, mixed $value, int $ttl = 0): bool
    {
        return (bool) $this->cacheDriver->write($key, $value, $ttl);
    }

    /**
     * Store a value only when the key holds none, in one atomic step on the
     * built-in drivers (see AddIfAbsentInterface).
     *
     * @param  int  $ttl  Seconds until expiry; 0 = no expiry.
     * @return bool       true when this call stored the value.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        return $this->cacheDriver->add($key, $value, $ttl);
    }

    /**
     * Delete a key only while it holds $value, in one atomic step on the
     * built-in drivers (see CompareAndDeleteInterface).
     *
     * @return bool true when this call deleted the key.
     */
    public function deleteIfEquals(string $key, mixed $value): bool
    {
        return $this->cacheDriver->deleteIfEquals($key, $value);
    }

    /**
     * Read a value from the cache directly.
     *
     * @param  string $key
     * @return mixed|false  Cached value, or false on miss.
     */
    public function read(string $key): mixed
    {
        $found = false;
        return $this->cacheDriver->read($key, $found);
    }

    /**
     * Delete a single cache entry.
     *
     * @param  string $key
     * @return bool
     */
    public function delete(string $key): bool
    {
        return (bool) $this->cacheDriver->delete($key);
    }

    /**
     * Clear all cache entries for the current app (or a named app).
     *
     * Delegates to the configured driver:
     * - FileCacher  — deletes files under APP_TMP_PATH/Filecache/ (or ROOT_PATH/$app/tmp/Filecache/)
     * - APCCacher   — deletes only keys prefixed with APP_HANDLE (app-scoped)
     * - RedisCacher — deletes only keys prefixed with APP_HANDLE (app-scoped)
     * - MemcacheCacher — flushes the entire Memcache server (no prefix support in the protocol)
     *
     * @param  string $app  App directory name to clear; defaults to current app.
     * @return bool
     */
    public function clear(string $app = ''): bool
    {
        return (bool) $this->cacheDriver->clear($app);
    }

    /**
     * Return a cached value, or compute and cache it on a miss.
     *
     * This is the recommended pattern for single-value caching when
     * event-based invalidation is not needed:
     *
     *   $user = Cache::getInstance()->remember('user-' . $id, 3600, function () use ($id) {
     *       return UserDataStore::findById($id);
     *   });
     *
     * @param  string                 $key
     * @param  int|\DateInterval|null $ttl      Seconds, a DateInterval, or null for no expiry.
     * @param  callable               $callback Called with no arguments on cache miss.
     * @return mixed
     */
    public function remember(string $key, mixed $ttl, callable $callback): mixed
    {
        return $this->cacheDriver->remember($key, $ttl, $callback);
    }
}

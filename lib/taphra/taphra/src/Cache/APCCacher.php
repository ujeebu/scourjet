<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;

/*

Taphra (https://github.com/taphra/taphra)

*/
class APCCacher extends AbstractCacher {

  /** Seconds a key lock (see withKeyLock()) lives, so one left by a crashed process frees itself. */
  private const LOCK_TTL = 2;

  /** Seconds to wait for a key lock before giving up. */
  private const LOCK_WAIT = 0.5;

  /** APCu needs no settings: $config is ignored. */
  public function __construct(mixed $config = '') {

  }

  /** Store a serialised value for $ttl seconds (0 = no expiry); a failed store is logged and returns false. */
  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {
    $success = apcu_store($this->genKey($key), serialize($value), $ttl);
    if (!$success) {
      Logger::entry("call to apcu_store for key '$key' was unsuccessful", Logger::TYPE_ERROR, 'APCu');
      return false;
    }
    return true;
  }

  /**
   * Read and unserialise a value; $found tells a hit from a miss. Only the
   * classes in ALLOWED_CLASSES (DataStore rows and collections) are restored;
   * any other object comes back as __PHP_Incomplete_Class.
   */
  public function read(mixed $key, bool &$found): mixed {
    $raw = apcu_fetch($this->genKey($key), $found);
    return $found && is_string($raw) ? self::unserializeValue($raw) : false;
  }

  /**
   * Atomic add (see AddIfAbsentInterface): apcu_add() stores only when the
   * key is free. It runs under the key's lock (see withKeyLock()), so it
   * never interleaves with a deleteIfEquals() of the same key.
   *
   * @throws TaphraException When the key's lock cannot be taken.
   */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    return $this->withKeyLock($key, fn(): bool => apcu_add($this->genKey($key), serialize($value), $ttl) === true);
  }

  /**
   * Atomic compare-and-delete (see CompareAndDeleteInterface). APCu has no
   * compare-and-delete of its own, so the fetch, the comparison and the
   * delete run under the key's lock, which add() takes too: a claim cannot
   * expire and be taken by another add() in between.
   *
   * @throws TaphraException When the key's lock cannot be taken.
   */
  public function deleteIfEquals(string $key, mixed $value): bool {
    return $this->withKeyLock($key, function () use ($key, $value): bool {
      $k     = $this->genKey($key);
      $found = false;
      $raw   = apcu_fetch($k, $found);
      return $found && $raw === serialize($value) && apcu_delete($k) === true;
    });
  }

  /**
   * Run $operation while holding a short lock on $key: a lock key taken
   * with apcu_add(), which lives LOCK_TTL seconds at most.
   *
   * @throws TaphraException When the lock is still held after LOCK_WAIT seconds.
   */
  private function withKeyLock(string $key, callable $operation): bool {
    $lock     = $this->genKey('__lock__' . $key);
    $token    = bin2hex(random_bytes(8));
    $deadline = microtime(true) + self::LOCK_WAIT;
    while (apcu_add($lock, $token, self::LOCK_TTL) !== true) {
      if (microtime(true) > $deadline) {
        throw new TaphraException("Could not lock the APCu key '$key'");
      }
      usleep(1000);
    }
    try {
      return $operation();
    } finally {
      if (apcu_fetch($lock) === $token) {
        apcu_delete($lock);
      }
    }
  }

  /** Delete one key; false when it was not cached. */
  public function delete(mixed $key): bool {
    return apcu_delete($this->genKey($key));
  }

  /**
   * Delete this app's APCu entries, the keys genKey() writes: those starting
   * with "<app>." ($app, else APP_HANDLE), or without an APP_HANDLE the bare
   * md5 keys.
   */
  public function clear(mixed $app = ''): bool {
    $prefix  = $app ? $app . '.' : substr($this->genKey(''), 0, -32);
    $pattern = $prefix !== ''
      ? '/^' . preg_quote($prefix, '/') . '/'
      : '/^[0-9a-f]{32}$/';
    apcu_delete(new \APCUIterator($pattern));
    return true;
  }

  /** Cache key for $name: its md5, prefixed with "APP_HANDLE." when that is defined. */
  public function genKey(mixed $name): string
  {
    $prefix = defined('APP_HANDLE') ? APP_HANDLE . '.' : '';
    return $prefix . md5($name);
  }

  /**
   * Forward any other method call to the global PHP function of that name,
   * meant for the apcu_* functions ($cacher->apcu_cache_info()).
   *
   * @throws TaphraException When no such function exists.
   */
  public function __call(string $name, array|null $arguments = null): mixed {
    if (is_callable($name)) {
      return call_user_func_array($name, $arguments);
    } else {
      throw new TaphraException("No function '$name' is available in the PHP APCu extension");
    }
  }

}

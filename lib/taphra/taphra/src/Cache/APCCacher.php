<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;

/*

Taphra (https://github.com/taphra/taphra)

*/
class APCCacher extends AbstractCacher {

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

  /** Atomic add (see AddIfAbsentInterface): apcu_add() stores only when the key is free. */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    return apcu_add($this->genKey($key), serialize($value), $ttl) === true;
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

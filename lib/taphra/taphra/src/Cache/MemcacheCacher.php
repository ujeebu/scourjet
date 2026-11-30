<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;

/*

Taphra (https://github.com/taphra/taphra)

*/
class MemcacheCacher extends AbstractCacher {

  protected $host = null;
  protected $port = null;
  protected $memcache = null;

  /** Seconds a key lock (see withKeyLock()) lives, so one left by a crashed process frees itself. */
  private const LOCK_TTL = 2;

  /** Seconds to wait for a key lock before giving up. */
  private const LOCK_WAIT = 0.5;

  /**
   *
   * @param Array $config expects an array of servers with their ports..
   * example: servers=>
   *                    array("server1"=>
   *                                   array('host'=>'localhost','port'=>8991)
   *                          ,...
   *                          )
   */
  public function __construct(mixed $config = '') {
    //Connect to a random server
    $server = $config['servers'];
    $serverKeys = array_keys($server);
    $serverFarmCount = count($serverKeys);
    if ($serverFarmCount==1) {
      $ind = 0;
    } else {
      //Get a random server
      $ind = rand(0,$serverFarmCount-1);
    }
    $this->port = $server[$serverKeys[$ind]]['port'];
    $this->host = $server[$serverKeys[$ind]]['host'];

    $this->memcache =  new \Memcache();

    //Connect
    if (!$this->memcache->connect($this->host,$this->port)) {
      Logger::entry("can't connect to memcache server $this->host on port:$this->port",
                    Logger::TYPE_WARNING, 'Cache');
    }
  }

  /**
   * Cache key for $name: its md5, prefixed with "APP_HANDLE." when that is defined.
   */
  public function genKey(mixed $name): string
  {
    $prefix = defined('APP_HANDLE') ? APP_HANDLE . '.' : '';
    return $prefix . md5($name);
  }

  /**
   * Store a serialised value for $ttl seconds (0 = no expiry; Memcache reads
   * a TTL over 30 days as a Unix timestamp).
   *
   * @param mixed $key
   * @param mixed $value
   * @param mixed $ttl
   * @return boolean
   * @throws TaphraException When the server does not accept the value.
   */
  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {
    if ($this->memcache->set($this->genKey($key),serialize($value),0,$ttl)) return true;
    throw new TaphraException("Could not set value for '$key' in MemCache on host $this->host");
  }


  /**
   *
   * @internal note that with Memcache there's no way to differentiate between the case
   * where a cached value of false is found and when the value is not present
   * @param <type> $key
   * @param <type> $found
   * @return <type>
   */
  public function read(mixed $key, bool &$found): mixed {
    $val = $this->memcache->get($this->genKey($key));
    if ($val!==false)
      $found = true;
    else
      $found = false;
    return $found && is_string($val) ? self::unserializeValue($val) : false;
  }

  /**
   * Atomic add (see AddIfAbsentInterface): Memcache::add() stores only when
   * the key is free. It also answers false when the server cannot be
   * reached, so a false means "not claimed", never "claimed". It runs under
   * the key's lock (see withKeyLock()), so it never interleaves with a
   * deleteIfEquals() of the same key.
   *
   * @throws TaphraException When the key's lock cannot be taken (the server is down, or the lock is held).
   */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    return $this->withKeyLock($key, fn(): bool => $this->memcache->add($this->genKey($key), serialize($value), 0, $ttl) === true);
  }

  /**
   * Atomic compare-and-delete (see CompareAndDeleteInterface). ext-memcache
   * has no compare-and-delete, so the get, the comparison and the delete run
   * under the key's lock, which add() takes too: a claim cannot expire and
   * be taken by another add() in between.
   *
   * @throws TaphraException When the key's lock cannot be taken.
   */
  public function deleteIfEquals(string $key, mixed $value): bool {
    return $this->withKeyLock($key, function () use ($key, $value): bool {
      $k = $this->genKey($key);
      return $this->memcache->get($k) === serialize($value) && $this->memcache->delete($k) === true;
    });
  }

  /**
   * Run $operation while holding a short lock on $key: a lock key taken
   * with Memcache::add() (atomic on the server), which lives LOCK_TTL
   * seconds at most.
   *
   * @throws TaphraException When the lock cannot be taken within LOCK_WAIT seconds.
   */
  private function withKeyLock(string $key, callable $operation): bool {
    $lock     = $this->genKey('__lock__' . $key);
    $token    = bin2hex(random_bytes(8));
    $deadline = microtime(true) + self::LOCK_WAIT;
    while ($this->memcache->add($lock, $token, 0, self::LOCK_TTL) !== true) {
      if (microtime(true) > $deadline) {
        throw new TaphraException("Could not lock the Memcache key '$key' on host $this->host");
      }
      usleep(1000);
    }
    try {
      return $operation();
    } finally {
      if ($this->memcache->get($lock) === $token) {
        $this->memcache->delete($lock);
      }
    }
  }

  /**
   * Delete one key. A key that is not cached counts as deleted (PSR-16:
   * true); false only when the key is still there after the delete.
   *
   * @param mixed $key
   * @return boolean
   */
  public function delete(mixed $key): bool {
    $k = $this->genKey($key);
    if ($this->memcache->delete($k)) {
      return true;
    }
    // Memcache::delete() is false for a missing key too: tell the two apart.
    return $this->memcache->get($k) === false;
  }

  /**
   * Flush all entries for this app.
   *
   * @internal Memcache has no prefix-based delete — flush() wipes the entire
   * server regardless of the $app argument. In a multi-app Memcache setup,
   * use Redis or FileCacher for per-app scoping, or accept the broader flush.
   *
   * @param mixed $app  Unused; retained for interface compatibility.
   * @return bool
   */
  public function clear(mixed $app = ''): bool {
    return $this->memcache->flush();
  }

  /**
   * Forward any other method call to the underlying \Memcache object
   * (getStats(), increment() ...).
   *
   * @throws TaphraException When \Memcache has no such method.
   */
  public function __call(string $name, array $arguments): mixed {
    if (is_callable(array($this->memcache,$name))) {
      return call_user_func_array(array($this->memcache,$name),$arguments);
    }else {
      throw new TaphraException("No function '$name' is available in the PHP MemCache extension");
    }
  }

}

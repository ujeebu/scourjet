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
   * reached, so a false means "not claimed", never "claimed".
   */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    return $this->memcache->add($this->genKey($key), serialize($value), 0, $ttl) === true;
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

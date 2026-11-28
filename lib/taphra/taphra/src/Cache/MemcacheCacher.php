<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;

/*

Taphra (http://www.taphra.com)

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

    $this->memcache =  new Memcache();

    //Connect
    if (!$this->memcache->connect($this->host,$this->port)) {
      Logger::getInstance()->write("can't connect to memcache server $this->host on port:$this->port",
                                    Logger::TYPE_WARNING,'Logging'
                                  );
    }
  }

  /**
   *
   * @param mixed $key
   * @param mixed $value
   * @param mixed $ttl
   * @return boolean
   * @throws Exception
   */
  public function genKey(mixed $name): string
  {
    $prefix = defined('APP_HANDLE') ? APP_HANDLE . '.' : '';
    return $prefix . md5($name);
  }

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
    return unserialize($val, ['allowed_classes' => false]);
  }

  /**
   *
   * @param mixed $key
   * @return boolean
   * @throws Exception
   */
  public function delete(mixed $key): bool {
    if (!$this->memcache->delete($this->genKey($key))) {
      throw new \Exception("Could not delete value for '$key' in MemCache on host $this->host");
    }
    return true;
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

  public function __call(string $name, array $arguments): mixed {
    if (is_callable(array($this->memcache,$name))) {
      return call_user_func_array(array($this->memcache,$name),$arguments);
    }else {
      throw new TaphraException("No function '$name' is available in the PHP MemCache extension");
    }
  }

}

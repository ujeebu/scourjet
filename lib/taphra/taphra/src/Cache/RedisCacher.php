<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;
use Taphra\RedisConnection;

/*

Taphra (http://www.taphra.com)

*/
class RedisCacher extends AbstractCacher {

  protected $host = null;
  protected $port = null;
  protected $database = null;

  protected $redis = null;
	protected $password;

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
    $serverFarmCount = count($config);
    $serverKeys = array_keys($config['servers']);
    $server = $config['servers'];
    if ($serverFarmCount==1) {
      $ind = 0;
    } else {
      //get Random server
      $ind = rand(0,$serverFarmCount-1);
    }

    $this->host = $server[$serverKeys[$ind]]['host'];
    $this->port = isset($server[$serverKeys[$ind]]['port']) ? $server[$serverKeys[$ind]]['port'] : 6379;
    $this->database = isset($server[$serverKeys[$ind]]['database']) ? $server[$serverKeys[$ind]]['database'] : 99;
    $this->password = isset($server[$serverKeys[$ind]]['password']) ? $server[$serverKeys[$ind]]['password'] : '';


    $this->redis =  new RedisConnection($this->host,$this->port,$this->database, '', $this->password);

    //Connect
    if (!$this->redis->conn) {
      Logger::getInstance()->write("can't connect to Redis server $this->host on port:$this->port",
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
  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {
    $key = APP_HANDLE . "." . $key;
    $value =  serialize($value);

    $res = $this->redis->updateByKey($key,$value,$ttl);

    if (!$res) {
      throw new TaphraException("Could not set value for '$key' in Redis on host $this->host:{$this->port}");
    }

    return true;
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
    $key = APP_HANDLE . "." . $key;
    $found = $this->redis->exists($key);
    if ($found) {
      $val = $this->redis->findByKey($key);
      return unserialize($val, ['allowed_classes' => false]);
    }
    return false;
  }

  /**
   *
   * @param mixed $key
   * @return boolean
   * @throws Exception
   */
  public function delete(mixed $key): bool {
    $key = APP_HANDLE . "." . $key;
    if ($this->redis->exists($key)) {
      if (!$this->redis->del($key)) {
        throw new \Exception("Could not delete value for '$key' in Redis on host $this->host");
      }
    }
    return true;
  }

  /**
   *
   * @param mixed $name
   * @param mixed $arguments
   * @return mixed
   * @throws Exception
   */
  public function __call(string $name, array $arguments): mixed {
    if (is_callable(array($this->redis,$name))) {
      return call_user_func_array(array($this->redis,$name),$arguments);
    }else {
      throw new TaphraException("No function '$name' is available in the PHP Redis extension (PRedis)");
    }
  }

  /**
   *
   * @param mixed $app
   * @return boolean
   */
  public function clear(mixed $app = ''): bool {
    $keys = $this->redis->keys( ($app ? $app : APP_HANDLE) . ".*" );
    foreach ($keys as $k) {
      if (!$this->redis->del($k)) return false;
    }
    return true;
  }

}

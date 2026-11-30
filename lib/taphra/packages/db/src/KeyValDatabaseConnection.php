<?php
namespace Taphra;

use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)

*/

class KeyValDatabaseConnection extends DatabaseConnection {

  protected $instance = null;

  /**
   *
   * @param mixed $type
   * @param mixed $host
   * @param mixed $port
   * @param mixed $name
   * @param mixed $charset
   * @param mixed $username
   * @param mixed $password
   * @param mixed $driver
   * @param mixed $persistent
   * @param mixed $extraParams
   */
  public function __construct($type='',$host=false,$port=false,$name='',$charset='utf8',$username='',$password='',$driver="", $persistent=true,$extraParams=[]) {
    parent::__construct($type,$host,$port,$name,$charset,$username,$password,$driver, $persistent,$extraParams);
  }

  /**
   *
   * @param mixed $type
   * @param mixed $host
   * @param mixed $port
   * @param mixed $name
   * @param mixed $charset
   * @param mixed $username
   * @param mixed $password
   * @param mixed $driver
   * @param mixed $persistent
   * @param mixed $extraParams
   */
  public function connect($type,$host,$port,$name,$charset="utf8",$username="",$password="",$driver="", $persistent=true,$extraParams=[]) {

    //type could be an id or a str (E.g. redis)
    if (empty($driver)) {
  		$driver = is_int($type) ? $this->getDatabaseDriver($type) : $type;
  	}
    // Resolve e.g. "redis" → Taphra\RedisConnection without the framework inflector.
    $studly    = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', strtolower((string) $driver))));
    $className = __NAMESPACE__ . '\\' . $studly . 'Connection';
    if (!class_exists($className)) {
      throw new DbException("No key-value connection class for driver '{$driver}' ({$className})");
    }

    $this->instance = new $className($host, $port,$name,$charset,$username,$password,$persistent,$extraParams);
  }

  /**
   * Not available on key-value connections: always throws DbException. Use
   * findByKey() instead.
   *
   * @throws DbException
   */
  public function find($criteria, $object, $links = array(), $limit = 0, $offset = 0, $orderField = false, $order = false) {
    throw new DbException("find() method not yet implemented");
  }

  /**
   * Not available on key-value connections: always throws DbException.
   *
   * @throws DbException
   */
  public function findCount($criteria, $object, $links = array()) {
    throw new DbException("findCount() method not yet implemented");
  }

  /**
   * Not available on key-value connections: always throws DbException. Use
   * updateByKey() instead.
   *
   * @throws DbException
   */
  public function insert($data, $object, $addendum='',$links = array()) {
    throw new DbException("insert() method not yet implemented");
  }

  /**
   * Not available on key-value connections: always throws DbException. Use
   * updateByKey() instead.
   *
   * @throws DbException
   */
  public function update($criteria, $data, $object, $links = array()) {
    throw new DbException("update() method not yet implemented");
  }

  /**
   * Not available on key-value connections: always throws DbException. Use
   * deleteByKey() instead.
   *
   * @throws DbException
   */
  public function delete($criteria, $object) {
    throw new DbException("delete() method not yet implemented");
  }

   /** Switch the driver to another database (for Redis, a database index). */
   public function selectDB($database) {
    return $this->instance->selectDB($database);
  }

  /** Create a database through the driver (RedisConnection throws DbException). */
  public function createDB($database) {
    return $this->instance->createDB($database);
  }

  /** Drop a database through the driver (RedisConnection throws DbException). */
  public function dropDB($database) {
    return $this->instance->dropDB($database);
  }

  /** The driver's own client object (for Redis, the Predis\Client). */
  function getRawConnection() {
    return $this->instance->getRawConnection();
  }

  /** Take a named lock through the driver (see RedisConnection::getLock()). */
  public function getLock($lockName,$waitInSeconds=0) {
    return $this->instance->getLock($lockName,$waitInSeconds);
  }

  /** Release a lock taken with getLock(). */
  public function releaseLock($lockName) {
    return $this->instance->releaseLock($lockName);
  }

  /**
   * Store $data under $key through the driver (on Redis an array becomes a
   * hash); with a $ttl other than 0 the key expires after $ttl seconds.
   */
  public function updateByKey($key,$data,$ttl=0) {
    return $this->instance->updateByKey($key,$data,$ttl);
  }

  /** Delete $key through the driver. */
  public function deleteByKey($key) {
    return $this->instance->deleteByKey($key);
  }

  /** The value stored under $key, or null when there is none. */
  public function findByKey($key) {
    return $this->instance->findByKey($key);
  }

  /**
   *
   * @param mixed $name
   * @param mixed $arguments
   * @return mixed
   */
  public function __call($name, $arguments) {
    return $this->instance->__call($name, $arguments);
  }

}

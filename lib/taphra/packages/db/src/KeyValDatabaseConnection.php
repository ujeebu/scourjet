<?php
namespace Taphra;

use Taphra\Db\DbException;

/*

Taphra (http://www.taphra.com)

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
//    $this->connect($type, $host, $port, $name, $charset,$username, $password,$driver,$persistent,$extraParams);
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
    $className = getInstance()->getInflector()->studlyCaps($driver)."Connection";

    $this->instance = new $className($host, $port,$name,$charset,$username,$password,$persistent,$extraParams);
  }

  public function find($criteria, $object, $links = array(), $limit = 0, $offset = 0, $orderField = false, $order = false) {
    throw new DbException("find() method not yet implemented");
  }

  public function findCount($criteria, $object, $links = array()) {
    throw new DbException("findCount() method not yet implemented");
  }

  public function insert($data, $object, $addendum='',$links = array()) {
    throw new DbException("insert() method not yet implemented");
  }

  public function update($criteria, $data, $object, $links = array()) {
    throw new DbException("update() method not yet implemented");
  }

  public function delete($criteria, $object) {
    throw new DbException("delete() method not yet implemented");
  }

   public function selectDB($database) {
    return $this->instance->selectDB($database);
  }

  public function createDB($database) {
    return $this->instance->createDB($database);
  }

  public function dropDB($database) {
    return $this->instance->dropDB($database);
  }

  function getRawConnection() {
    return $this->instance->getRawConnection();
  }

  public function getLock($lockName,$waitInSeconds=0) {
    return $this->instance->getLock($lockName,$waitInSeconds);
  }

  public function releaseLock($lockName) {
    $this->instance->releaseLock($lockName);
  }

  public function updateByKey($key,$data,$ttl=0) {
    return $this->instance->updateByKey($key,$data,$ttl);
  }

  public function deleteByKey($key) {
    return $this->instance->deleteByKey($key);
  }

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

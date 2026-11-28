<?php
namespace Taphra;

use Taphra\Db\DbException;

/*

Taphra (http://www.taphra.com)
*/

class DocDatabaseConnection extends DatabaseConnection {

  protected $instance = null;
  protected $className = null;

  public function __construct($type,$host = false, $port = false, $name='', $charset='utf8', $username = '', $password = '', $driver = '', $persistent=true,$extraParams=[]) {
    parent::__construct($type, $host, $port, $name, $charset, $username, $password, $driver, $persistent,$extraParams);
  }

  public function connect($type,$host,$port,$name,$charset="utf8",$username='',$password='', $driver='', $persistent=true,$extraParams=[]) {
  	if (empty($driver)) {
  		$driver = is_int($type) ? $this->getDatabaseDriver($type) : $type;
  	}

    $this->className = ucfirst($driver) . "Connection";
    $this->instance = new $this->className($host, $port, $name, $charset, $username, $password, $persistent,$extraParams);
  }

  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {
    return $this->instance->find($conditions,$object,$links,$limit,$offset,$orderField,$order);
  }

  public function findCount($conditions,$object,$links=array()) {
    return $this->instance->findCount($conditions,$object,$links);
  }

  public function insert($data,$object,$addendum='',$links=array()) {
    return $this->instance->save($data,$object,$links);
  }

  public function update($data,$conditions,$object,$links=array()) {
    return $this->instance->update($data,$conditions,$object,$links);
  }

  public function delete($selector,$object) {
    return $this->instance->delete($selector,$object);
  }

   public function __call($name, $arguments) {
    if (is_callable(array($this->instance,$name))) {
      return call_user_func(array($this->instance, $name), $arguments);
    } else {
      throw new DbException("$name is not a valid method");
    }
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

  function getLock($lockName,$waitInSeconds=0) {
    return $this->instance->getLock($lockName,$waitInSeconds);
  }

  function releaseLock($lockName) {
    return $this->instance->releaseLock($lockName);
  }

}

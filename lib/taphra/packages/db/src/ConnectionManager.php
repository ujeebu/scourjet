<?php
namespace Taphra;

use Taphra\DbObject;
use Taphra\Db\DbException;

/*

Taphra (http://www.taphra.com)

*/
class ConnectionManager extends DbObject {

  protected $connection = false;

  public function __construct(DatabaseConnection $connection) {
    $this->connection = $connection;
  }

  function getConnection() {
    return $this->connection;
  }

  /**
   * Any ConnetionManager specific call will be passed
   * via __call
   *
   * @param mixed $name
   * @param mixed $arguments
   * @throws DbException
   */
  public function __call($name, $arguments) {
    if (is_callable(array($this->connection,$name))) {
      return call_user_func_array(array($this->connection,$name),$arguments);
    } else {
      throw new DbException("$name is not a valid method");
    }
  }

}

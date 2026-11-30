<?php
namespace Taphra;

use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)
*/

class DocDatabaseConnection extends DatabaseConnection {

  protected $instance = null;
  protected $className = null;

  /** @var mixed  Id of the document the last single insert() created (see lastInsertId()). */
  protected $lastInsertedId = null;

  /**
   * Connect right away when a host is given (see DatabaseConnection). $type is
   * a CONNTYPE_* id or a driver name such as "mongodb".
   */
  public function __construct($type,$host = false, $port = false, $name='', $charset='utf8', $username = '', $password = '', $driver = '', $persistent=true,$extraParams=[]) {
    parent::__construct($type, $host, $port, $name, $charset, $username, $password, $driver, $persistent,$extraParams);
  }

  /**
   * Create the driver connection, the class Taphra\<Driver>Connection named
   * after the driver (Taphra\MongodbConnection for "mongodb"), with these
   * settings. The other methods forward to it.
   *
   * @throws DbException  When there is no connection class for the driver.
   */
  public function connect($type,$host,$port,$name,$charset="utf8",$username='',$password='', $driver='', $persistent=true,$extraParams=[]) {
  	if (empty($driver)) {
  		$driver = is_int($type) ? $this->getDatabaseDriver($type) : $type;
  	}

    // A class name in a string is always global: name the Taphra namespace.
    $studly    = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', strtolower((string) $driver))));
    $className = __NAMESPACE__ . '\\' . $studly . 'Connection';
    if (!class_exists($className)) {
      throw new DbException("No document connection class for driver '{$driver}' ({$className})");
    }

    $this->className = $className;
    $this->instance = new $className($host, $port, $name, $charset, $username, $password, $persistent,$extraParams);
  }

  /**
   * Find the documents of collection $object through the driver (see
   * MongodbConnection::find()).
   */
  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {
    return $this->instance->find($conditions,$object,$links,$limit,$offset,$orderField,$order);
  }

  /** Number of documents in $object that match $conditions. */
  public function findCount($conditions,$object,$links=array()) {
    return $this->instance->findCount($conditions,$object,$links);
  }

  /**
   * Insert one document, or a list of documents, into $object through the
   * driver's insert(). $addendum and $links are not used. The id of a single
   * inserted document is kept for lastInsertId().
   */
  public function insert($data,$object,$addendum='',$links=array()) {
    $result = $this->instance->insert($data,$object);
    $this->lastInsertedId = is_object($result) && method_exists($result, 'getInsertedId')
      ? $result->getInsertedId()
      : null;
    return $result;
  }

  /**
   * Id of the document the last single insert() created, as a string when
   * it is an object such as a MongoDB ObjectId; null when there is none.
   * DataStore::insert() reads it for a primary key the data did not hold.
   */
  public function lastInsertId() {
    $id = $this->lastInsertedId;
    return is_object($id) && method_exists($id, '__toString') ? (string) $id : $id;
  }

  /**
   * Set the fields in $data on the documents of $object that match
   * $criteria. The arguments come in DatabaseConnection::update()'s order
   * (criteria first, as DataStore passes them); the driver takes data first.
   */
  public function update($criteria,$data,$object,$links=array()) {
    return $this->instance->update($data,$criteria,$object,$links);
  }

  /** Delete the documents of $object that match $selector. */
  public function delete($selector,$object) {
    return $this->instance->delete($selector,$object);
  }

   /**
    * Forward any other method call, with its arguments, to the driver
    * connection.
    *
    * @throws DbException  When the driver does not have the method.
    */
   public function __call($name, $arguments) {
    if (is_callable(array($this->instance,$name))) {
      return call_user_func_array(array($this->instance, $name), $arguments);
    } else {
      throw new DbException("$name is not a valid method");
    }
  }

  /** Switch the driver to another database. */
  public function selectDB($database) {
    return $this->instance->selectDB($database);
  }

  /** Create a database through the driver. */
  public function createDB($database) {
    return $this->instance->createDB($database);
  }

  /** Drop a database through the driver. */
  public function dropDB($database) {
    return $this->instance->dropDB($database);
  }

  /** The driver's own client object (for MongoDB, the MongoDB\Client). */
  function getRawConnection() {
    return $this->instance->getRawConnection();
  }

  /**
   * Take a named lock through the driver, when it has named locks.
   *
   * @throws DbException  When it has none (MongoDB has none).
   */
  function getLock($lockName,$waitInSeconds=0) {
    if ($this->instance === null || !method_exists($this->instance, 'getLock')) {
      throw $this->namedLocksUnsupported();
    }
    return $this->instance->getLock($lockName,$waitInSeconds);
  }

  /**
   * Release a lock taken with getLock().
   *
   * @throws DbException  When the driver has no named locks (MongoDB has none).
   */
  function releaseLock($lockName) {
    if ($this->instance === null || !method_exists($this->instance, 'releaseLock')) {
      throw $this->namedLocksUnsupported();
    }
    return $this->instance->releaseLock($lockName);
  }

  /** The error getLock() and releaseLock() throw on a driver without named locks. */
  private function namedLocksUnsupported(): DbException {
    $driver = is_int($this->type) ? $this->getDatabaseDriver($this->type) : (string) $this->type;
    return new DbException(
      "Named locks are not supported on '{$driver}' connections. "
      . "Use a SQL or Redis connection, or a file lock."
    );
  }

}

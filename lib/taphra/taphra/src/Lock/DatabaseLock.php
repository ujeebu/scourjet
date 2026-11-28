<?php
namespace Taphra\Lock;

use Taphra\TaphraException;
use Taphra\Config;
use Taphra\SqlDatabaseConnection;

/*

Taphra (http://www.taphra.com)

*/

class DatabaseLock extends AbstractLock {

  protected $dbConn;
  protected $fileLength = 0;

  public function __construct(string $lockName) {
    $dbConfig = Config::get("app.lock.config");
    if (!$dbConfig) {
      throw new TaphraException("database lock requested but app.lock.config is empty or non-existent");
    }

    $this->dbConn = SqlDatabaseConnection::load($dbConfig);

    parent::__construct($lockName);
  }

  /**
   *
   * @param mixed $lockName
   * @param mixed $block
   */
  public function getLock(): bool {
    $timeout = $dbConfig = Config::get("app.lock.timeout");
    return $this->dbConn->getLock($this->lockName,$timeout/1000);
  }

  /**
   *
   * @param mixed $lockName
   */
  public function releaseLock(): bool {
    return $this->dbConn->releaseLock($this->lockName);
  }

}

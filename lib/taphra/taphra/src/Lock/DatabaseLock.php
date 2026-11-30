<?php
namespace Taphra\Lock;

use Taphra\TaphraException;
use Taphra\Config;
use Taphra\Exceptions\ConfigurationException;
use Taphra\KeyValDatabaseConnection;
use Taphra\SqlDatabaseConnection;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * A named lock held by a database connection.
 *
 * app.yml:
 *
 *   lock:
 *     method:  database
 *     config:  main_db   # databases.yml entry: MySQL, MariaDB, PostgreSQL, SQLite or Redis
 *     timeout: 500       # milliseconds to wait for a held lock (default 0: do not wait)
 *     ttl:     3600      # SQLite only: seconds before a lock expires (default 3600)
 *
 * See SqlDatabaseConnection::getLock() for how each SQL driver holds the lock.
 * Any other connection type throws when the lock is created.
 */
class DatabaseLock extends AbstractLock {

  /** Default for app.lock.timeout, in milliseconds: do not wait for a held lock. */
  public const DEFAULT_TIMEOUT_MS = 0;

  /** Default for app.lock.ttl, in seconds: an SQLite lock expires after an hour. */
  public const DEFAULT_TTL_SECONDS = 3600;

  protected $dbConn;
  protected $fileLength = 0;

  /**
   * Open the connection named by app.lock.config for this lock.
   *
   * @throws TaphraException When app.lock.config is empty or missing.
   * @throws ConfigurationException When that connection is not MySQL, MariaDB, PostgreSQL, SQLite or Redis.
   */
  public function __construct(string $lockName) {
    $dbConfig = Config::get("app.lock.config");
    if (!$dbConfig) {
      throw new TaphraException("database lock requested but app.lock.config is empty or non-existent");
    }

    $this->dbConn = SqlDatabaseConnection::load($dbConfig);
    if (!$this->dbConn instanceof SqlDatabaseConnection && !$this->dbConn instanceof KeyValDatabaseConnection) {
      throw new ConfigurationException(
        "app.lock.config '$dbConfig' is a " . get_class($this->dbConn) . " connection; database locks need "
        . "MySQL, MariaDB, PostgreSQL, SQLite or Redis."
      );
    }

    parent::__construct($lockName);
  }

  /**
   * Take the lock, waiting up to app.lock.timeout milliseconds for it.
   *
   * @return bool true when the lock was taken.
   * @throws ConfigurationException When app.lock.timeout or app.lock.ttl is not a valid number.
   */
  public function getLock(): bool {
    return (bool) $this->dbConn->getLock($this->lockName, $this->timeoutMs() / 1000, $this->ttlSeconds());
  }

  /**
   * Release the lock.
   *
   * @return bool true when the lock was held and is now released.
   */
  public function releaseLock(): bool {
    return (bool) $this->dbConn->releaseLock($this->lockName);
  }

  /** app.lock.timeout in milliseconds; missing or empty means DEFAULT_TIMEOUT_MS. */
  protected function timeoutMs(): int|float {
    $timeout = Config::get("app.lock.timeout", self::DEFAULT_TIMEOUT_MS);
    if ($timeout === '' || $timeout === null) {
      return self::DEFAULT_TIMEOUT_MS;
    }
    if (!is_numeric($timeout) || $timeout < 0) {
      throw new ConfigurationException(
        "app.lock.timeout must be a number of milliseconds, 0 or more; got " . var_export($timeout, true) . "."
      );
    }
    return $timeout + 0;
  }

  /** app.lock.ttl in seconds; missing or empty means DEFAULT_TTL_SECONDS. */
  protected function ttlSeconds(): int {
    $ttl = Config::get("app.lock.ttl", self::DEFAULT_TTL_SECONDS);
    if ($ttl === '' || $ttl === null) {
      return self::DEFAULT_TTL_SECONDS;
    }
    if (!is_numeric($ttl) || (int) $ttl != $ttl || $ttl < 1) {
      throw new ConfigurationException(
        "app.lock.ttl must be a whole number of seconds, 1 or more; got " . var_export($ttl, true) . "."
      );
    }
    return (int) $ttl;
  }

}

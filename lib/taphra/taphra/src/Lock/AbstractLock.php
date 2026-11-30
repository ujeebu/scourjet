<?php
namespace Taphra\Lock;

use Taphra\TaphraObject;

/*

Taphra (https://github.com/taphra/taphra)

*/

abstract class AbstractLock extends TaphraObject {

  protected $lockName;

  /**
   * Create a handle for the named lock. Nothing is locked until getLock() is called.
   *
   * @param string $lockName  Name shared by every process that wants this lock.
   */
  public function __construct(string $lockName) {
    $this->lockName = $lockName;
  }

  /**
   * Try to take the lock.
   *
   * @return bool true when the lock was taken, false when another holder has it.
   */
  abstract public function getLock(): bool;
  /**
   * Release a lock taken with getLock().
   *
   * @return bool true when the lock was held and is now released.
   */
  abstract public function releaseLock(): bool;

}

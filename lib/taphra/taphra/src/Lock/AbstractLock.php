<?php
namespace Taphra\Lock;

use Taphra\TaphraObject;

/*

Taphra (http://www.taphra.com)

*/

abstract class AbstractLock extends TaphraObject {

  protected $lockName;

  public function __construct(string $lockName) {
    $this->lockName = $lockName;
  }

  abstract public function getLock(): bool;
  abstract public function releaseLock(): bool;

}

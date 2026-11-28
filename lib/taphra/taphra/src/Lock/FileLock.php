<?php
namespace Taphra\Lock;

use Taphra\TaphraException;

/*

Taphra (http://www.taphra.com)

*/

class FileLock extends AbstractLock {

  protected $fp;
  protected $fileLength = 0;

  /**
   *
   * @param mixed $lockName
   * @param mixed $block
   */
  public function getLock(): bool {
    $lockName = $this->lockName;
    $this->fp = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $lockName, "w+");
    $options = LOCK_EX | LOCK_NB;
    if (flock($this->fp, $options)) {

      if (!fwrite($this->fp, 1)) {
        throw new TaphraException("File Lock. Could not write to file");
      }

      if (!fflush($this->fp)) {
        throw new TaphraException("File Lock. Could not flush file");
      }

      return true;
    }

    return false;
  }

  /**
   *
   * @param mixed $lockName
   */
  public function releaseLock(): bool {
    $lockName = $this->lockName;
    if (flock($this->fp, LOCK_UN)) {
      unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $lockName);
      return true;
    }

    return false;
  }

}

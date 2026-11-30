<?php
namespace Taphra\Lock;

use Taphra\TaphraException;

/*

Taphra (https://github.com/taphra/taphra)

*/

class FileLock extends AbstractLock {

  protected $fp;
  protected $fileLength = 0;

  /**
   * Try to take the lock without waiting: an exclusive flock() on a file
   * named after the lock in the system temp folder.
   *
   * @return bool true when the lock was taken, false when another holder has it.
   * @throws TaphraException When the lock file cannot be written or flushed.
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
   * Release the lock taken with getLock() and remove its file.
   *
   * @return bool true when the lock was released; false when getLock() was not
   *              called on this handle (nothing is held) or the unlock failed.
   */
  public function releaseLock(): bool {
    $lockName = $this->lockName;
    if (!is_resource($this->fp)) {
      return false;
    }
    if (flock($this->fp, LOCK_UN)) {
      unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $lockName);
      return true;
    }

    return false;
  }

}

<?php
namespace Taphra\Cache;

use Taphra\TaphraException;

/*
MIT License (http://www.opensource.org/licenses/mit-license.php)

*/
/**
 * Caching in a file. Every value resides in a file
 */
class FileCacher extends AbstractCacher {

  protected $cacheInfoFile = "";

  /**
   * @return string A string representing the filename that contains the value of the key.
   * A key could have any character in it and a filename is allowed only a certain nb. of characters..
   *
   * @param <type> $key
   */
  protected function getFilenameForKey(mixed $key): string {
    return APP_FILECACHE_PATH . SEP. hash('sha256', "cache_" . $key);
  }

  public function __construct(mixed $config = '') {

  }

  protected function openFile(string $filename, bool $write = true): mixed {
  //    pr(debug_backtrace());
    $fp = @fopen($filename,$write ? "wb+" : "rb+");
    if ($fp) {
      return $fp;
    }
   return FALSE;
  }

  /**
   * @param <type> $key
   * @param <type> $value
   * @param integer $ttl in seconds
   */
  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {

    if ($value === null) {
      throw new \InvalidArgumentException('FileCacher::write() does not accept null values.');
    }

    CacheStats::recordWrite(static::class);
    $value =  serialize($value);

    $filename = $this->getFilenameForKey($key);
    //ttl is the first thing that appears in the file..it's allocated 4/8 bytes (long integer) depending on the system
    $fp = $this->openFile($filename,true);

    if (!$fp){
      throw new TaphraException("Could not open file $filename");
    }

    $this->lock($fp,true);

    if (!fprintf($fp, "%d\n", $ttl)) {
      throw new TaphraException("Could not write ttl information in $filename");
    }

    if (!fwrite($fp, $value)) {
      throw new TaphraException("Could not write cached value in $filename");
    }

    $this->unlock($fp);

    fclose($fp);

    return true;
  }

  /**
   * IMPORTANT: &$found doesn't take in the call..i.e. by ref is not working
   * anymore in PHP5.5
   *
   * @param string $key
   * @param boolean $found
   * @return boolean
   * @throws TaphraException
   */
  public function read(mixed $key, bool &$found): mixed {
    $filename = $this->getFilenameForKey($key);
    //ttl is the first thing that appears in the file..it's allocated 4/8 bytes (long integer) depending on the system
    $fp = $this->openFile($filename,false);

    if (!$fp) {
      $found = FALSE;
      CacheStats::recordRead(static::class, false);
      return FALSE;
    }

    $this->lock($fp,false);

    if (!fscanf($fp, "%d", $ttl)) {
      throw new TaphraException("Could not read ttl information in $filename");
    }


    if ($ttl>0) {
      //cache still valid? delete file if not
      $fileInfo = fstat($fp);
      if ($fileInfo['mtime']+$ttl<time()) {
        $this->unlock($fp);
        fclose($fp);
        unlink($filename);
        $found = FALSE;
        CacheStats::recordRead(static::class, false);
        return FALSE;
      }
    }

    //read
    $val = '';
    while($value=fread($fp,2048)) { $val.=$value;}

    $this->unlock($fp);
    fclose($fp);

    $found = true;
    CacheStats::recordRead(static::class, true);
    return unserialize($val, ['allowed_classes' => false]);
  }

  /**
   *
   * @param mixed $key
   * @return mixed
   */
  public function delete(mixed $key): bool {
    $filename = $this->getFilenameForKey($key);
    if (!file_exists($filename)) {
      return true; // PSR-16: deleting a non-existent key is not an error
    }
    return unlink($filename);
  }

  /**
   *
   * @param mixed $fhandle
   * @param mixed $write
   */
  private function lock(mixed $fhandle, mixed $write=true): void {
    flock($fhandle,$write ? LOCK_EX : LOCK_SH);
  }

  /**
   *
   * @param mixed $fhandle
   */
  private function unlock(mixed $fhandle): void {
    flock($fhandle,LOCK_UN);
  }

  /**
   *
   * @param string $app
   * @return boolean
   */
  public function clear(mixed $app = ''): bool {
    $appTmpPath = $app ? ROOT_PATH . "/$app/tmp/" : APP_TMP_PATH;
    $cacheDir   = rtrim($appTmpPath, '/') . '/Filecache/';
    $files = glob($cacheDir . '*');
    if ($files === false) {
      return true;
    }
    foreach ($files as $file) {
      if (is_file($file)) {
        unlink($file);
      }
    }
    return true;
  }

}

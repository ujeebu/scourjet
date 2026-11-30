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

  /** Files go to APP_FILECACHE_PATH; $config is ignored. */
  public function __construct(mixed $config = '') {

  }

  /**
   * Open a cache file: "wb+" (truncates it) to write, "rb+" to read.
   * Returns the handle, or false when it cannot be opened (no warning).
   */
  protected function openFile(string $filename, bool $write = true): mixed {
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
    // A fresh app may not have its cache folder yet (app/tmp is not committed).
    $dir = dirname($filename);
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    //ttl is the first thing that appears in the file..it's allocated 4/8 bytes (long integer) depending on the system
    // Open without truncating ("c"), then truncate under the lock: a reader
    // holding the shared lock never sees a half-written file.
    $fp = @fopen($filename, 'cb+');

    if (!$fp){
      throw new TaphraException("Could not open file $filename");
    }

    $this->lock($fp,true);
    ftruncate($fp, 0);
    rewind($fp);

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
   * Read a value; $found (by reference) is set to true on a hit and false on
   * a miss, so a cached false can be told apart from a missing key. An
   * expired entry is deleted and counts as a miss, and so does an empty file
   * (one add() or write() has created but not filled yet).
   *
   * @param string $key
   * @param boolean $found
   * @return mixed The value, or false on a miss.
   * @throws TaphraException When the file holds no TTL header.
   */
  public function read(mixed $key, bool &$found): mixed {
    $filename = $this->getFilenameForKey($key);
    //ttl is the first thing that appears in the file..it's allocated 4/8 bytes (long integer) depending on the system
    // A miss is normal: check first instead of letting fopen() warn.
    $fp = is_file($filename) ? $this->openFile($filename,false) : false;

    if (!$fp) {
      $found = FALSE;
      CacheStats::recordRead(static::class, false);
      return FALSE;
    }

    $this->lock($fp,false);

    if (!fscanf($fp, "%d", $ttl)) {
      $empty = (fstat($fp)['size'] ?? 0) === 0;
      $this->unlock($fp);
      fclose($fp);
      if ($empty) {
        $found = FALSE;
        CacheStats::recordRead(static::class, false);
        return FALSE;
      }
      throw new TaphraException("Could not read ttl information in $filename");
    }


    if ($ttl>0) {
      //cache still valid? delete file if not
      $fileInfo = fstat($fp);
      if ($fileInfo['mtime']+$ttl<time()) {
        // Unlink while the shared lock is held: an add() waiting for its
        // exclusive lock then sees the file is gone and starts over, instead
        // of claiming a file that is about to be deleted. Windows cannot
        // delete an open file, so there it is deleted after closing.
        $removed = @unlink($filename);
        $this->unlock($fp);
        fclose($fp);
        if (!$removed && PHP_OS_FAMILY === 'Windows') {
          @unlink($filename);
        }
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
    return self::unserializeValue($val);
  }

  /**
   * Atomic add (see AddIfAbsentInterface). The key's file is opened, or
   * created empty, and locked exclusively; the value is written only when
   * the file holds no live entry (it is new, or its entry has expired). A
   * parallel add() of the same key waits for the lock and then finds the
   * live entry. When the file was deleted or replaced while this call waited
   * (an expired entry removed by read(), a delete()), it starts over on the
   * new file.
   *
   * @throws TaphraException When the cache file cannot be opened or written.
   */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    if ($value === null) {
      throw new \InvalidArgumentException('FileCacher::add() does not accept null values.');
    }
    $filename = $this->getFilenameForKey($key);
    $dir = dirname($filename);
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    $data = sprintf("%d\n", $ttl) . serialize($value);

    for ($attempt = 0; $attempt < 20; $attempt++) {
      $fp = @fopen($filename, 'cb+');
      if (!$fp) {
        throw new TaphraException("Could not open file $filename");
      }
      $this->lock($fp, true);
      if (!$this->isFileAt($fp, $filename)) {
        $this->unlock($fp);
        fclose($fp);
        continue;
      }
      if ($this->livePayload($fp) !== null) {
        $this->unlock($fp);
        fclose($fp);
        return false;
      }
      ftruncate($fp, 0);
      rewind($fp);
      $written = fwrite($fp, $data);
      fflush($fp);
      $this->unlock($fp);
      fclose($fp);
      if ($written !== strlen($data)) {
        throw new TaphraException("Could not write cached value in $filename");
      }
      CacheStats::recordWrite(static::class);
      return true;
    }
    throw new TaphraException("Could not add to $filename: it was replaced on every attempt");
  }

  /** Whether the locked handle is still the file at $filename (not deleted or replaced while waiting). */
  private function isFileAt(mixed $fp, string $filename): bool {
    clearstatcache(true, $filename);
    $atPath = @stat($filename);
    $open   = fstat($fp);
    return $atPath !== false && $open !== false
      && $atPath['ino'] === $open['ino'] && $atPath['dev'] === $open['dev'];
  }

  /**
   * Atomic compare-and-delete (see CompareAndDeleteInterface): under the
   * same exclusive lock add() takes, the file is removed only while it holds
   * a live entry whose serialized value is that of $value. An add() waiting
   * for the lock then finds the file gone and starts over on a new one.
   *
   * @throws TaphraException When the file was replaced on every attempt.
   */
  public function deleteIfEquals(string $key, mixed $value): bool {
    $filename = $this->getFilenameForKey($key);
    $expected = serialize($value);

    for ($attempt = 0; $attempt < 20; $attempt++) {
      // A miss is normal: check first instead of letting fopen() warn.
      $fp = is_file($filename) ? @fopen($filename, 'rb+') : false;
      if (!$fp) {
        return false;
      }
      $this->lock($fp, true);
      if (!$this->isFileAt($fp, $filename)) {
        $this->unlock($fp);
        fclose($fp);
        continue;
      }
      $matches = $this->livePayload($fp) === $expected;
      if ($matches && !@unlink($filename)) {
        // Windows cannot delete an open file: empty it, which reads as a
        // miss and is free for add().
        ftruncate($fp, 0);
      }
      $this->unlock($fp);
      fclose($fp);
      return $matches;
    }
    throw new TaphraException("Could not delete $filename: it was replaced on every attempt");
  }

  /**
   * The serialized value in the locked file when it holds an entry that has
   * not expired (a TTL line, then the value, with the same expiry rule as
   * read()), else null. An empty file (just created) or one without a TTL
   * line holds none.
   */
  private function livePayload(mixed $fp): ?string {
    rewind($fp);
    $header = fgets($fp);
    if ($header === false || !preg_match('/^-?\d+\n$/', $header)) {
      return null;
    }
    $ttl = (int) $header;
    if ($ttl > 0) {
      $info = fstat($fp);
      if ($info === false || $info['mtime'] + $ttl < time()) {
        return null;
      }
    }
    return (string) stream_get_contents($fp);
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
  /**
   * Atomic: the counter file is read, updated and written under an exclusive
   * lock, so parallel requests each count once.
   */
  public function increment(string $key, int $window): array {
    $filename = $this->getFilenameForKey($key);
    $dir = dirname($filename);
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    $fp = @fopen($filename, 'cb+');
    if (!$fp) {
      throw new TaphraException("Could not open file $filename");
    }
    $this->lock($fp, true);
    $raw = (string) stream_get_contents($fp);
    $now = time();
    $counter = null;
    if (preg_match('/^-?\d+\n(.*)$/s', $raw, $m)) {
      $counter = self::liveCounter(@unserialize($m[1], ['allowed_classes' => false]), $now);
    }
    $counter ??= ['count' => 0, 'reset' => $now + max(1, $window)];
    $counter['count']++;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, sprintf("%d\n", max(1, $counter['reset'] - $now)) . serialize($counter));
    fflush($fp);
    $this->unlock($fp);
    fclose($fp);
    CacheStats::recordWrite(static::class);
    return $counter;
  }

  /** Block until the file is locked: exclusive to write, shared to read. */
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

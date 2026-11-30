<?php
namespace Taphra\Logger;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * File-based logger implementation.
 *
 * Writes JSON-encoded log entries (one per line) to
 * `app/tmp/Log/<logName>.log`. The log file is opened once and kept open
 * for the lifetime of the request.
 *
 * For PSR-3 compatible logging use Psr3FileLogger instead.
 *
 * @see Taphra\Logger\Psr3FileLogger
 */
class FileLogger extends AbstractLogger {

  /** @var array<string, static> Singleton instances keyed by log name */
  private static $instance = [];
  /** @var resource|null Open file pointer */
  protected $fp = null;

  /**
   * @param string $logName Log file name (without extension).
   */
  private function __construct(string $logName) {
    $dir = (defined('APP_TMP_PATH') ? APP_TMP_PATH : APP_PATH . SEP . "tmp") . SEP . "Log";
    // A fresh app may not have its log folder yet (app/tmp is not committed).
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    $fp = @fopen($dir . SEP . $logName . ".log", "a+");
    // write() returns false when the log cannot be opened, instead of a
    // warning breaking the page.
    $this->fp = $fp === false ? null : $fp;
  }

  /**
   * Return the singleton FileLogger for the given log name.
   *
   * @param  string $logName Log file name (default: 'app').
   * @return static
   */
  static public function &getInstance(string $logName = 'app'): self {
    if (empty(self::$instance[$logName])) {
      self::$instance[$logName] = new FileLogger($logName);
    }
    return self::$instance[$logName];
  }

  /**
   * Append a log line to the file.
   *
   * @param  string $message JSON-encoded log line from AbstractLogger::prepare().
   * @return bool            True on success, false if the file handle is closed.
   */
  public function write(string $message): bool {
    if (!is_resource($this->fp)) {
      return false;
    }
    fwrite($this->fp, "$message\n");
    return fflush($this->fp);
  }

  /**
   * Close the file handle on destruction.
   */
  public function __destruct() {
    if (is_resource($this->fp)) {
      fclose($this->fp);
    }
  }

}

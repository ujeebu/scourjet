<?php
namespace Taphra\Logger;

use Taphra\TaphraObject;
use Taphra\Request;
use Taphra\RequestId;

/*

Taphra (http://www.taphra.com)

*/

/**
 * Abstract base class for Taphra loggers.
 *
 * Concrete implementations (FileLogger, etc.) extend this class and
 * implement write() to define where log entries are stored.
 *
 * The preferred logger for new code is Psr3FileLogger (implements PSR-3).
 * This class is retained for backwards compatibility with existing logger
 * subclasses that depend on prepare() / prepareLine().
 *
 * @see Taphra\Logger\Psr3FileLogger
 * @see Taphra\Logger\FileLogger
 */
abstract class AbstractLogger extends TaphraObject {

  /** @var string Current log category */
  protected $category = '';
  /** @var string Current log type */
  protected $type     = '';

  /** @return static */
  static public function &getInstance() {}

  /**
   * Serialize a log entry to a JSON string.
   *
   * @param  mixed  $message  Log message (string, array, or object).
   * @param  string $type     Log level / type (e.g. Logger::TYPE_ERROR).
   * @param  string $category Application-defined category label.
   * @return string           JSON-encoded log line.
   */
  final public function prepare($message, string $type, string $category): string {
    return json_encode($this->prepareLine($message, $type, $category));
  }

  /**
   * Build the structured log entry array.
   *
   * Enriches the message with timestamp, URL, PID, client IP and OS.
   *
   * @param  mixed  $message
   * @param  string $type
   * @param  string $category
   * @return array
   */
  /**
   * Normalise a log message to a JSON-serializable value.
   *
   * - Stringable objects  → coerced to string
   * - Arrays / plain objects → passed through (json_encode handles serialization)
   * - Strings             → unchanged
   *
   * @param  mixed $message
   * @return mixed
   */
  protected function normalizeMessage($message)
  {
    if (is_object($message) && method_exists($message, '__toString')) {
      return (string) $message;
    }
    return $message;
  }

  protected function prepareLine($message, string $type, string $category): array {
    $this->type     = $type;
    $this->category = $category;

    $message = $this->normalizeMessage($message);

    $pid = getmypid();
    $tid = function_exists("zend_thread_id") ? zend_thread_id() : "";

    $url = 'localhost';
    $uri = null;
    if (empty($_SERVER['argc'])) {
      $url = 'http' . (isset($_SERVER['HTTPS']) ? 's' : '') . '://' . "{$_SERVER['HTTP_HOST']}{$_SERVER['REQUEST_URI']}";
      $uri = $_SERVER['REQUEST_URI'];
    }

    $ip = Request::clientIP();
    $os = Request::clientOS();

    return [
      "ts"  => date("Y-m-d H:i:s"),
      "rid" => RequestId::get(),
      "msg" => $message,
      "type"=> $type,
      "uri" => $uri,
      "url" => $url,
      "cat" => $category,
      "pid" => $pid,
      "tid" => $tid,
      "ip"  => $ip,
      "os"  => $os,
    ];
  }

  /**
   * Write a prepared log message to the underlying storage.
   *
   * Override in subclasses to implement the actual write logic.
   * Return true on success, false on failure.
   *
   * @param  string $message JSON-encoded log line from prepare().
   * @return bool
   */
  public function write(string $message): bool { return true; }

  /**
   * Parse a single raw log line back into a structured array.
   *
   * @param  string $line Raw log line.
   * @return array|null
   */
  public function parseLine(string $line): ?array {
    $decoded = json_decode($line, true);
    return is_array($decoded) ? $decoded : null;
  }

  /**
   * Read and iterate through all log entries.
   *
   * Override in subclasses to read from the log source and call
   * parseLine() on each entry.
   *
   * @return array  Array of parsed log entry arrays.
   */
  public function parse(): array {
    return [];
  }

}

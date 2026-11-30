<?php
namespace Taphra\Logger;

use Taphra\TaphraObject;
use Taphra\Request;
use Taphra\RequestId;

/*

Taphra (https://github.com/taphra/taphra)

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

  /** @var array<string, array<string, AbstractLogger>> Default instances: class => log name => logger. */
  private static $defaultInstances = [];

  /**
   * Return the logger for a log name (first argument, default 'app').
   *
   * This default keeps one instance per subclass and log name, built with
   * a constructor that takes no required arguments. Subclasses that need
   * constructor arguments override it (FileLogger, SyslogLogger do).
   *
   * @return AbstractLogger  An instance of the class getInstance() was called on.
   * @throws \LogicException When the subclass cannot be built without arguments.
   */
  static public function &getInstance() {
    $logName = func_num_args() > 0 ? (string) func_get_arg(0) : 'app';
    $class   = static::class;
    if (!isset(self::$defaultInstances[$class][$logName])) {
      $ref  = new \ReflectionClass($class);
      $ctor = $ref->getConstructor();
      if ($ref->isAbstract() || ($ctor !== null && (!$ctor->isPublic() || $ctor->getNumberOfRequiredParameters() > 0))) {
        throw new \LogicException($class . ' must override getInstance(): it cannot be built without arguments.');
      }
      self::$defaultInstances[$class][$logName] = new $class();
    }
    return self::$defaultInstances[$class][$logName];
  }

  /**
   * Serialize a log entry to a JSON string, never an empty one: bytes that
   * are not valid UTF-8 become U+FFFD and a value JSON cannot hold (INF,
   * NAN, a resource) becomes null or 0.
   *
   * @param  mixed  $message  Log message (string, array, or object).
   * @param  string $type     Log level / type (e.g. Logger::TYPE_ERROR).
   * @param  string $category Application-defined category label.
   * @return string           JSON-encoded log line.
   */
  final public function prepare($message, string $type, string $category): string {
    $json = json_encode($this->prepareLine($message, $type, $category), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $json !== false ? $json : '{"msg":"(this log line could not be encoded as JSON)"}';
  }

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

  /**
   * Build the structured log entry array.
   *
   * Enriches the message with timestamp, request ID, URL, PID, client IP and
   * OS, and remembers the type and category on the logger. From the CLI the
   * url is "localhost" and uri is null; without a Host header the url uses
   * SERVER_NAME.
   *
   * @param  mixed  $message
   * @param  string $type
   * @param  string $category
   * @return array<string, mixed>
   */
  protected function prepareLine($message, string $type, string $category): array {
    $this->type     = $type;
    $this->category = $category;

    $message = $this->normalizeMessage($message);

    $pid = getmypid();
    $tid = function_exists("zend_thread_id") ? zend_thread_id() : "";

    $url = 'localhost';
    $uri = null;
    if (empty($_SERVER['argc'])) {
      // A request without a Host header (HTTP/1.0) falls back to the server name.
      $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
      $uri  = $_SERVER['REQUEST_URI'] ?? null;
      $url  = 'http' . (isset($_SERVER['HTTPS']) ? 's' : '') . '://' . $host . ($uri ?? '');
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

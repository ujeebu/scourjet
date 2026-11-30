<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Base class for all singleton-capable Taphra objects.
 *
 * Provides:
 *  - A per-class singleton registry via `getInstance()` (uses late static binding,
 *    so each subclass gets its own instance).
 *  - Convenience logging methods (`log`, `dbg`, `notice`, `warning`, `err`) that
 *    delegate to the framework's `Logger` singleton.
 *
 * ## Singleton usage
 *
 *   // Returns (or creates) the singleton instance of the calling class.
 *   $obj = MyService::getInstance();
 *
 *   // Singletons are stored in a shared registry on TaphraObject, keyed by
 *   // class name, so each concrete class has exactly one instance.
 */
class TaphraObject
{
    /**
     * Per-class singleton registry.
     * Keyed by fully-qualified class name; stored on TaphraObject so the
     * registry is shared regardless of which subclass is being resolved.
     *
     * @var array<string, static>|null
     */
    static private $instance = null;

    /**
     * Return (or lazily create) the singleton instance for the calling class.
     *
     * Uses `get_called_class()` so that `FooService::getInstance()` always
     * returns a `FooService` instance, not a `TaphraObject` instance.
     *
     * @return static
     */
    public static function getInstance()
    {
        $class = get_called_class();
        if (!self::$instance) {
            self::$instance = [];
        }
        if (!isset(self::$instance[$class])) {
            self::$instance[$class] = new static();
        }
        return self::$instance[$class];
    }

    /**
     * Write a message to the framework log.
     *
     * @param  mixed  $msg       Message to log (strings and arrays are both accepted).
     * @param  string $type      `Logger::TYPE_*` constant (default TYPE_MESSAGE).
     * @param  string $category  Optional category label added to the log entry.
     * @return bool              True on successful write.
     */
    public function log(mixed $msg, string $type = Logger::TYPE_MESSAGE, string $category = ''): bool
    {
        // Below app.logging.level (notice outside development): not written.
        if (!Logger::shouldLog($type)) {
            return true;
        }
        $logger = Logger::getInstance();
        $msg    = $logger->prepare($msg, $type, $category);
        return $logger->write($msg);
    }

    /**
     * Write a debug message to the log.
     *
     * @param  mixed $message
     * @return bool
     */
    public function dbg(mixed $message): bool
    {
        return $this->log($message, Logger::TYPE_DEBUG);
    }

    /**
     * Log an error message and trigger a PHP user error.
     *
     * @param  string $errdesc  Human-readable error description.
     * @param  int    $errtype  PHP error constant (default E_USER_ERROR).
     * @return bool
     */
    public function err(string $errdesc, int $errtype = E_USER_ERROR): bool
    {
        $this->log("$errdesc,$errtype", Logger::TYPE_ERROR);
        return trigger_error($errdesc, $errtype);
    }

    /**
     * Write a notice-level message to the log.
     *
     * @param  mixed $message
     * @return bool
     */
    public function notice(mixed $message): bool
    {
        return $this->log($message, Logger::TYPE_NOTICE);
    }

    /**
     * Write a warning-level message to the log.
     *
     * @param  mixed $message
     * @return bool
     */
    public function warning(mixed $message): bool
    {
        return $this->log($message, Logger::TYPE_WARNING);
    }
}

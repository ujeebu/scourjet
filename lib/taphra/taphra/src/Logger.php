<?php
namespace Taphra;

use Taphra\Logger\FileLogger;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Logger factory and type-constant registry.
 *
 * Resolves the active logger driver from `app.logging.method` in app.yml
 * and returns a singleton instance per log name.
 *
 * ## Built-in drivers
 *
 * | `app.logging.method` | Class                         | Destination          |
 * |---|---|---|
 * | `file` (default)     | `Logger\FileLogger`           | `app/tmp/Log/*.log`  |
 * | `syslog`             | `Logger\SyslogLogger`         | syslog / journald    |
 * | `null`               | `Logger\Psr3NullLogger`       | /dev/null (testing)  |
 *
 * ## Custom driver
 *
 * Extend `Logger\AbstractLogger`, name the class `<Type>Logger`, and either:
 *   - Place it in `Taphra\Logger\` namespace (resolved automatically), or
 *   - Place it in the global namespace as `<Type>Logger`.
 *
 * Then set `app.logging.method: mytype` in app.yml.
 *
 * ## Usage
 *
 *   // Via TaphraObject helper (available everywhere):
 *   $this->log('Order placed', Logger::TYPE_MESSAGE, 'orders');
 *   $this->warning('Low stock');
 *
 *   // Direct singleton access:
 *   Logger::getInstance()->write(Logger::getInstance()->prepare('msg', Logger::TYPE_ERROR, ''));
 *
 *   // Named log file (file driver only):
 *   Logger::getInstance('audit')->write(...);
 */
class Logger
{
    const TYPE_ERROR   = 'ERROR';
    const TYPE_WARNING = 'WARNING';
    const TYPE_NOTICE  = 'NOTICE';
    const TYPE_MESSAGE = 'MESSAGE';
    const TYPE_DEBUG   = 'DEBUG';

    /** @var array<string, \Taphra\Logger\AbstractLogger>  Instances keyed by log name. */
    protected static $instance = [];

    /** Lowest level written, from least to most severe. */
    private const LEVELS = [
        self::TYPE_DEBUG   => 0,
        self::TYPE_MESSAGE => 1,
        self::TYPE_NOTICE  => 2,
        self::TYPE_WARNING => 3,
        self::TYPE_ERROR   => 4,
    ];

    /**
     * Whether a line of this type is written, given app.logging.level (debug,
     * message, notice, warning or error). Without a level, development writes
     * everything and the other modes start at notice, so a production request
     * does not write its "action start / finish" lines. PHP error numbers
     * (what the error handler passes) count by their severity.
     */
    public static function shouldLog(string|int $type): bool
    {
        $min = strtoupper((string) Config::get('app.logging.level', ''));
        if ($min === '') {
            $min = Framework::mode('') === Framework::DEVELOPMENT ? self::TYPE_DEBUG : self::TYPE_NOTICE;
        }
        $minRank = self::LEVELS[$min] ?? self::LEVELS[self::TYPE_NOTICE];
        return self::rank($type) >= $minRank;
    }

    /**
     * Severity of a line type on the LEVELS scale. A PHP error number maps to
     * error, warning or notice by its bits (0 counts as error); an unknown
     * type name counts as warning.
     */
    private static function rank(string|int $type): int
    {
        if (is_int($type) || ctype_digit((string) $type)) {
            $errno = (int) $type;
            return match (true) {
                $errno === 0 || ($errno & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0 => self::LEVELS[self::TYPE_ERROR],
                ($errno & (E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING)) !== 0 => self::LEVELS[self::TYPE_WARNING],
                default => self::LEVELS[self::TYPE_NOTICE],
            };
        }
        return self::LEVELS[strtoupper((string) $type)] ?? self::LEVELS[self::TYPE_WARNING];
    }

    /**
     * app.logging.method, with an explicit null (method: null in YAML), "none",
     * "off" or false all meaning the null logger.
     */
    private static function configuredMethod(): string
    {
        $logging = Config::get('app.logging', []);
        if (is_array($logging) && array_key_exists('method', $logging)) {
            $method = $logging['method'];
            if ($method === null || $method === false || in_array(strtolower((string) $method), ['null', 'none', 'off'], true)) {
                return 'null';
            }
            return (string) $method;
        }
        return (string) Config::get('app.logging.method', 'file');
    }

    /**
     * Return the logger singleton for the given log name.
     *
     * Resolution order:
     *   1. `Taphra\Logger\{Type}Logger`  (built-in or package logger)
     *   2. `{Type}Logger`                  (app-defined global-namespace logger)
     *   3. `Taphra\Logger\FileLogger`     (hard fallback)
     *
     * @param  string $logName  Log name / file base name (default 'app').
     * @return \Taphra\Logger\AbstractLogger
     */
    public static function &getInstance(string $logName = 'app')
    {
        if (empty(self::$instance[$logName])) {
            $type = self::configuredMethod();
            if ($type === 'null') {
                self::$instance[$logName] = \Taphra\Logger\NullLogger::getInstance($logName);
                return self::$instance[$logName];
            }
            $baseName = \Taphra\Framework::getInstance()->getInflector()->classify($type) . 'Logger';
            $fqn      = 'Taphra\\Logger\\' . $baseName;
            $ns       = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
            $appFqn   = $ns ? $ns . '\\Logger\\' . $baseName : '';

            if (class_exists($fqn)) {
                self::$instance[$logName] = $fqn::getInstance($logName);
            } elseif ($appFqn && class_exists($appFqn)) {
                self::$instance[$logName] = $appFqn::getInstance($logName);
            } elseif (class_exists($baseName)) {
                self::$instance[$logName] = $baseName::getInstance($logName);
            } else {
                self::$instance[$logName] = FileLogger::getInstance($logName);
            }
        }

        return self::$instance[$logName];
    }

    /**
     * Write one entry with its level and category to the named log.
     *
     *   Logger::entry('Cache server unreachable', Logger::TYPE_WARNING, 'Cache');
     *
     * @param  string $message   Log message.
     * @param  string $type      One of the TYPE_* constants.
     * @param  string $category  Free-form category label.
     * @param  string $logName   Log name (default 'app').
     * @return bool              The driver's write() result.
     */
    public static function entry(string $message, string $type = self::TYPE_MESSAGE, string $category = '', string $logName = 'app'): bool
    {
        $logger = self::getInstance($logName);
        return $logger->write($logger->prepare($message, $type, $category));
    }
}

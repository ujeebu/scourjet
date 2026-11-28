<?php
namespace Taphra;

use Taphra\Logger\FileLogger;

/*

Taphra (http://www.taphra.com)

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
            $type     = (string) Config::get('app.logging.method', 'file');
            $baseName = getInstance()->getInflector()->classify($type) . 'Logger';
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
}

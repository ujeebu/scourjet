<?php
namespace Taphra\Logger;

use Psr\Log\AbstractLogger;
use Taphra\Logger as WaLogger;

/**
 * PSR-3 logger over the framework's own logging: it writes through the
 * driver app.logging.method selects (file by default, syslog, null, custom)
 * and drops lines below app.logging.level, like $this->log() does. With the
 * file driver the format is the same JSON lines in the same log file.
 *
 * PSR-3 level mapping:
 *   emergency, alert, critical, error → TYPE_ERROR
 *   warning                           → TYPE_WARNING
 *   notice                            → TYPE_NOTICE
 *   info, debug                       → TYPE_MESSAGE / TYPE_DEBUG
 */
class Psr3FileLogger extends AbstractLogger
{
    /** @var string */
    private $logName;

    /** $logName picks the log (with the file driver, app/tmp/Log/<name>.log). */
    public function __construct(string $logName = 'app')
    {
        $this->logName = $logName;
    }

    /**
     * Write a PSR-3 log line under the "psr3" category, unless its level is
     * below app.logging.level. {placeholders} in $message are filled from
     * $context.
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $type = $this->mapLevel((string) $level);
        // Same rules as the framework's own logging: app.logging.level (or the
        // mode's default) and app.logging.method (file, syslog, null, custom).
        if (!WaLogger::shouldLog($type)) {
            return;
        }
        $message = $this->interpolate((string) $message, $context);

        $logger = WaLogger::getInstance($this->logName);
        $logger->write($logger->prepare($message, $type, 'psr3'));
    }

    /**
     * PSR-3 placeholder interpolation: replace {key} tokens with context
     * values. Strings, numbers, booleans (true / false), null ("null") and
     * Stringable objects are substituted; an array or another object leaves
     * its placeholder as it is.
     */
    private function interpolate(string $message, array $context): string
    {
        if (empty($context) || strpos($message, '{') === false) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $val) {
            if (is_string($val) || is_int($val) || is_float($val) || (is_object($val) && method_exists($val, '__toString'))) {
                $replace['{' . $key . '}'] = (string) $val;
            } elseif (is_bool($val)) {
                $replace['{' . $key . '}'] = $val ? 'true' : 'false';
            } elseif ($val === null) {
                $replace['{' . $key . '}'] = 'null';
            }
        }
        return strtr($message, $replace);
    }

    /**
     * Map a PSR-3 level string to a Taphra Logger TYPE_* constant.
     */
    private function mapLevel(string $level): string
    {
        switch ($level) {
            case 'emergency':
            case 'alert':
            case 'critical':
            case 'error':
                return WaLogger::TYPE_ERROR;
            case 'warning':
                return WaLogger::TYPE_WARNING;
            case 'notice':
                return WaLogger::TYPE_NOTICE;
            case 'debug':
                return WaLogger::TYPE_DEBUG;
            default: // info
                return WaLogger::TYPE_MESSAGE;
        }
    }
}

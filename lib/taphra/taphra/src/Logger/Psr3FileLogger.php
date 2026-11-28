<?php
namespace Taphra\Logger;

use Psr\Log\AbstractLogger;
use Taphra\Logger\FileLogger;
use Taphra\Logger as WaLogger;

/**
 * PSR-3 logger that delegates to the existing Taphra FileLogger.
 * Log format is unchanged — same JSON structure written to the same log file.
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

    public function __construct(string $logName = 'app')
    {
        $this->logName = $logName;
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $message = $this->interpolate((string) $message, $context);
        $type    = $this->mapLevel((string) $level);

        $fileLogger = FileLogger::getInstance($this->logName);
        $prepared   = $fileLogger->prepare($message, $type, 'psr3');
        $fileLogger->write($prepared);
    }

    /**
     * PSR-3 placeholder interpolation: replace {key} tokens with context values.
     */
    private function interpolate(string $message, array $context): string
    {
        if (empty($context) || strpos($message, '{') === false) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $val) {
            if (is_string($val) || (is_object($val) && method_exists($val, '__toString'))) {
                $replace['{' . $key . '}'] = (string) $val;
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

<?php
namespace Taphra\Logger;

use Psr\Log\AbstractLogger;
use Taphra\Logger\AbstractLogger as WaAbstractLogger;
use Taphra\Logger as WaLogger;

/**
 * Adapts any existing Taphra AbstractLogger into a PSR-3 LoggerInterface.
 *
 * Usage:
 *   $bridge = new Psr3LoggerBridge(FileLogger::getInstance('app'));
 *   $bridge->error('Something went wrong: {msg}', ['msg' => $e->getMessage()]);
 */
class Psr3LoggerBridge extends AbstractLogger
{
    /** @var WaAbstractLogger */
    private $inner;

    /** Wrap the Taphra logger that receives every PSR-3 call. */
    public function __construct(WaAbstractLogger $logger)
    {
        $this->inner = $logger;
    }

    /**
     * Interpolate {placeholders}, map the PSR-3 level to a Taphra type and
     * write the line to the wrapped logger under the "psr3" category. Every
     * level is written: there is no app.logging.level check here.
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $message  = $this->interpolate((string) $message, $context);
        $type     = $this->mapLevel((string) $level);
        $prepared = $this->inner->prepare($message, $type, 'psr3');
        $this->inner->write($prepared);
    }

    /**
     * PSR-3 placeholder interpolation: replace {key} tokens with context
     * values. Strings, numbers, booleans (true / false), null ("null") and
     * Stringable objects are substituted; an array or another object leaves
     * its placeholder as it is.
     *
     * @param array<string, mixed> $context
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

    /** Map a PSR-3 level to a Logger::TYPE_* constant; info and unknown levels become TYPE_MESSAGE. */
    private function mapLevel(string $level): string
    {
        switch ($level) {
            case 'emergency': case 'alert': case 'critical': case 'error':
                return WaLogger::TYPE_ERROR;
            case 'warning':
                return WaLogger::TYPE_WARNING;
            case 'notice':
                return WaLogger::TYPE_NOTICE;
            case 'debug':
                return WaLogger::TYPE_DEBUG;
            default:
                return WaLogger::TYPE_MESSAGE;
        }
    }
}

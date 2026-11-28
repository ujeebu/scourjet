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

    public function __construct(WaAbstractLogger $logger)
    {
        $this->inner = $logger;
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $message  = $this->interpolate((string) $message, $context);
        $type     = $this->mapLevel((string) $level);
        $prepared = $this->inner->prepare($message, $type, 'psr3');
        $this->inner->write($prepared);
    }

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

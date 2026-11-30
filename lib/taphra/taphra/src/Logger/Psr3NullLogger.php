<?php
namespace Taphra\Logger;

use Psr\Log\AbstractLogger;

/**
 * A PSR-3 logger that silently discards all log messages.
 * Useful in tests or when logging is explicitly disabled.
 */
class Psr3NullLogger extends AbstractLogger
{
    /** Discard the message. */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        // intentionally empty
    }
}

<?php
namespace Taphra\Logger;

/**
 * Discards every log line: `logging: method: none` (or `method: null`) in app.yml.
 */
final class NullLogger extends AbstractLogger
{
    /** @var array<string, self> */
    private static $instances = [];

    /** Private: use getInstance(). */
    private function __construct() {}

    /** One instance per log name; every one discards its lines. */
    public static function &getInstance(string $logName = 'app'): self
    {
        if (!isset(self::$instances[$logName])) {
            self::$instances[$logName] = new self();
        }
        return self::$instances[$logName];
    }

    /** Drop the line; always reports success. */
    public function write(string $message): bool
    {
        return true;
    }
}

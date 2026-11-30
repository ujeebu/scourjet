<?php
namespace Taphra;

/**
 * Per-request wall-clock timer.
 *
 * Tracks request and action timing. The '__request__' entry is started in
 * indexcommon.php and stopped in ErrorHandling::handleShutdown() on process exit.
 *
 *   \Taphra\TaphraTimer::start('my-operation');
 *   // … work …
 *   \Taphra\TaphraTimer::stop('my-operation');
 *   $ms = \Taphra\TaphraTimer::get('my-operation') * 1000;
 */
class TaphraTimer
{
    public static array $start = [];
    public static array $stop  = [];
    public static array $time  = [];

    /** Start (or restart) the timer $id at the current time. */
    public static function start(string $id): void
    {
        self::$start[$id] = microtime(true);
    }

    /** Stop the timer $id and store its elapsed seconds; 0 when it was never started. */
    public static function stop(string $id): void
    {
        self::$stop[$id] = microtime(true);
        self::$time[$id] = isset(self::$start[$id])
            ? (self::$stop[$id] - self::$start[$id])
            : 0;
    }

    /** Elapsed seconds of the stopped timer $id; 0.0 when it has not been stopped. */
    public static function get(string $id): float
    {
        return self::$time[$id] ?? 0.0;
    }
}

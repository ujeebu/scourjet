<?php
namespace App\Lib;

/**
 * A request's own wall-clock deadline (review N2): PHP's time limit counts CPU time, so a request
 * blocked on a lock or a socket never reaches it. The API sets one for each request (ApiGate, under
 * nginx's read timeout), and what may block for long asks it: a search's lock is waited for only
 * until a second before it (SearchLoop::locked), then the request answers that the search is busy.
 * Outside a request (workers, scripts, the UI) there is none and nothing changes. Measured on the
 * monotonic clock: a deadline is a duration, never a time of day.
 */
final class RequestDeadline
{
    private static ?float $until = null;

    /** @template T @param \Closure(): T $fn @return T */
    public static function within(float $seconds, \Closure $fn): mixed
    {
        $previous = self::$until;
        self::$until = min($previous ?? INF, self::monotonic() + max(0.0, $seconds));
        try {
            return $fn();
        } finally {
            self::$until = $previous;
        }
    }

    /** Seconds left before the deadline, or null when none is set. */
    public static function remaining(): ?float
    {
        return self::$until === null ? null : max(0.0, self::$until - self::monotonic());
    }

    private static function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}

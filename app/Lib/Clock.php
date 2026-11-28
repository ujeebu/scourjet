<?php
namespace App\Lib;

/**
 * The time the engine reads: the wall clock, unless an offline replay runs it at a recording's.
 *
 * Every read of the time in app/Lib and app/Console goes through here: Clock::now() for time(),
 * Clock::micro() for microtime(true), Clock::dateTime() for a DateTimeImmutable of now, and
 * Clock::now() as the timestamp of every gmdate, date, strtotime and idate that would read the
 * time itself (gmdate('Y-m-d', Clock::now()), strtotime($s, Clock::now())). test/ClockUseTest
 * fails on any other read.
 *
 * Live, it is the wall clock: Clock::now() is time(), and nothing ever moves it. A replay of a
 * recorded run (test/Eval/Replay/RunReplay, a golden case) starts it at the run's own time
 * (runFrom), so what the engine resolves against now is what the run resolved, whatever day the
 * replay runs on: a page's "posted 5 days ago", a request's "this year" or "upcoming", a date
 * without its year, the page cache's freshness, and every time the replay writes and compares.
 * It then advances at the wall clock's pace: durations, deadlines and waits are measured as they
 * were (they never read the day). Before, a replay read today's date, and a recording whose page
 * said "5 days ago" replayed another date, and missed its judge's answer, once a midnight passed.
 */
final class Clock
{
    /** Seconds this clock is ahead of the wall clock (behind when negative): 0 unless a replay set it. */
    private static int $offset = 0;

    /** Unix seconds, as time(). */
    public static function now(): int
    {
        return time() + self::$offset;
    }

    /** Unix seconds with their fraction, as microtime(true). */
    public static function micro(): float
    {
        return microtime(true) + self::$offset;
    }

    /** Now as a date and time in UTC, to the microsecond, as new \DateTimeImmutable('now', new \DateTimeZone('UTC')). */
    public static function dateTime(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . sprintf('%.6F', self::micro())))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Run the clock from $at (unix seconds) on, at the wall clock's pace: now() answers $at at
     * once, then advances as time() does. null: the wall clock again. A replay only: a live run
     * never calls it.
     */
    public static function runFrom(?int $at): void
    {
        self::$offset = $at === null ? 0 : $at - time();
    }

    /** True while the clock runs from another time than the wall clock's (runFrom). */
    public static function moved(): bool
    {
        return self::$offset !== 0;
    }
}

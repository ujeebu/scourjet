<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Clock;

/**
 * The date a search runs on, that word constraints are resolved against ("last 30 days", an
 * "open" tender, an "upcoming" event: RequestRanges::constraints). A pass records it in its start
 * state; a replay or a golden case fixes it to that date, so the same recording gives the same rows.
 */
final class RunDate
{
    private static ?string $fixed = null;

    /** The run date, Y-m-d (today's, unless fixed). */
    public static function today(): string
    {
        return self::$fixed ?? gmdate('Y-m-d', Clock::now());
    }

    /** Fix the run date (a replay, a golden case); null goes back to today's. */
    public static function fix(?string $date): void
    {
        self::$fixed = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /**
     * $f's answer with the run date $date (Y-m-d; null: today's), as a pass that ran on it resolved its words: a stored
     * row read later is judged as the pass end that last judged it was (RelevanceCuts::rechecked). A run date already
     * fixed (a replay, a golden case) stays: it is that pass's own. The date before is back after, however $f ends.
     *
     * @template T
     * @param callable(): T $f
     * @return T
     */
    public static function on(?string $date, callable $f): mixed
    {
        $before = self::$fixed;
        if ($before === null) { self::fix($date); }
        try {
            return $f();
        } finally {
            self::$fixed = $before;
        }
    }
}

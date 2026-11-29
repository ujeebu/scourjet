<?php
namespace App\Lib\Harvester\Domain;

/**
 * A run's time limit (operator 2026-11-24: "constrain search to a set time. default: 20 min (max 24hrs)"; 2026-11-28: "a free form
 * field accepting a time between 1min and 72h", parse()). A run is what the
 * person starts with Proceed or Find more: one search session (SearchState), one or more passes; its limit counts the time
 * its passes ran (SearchState::$activeSeconds), so waiting for a decision never uses it. When the run reaches it, it ends
 * with max_time ("Reached the time limit") and Find more starts the next run.
 *
 * One source of truth. The search keeps the limit on its budget (`max_seconds`, set by the plan card, Setup, the API or a
 * script); each session takes it when it starts (SearchLoop::savedLimits, into SearchState::$limits['max_seconds'], which
 * the decision after each pass checks); each pass's deadline is derived from the session: the time it has left, never more
 * than its limit (passSeconds), so a pass never outlives its run. There is no separate pass deadline any more.
 *
 * Old records: every search used to be saved with the old default, 30 minutes, written on its budget when it was made, so a
 * budget holding exactly that and no mark (SET_KEY) set nothing and gets the default; any other value was set by a person
 * or an admin and is kept, at most 72 hours. Every value set from now on carries the mark (onBudget).
 */
final class TimeLimit
{
    public const DEFAULT_SECONDS = 1200;
    public const MIN_SECONDS = 60;
    public const MAX_SECONDS = 259200;
    /** The default every search was saved with before 2026-11-24: on a budget with no mark it sets nothing. */
    public const OLD_DEFAULT_SECONDS = 1800;
    /** The budget's mark that its max_seconds was set (by a person, the API or a script), not written as a default. */
    public const SET_KEY = 'max_seconds_set';
    /** The plan card's quick choices: 10 min, 20 min, 1 h, 4 h, 24 h. */
    public const PRESETS = [600, 1200, 3600, 14400, 86400];

    public static function clamp(int $seconds): int
    {
        return max(self::MIN_SECONDS, min(self::MAX_SECONDS, $seconds));
    }

    /** Whether the budget sets the run's time limit (see the class: an unmarked old default sets nothing). @param array<string, mixed> $budget */
    public static function isSet(array $budget): bool
    {
        $v = $budget['max_seconds'] ?? null;
        if (!is_numeric($v) || (int) $v <= 0) { return false; }
        return !empty($budget[self::SET_KEY]) || (int) $v !== self::OLD_DEFAULT_SECONDS;
    }

    /** The run's time limit the budget sets, the default when it sets none. @param array<string, mixed> $budget */
    public static function ofBudget(array $budget): int
    {
        return self::isSet($budget) ? self::clamp((int) $budget['max_seconds']) : self::DEFAULT_SECONDS;
    }

    /** $budget with the run's time limit set to $seconds (clamped), marked as set. @param array<string, mixed> $budget @return array<string, mixed> */
    public static function onBudget(array $budget, int $seconds): array
    {
        return array_replace($budget, ['max_seconds' => self::clamp($seconds), self::SET_KEY => true]);
    }

    /** The time the run $s has left: its limit less the time its passes ran, never below 0. */
    public static function left(SearchState $s): int
    {
        return max(0, self::clamp((int) ($s->limits['max_seconds'] ?? self::DEFAULT_SECONDS)) - $s->activeSeconds);
    }

    /**
     * A pass's deadline, in seconds from its start: the time its run has left (at least one second: a pass started with none
     * ends at once and the decision after it ends the run with max_time). A fill-only pass of a finished search (a column
     * filled for the rows found) is its own piece of work after the run: it gets the run's limit. A pass of no search
     * session (a run started outside one): its budget's limit.
     */
    public static function passSeconds(Dataset $d, bool $fillOnly): int
    {
        if (!isset($d->search['id'], $d->search['status'])) { return self::ofBudget($d->budget); }
        $s = SearchState::fromArray($d->search);
        $limit = self::clamp((int) ($s->limits['max_seconds'] ?? self::DEFAULT_SECONDS));
        return $fillOnly ? $limit : max(1, min($limit, self::left($s)));
    }

    /** A limit in a compact human form: "20 min", "1 h", "1 h 30 min", "24 h" (whole minutes, rounded up). */
    public static function said(int $seconds): string
    {
        $min = max(1, (int) ceil($seconds / 60));
        [$h, $m] = [intdiv($min, 60), $min % 60];
        if ($h === 0) { return $m . ' min'; }
        return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '');
    }

    /** The units a typed time may name, as seconds: minutes, hours, days. */
    private const UNITS = ['m' => 60, 'mn' => 60, 'min' => 60, 'mins' => 60, 'minute' => 60, 'minutes' => 60,
        'h' => 3600, 'hr' => 3600, 'hrs' => 3600, 'hour' => 3600, 'hours' => 3600, 'd' => 86400, 'day' => 86400, 'days' => 86400];

    /**
     * A time typed in free form ("Stop after"), as seconds: a number alone is minutes ("45"); a number and its unit ("45 min",
     * "2h", "3 days"), a decimal ("1.5 h", "1,5 h"), hours then minutes ("1h30", "1 h 30 min", "1:30"). Null for anything else.
     * The bounds are the caller's: what() says them.
     */
    public static function parse(mixed $text): ?int
    {
        if (!is_scalar($text)) { return null; }
        $t = mb_strtolower(trim((string) $text));
        if ($t === '' || mb_strlen($t) > 24) { return null; }
        if (preg_match('/^(\d{1,3}):([0-5]\d)$/', $t, $m)) { return (int) $m[1] * 3600 + (int) $m[2] * 60; }
        if (preg_match('/^\d{1,6}$/', $t)) { return (int) $t * 60; }
        $num = '(\d{1,6}(?:[.,]\d{1,2})?)';
        $unit = '(' . implode('|', array_map('preg_quote', array_keys(self::UNITS))) . ')';
        // Hours and minutes: "1h30", "1h 30", "1 h 30 min", "1h30m".
        if (preg_match('/^(\d{1,3})\s*(?:h|hr|hrs|hour|hours)\s*(\d{1,2})\s*(?:m|mn|min|mins|minute|minutes)?$/', $t, $m)) {
            return (int) $m[2] < 60 ? (int) $m[1] * 3600 + (int) $m[2] * 60 : null;
        }
        if (!preg_match('/^' . $num . '\s*' . $unit . '$/', $t, $m)) { return null; }
        return (int) round((float) str_replace(',', '.', $m[1]) * self::UNITS[$m[2]]);
    }

    /** The rule a refused time is told, the bounds in words. */
    public static function what(): string
    {
        return 'Give a time from 1 minute to ' . intdiv(self::MAX_SECONDS, 3600) . ' hours, like 45 min or 6 h.';
    }

    /** A whole number and its unit (min or h) from a form, as seconds; null when it is not a whole number of at least 1 in one of them. */
    public static function fromForm(mixed $value, mixed $unit): ?int
    {
        if (!is_scalar($value) || !is_scalar($unit) || !preg_match('/^\d{1,6}$/', trim((string) $value))) { return null; }
        $n = (int) trim((string) $value);
        $per = ['min' => 60, 'h' => 3600][(string) $unit] ?? null;
        return $n >= 1 && $per !== null ? $n * $per : null;
    }

    /** What a form shows for a limit: whole hours in hours, else whole minutes (rounded up). @return array{0: int, 1: 'min'|'h'} */
    public static function formValue(int $seconds): array
    {
        return $seconds >= 3600 && $seconds % 3600 === 0 ? [intdiv($seconds, 3600), 'h'] : [max(1, (int) ceil($seconds / 60)), 'min'];
    }
}

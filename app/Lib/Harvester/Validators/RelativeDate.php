<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Language\Vocabulary;

/**
 * A date a page writes relative to when it was read ("4 days ago", "Posted yesterday", "30+ days ago", "il y a 2
 * semaines", "hace 3 meses"): the days it can mean, counted back from the time the value was read. A count of minutes,
 * hours or days is that long before; a count of weeks, months or years is known only to its unit, half a unit either
 * side ("2 months ago": 45 to 75 days before); "30+ days ago" or "more than 30 days ago" is 30 days or more, with no
 * earliest day. RequestRanges compares those days with a date bound as it does a whole date: inside, or outside, only
 * when every one of them is; else the value is unknown, as is one with no read time. The stored value stays as read.
 * The words are data (app/Config/relative_dates.json).
 */
final class RelativeDate
{
    /** Seconds in each unit (a month of 30 days, a year of 365). */
    private const SECONDS = ['minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800, 'month' => 2592000, 'year' => 31536000];

    /** The units a count of is known only to the unit: half a unit either side. */
    private const COARSE = ['week', 'month', 'year'];

    /**
     * The age a value writes, in seconds: [least, most], most null when it has none ("30+ days ago"). Null when the value
     * is no relative date.
     *
     * @return ?array{0: int, 1: ?int}
     */
    public static function age(string $value): ?array
    {
        $v = self::fold($value);
        if ($v === '' || mb_strlen($v) > 60) { return null; }
        [$count, $day] = self::patterns();
        if (preg_match($day, $v, $m) === 1) {
            $at = ($m['yesterday'] ?? '') !== '' ? self::SECONDS['day'] : 0;
            return [$at, $at];
        }
        if (preg_match($count, $v, $m) !== 1 || (($m['before'] ?? '') === '' && ($m['after'] ?? '') === '')) { return null; }
        $unit = null;
        foreach (array_keys(self::SECONDS) as $u) {
            if (($m[$u] ?? '') !== '') { $unit = $u; break; }
        }
        if ($unit === null) { return null; }
        $n = ctype_digit($m['n']) ? (int) $m['n'] : 1;
        $size = self::SECONDS[$unit];
        $coarse = in_array($unit, self::COARSE, true);
        $least = $coarse ? max(0, (int) (($n - 0.5) * $size)) : $n * $size;
        $open = ($m['more'] ?? '') !== '' || ($m['plus'] ?? '') !== '';
        return [$least, $open ? null : ($coarse ? (int) (($n + 0.5) * $size) : $n * $size)];
    }

    /**
     * The days a value can mean, read at $readAt (unix seconds): [first, last] (Y-m-d, UTC), first null when it has no
     * earliest day. Null when the value is no relative date or there is no read time.
     *
     * @return ?array{0: ?string, 1: string}
     */
    public static function days(string $value, ?int $readAt): ?array
    {
        if ($readAt === null) { return null; }
        $age = self::age($value);
        if ($age === null) { return null; }
        return [$age[1] === null ? null : gmdate('Y-m-d', $readAt - $age[1]), gmdate('Y-m-d', $readAt - $age[0])];
    }

    /**
     * Whether a relative date read at $readAt falls inside a column's date bounds (after, before: ISO days): true when
     * every day it can mean is inside, false when every one is outside, null when the bounds do not decide it, the value
     * is no relative date or there is no read time.
     *
     * @param array<string,mixed> $rules the column's rules that come from the request (RequestRanges::of)
     */
    public static function within(string $value, ?int $readAt, array $rules): ?bool
    {
        $days = self::days($value, $readAt);
        if ($days === null) { return null; }
        [$first, $last] = $days;
        $inside = true;
        if (is_scalar($rules['after'] ?? null)) {
            if ($last < (string) $rules['after']) { return false; }
            if ($first === null || $first < (string) $rules['after']) { $inside = false; }
        }
        if (is_scalar($rules['before'] ?? null)) {
            if ($first !== null && $first > (string) $rules['before']) { return false; }
            if ($last > (string) $rules['before']) { $inside = false; }
        }
        return $inside ? true : null;
    }

    /**
     * Whether a relative date read at $readAt falls in the years a period names ("posted in 2026"): true when every day
     * it can mean is in one of them, false when none is, null when they do not decide it, the value is no relative date
     * or there is no read time.
     *
     * @param list<int> $years
     */
    public static function inYears(string $value, ?int $readAt, array $years): ?bool
    {
        $days = self::days($value, $readAt);
        if ($days === null || $years === []) { return null; }
        $from = $days[0] === null ? null : (int) substr($days[0], 0, 4);
        $to = (int) substr($days[1], 0, 4);
        $named = array_unique(array_filter($years, static fn(int $y): bool => ($from === null || $y >= $from) && $y <= $to));
        if ($named === []) { return false; }
        return $from !== null && count($named) === $to - $from + 1 ? true : null;
    }

    /**
     * When each value of a stored row was read (unix seconds): the `at` of the field source that gave that value (the
     * latest, when several did), else of the field's latest source, else the row's updatedAt. A field with none of them
     * is left out (its relative date stays unknown).
     *
     * @return array<string, int>
     */
    public static function readTimes(DatasetRow $row): array
    {
        $updated = self::time($row->updatedAt);
        $out = [];
        foreach ($row->fields as $field => $value) {
            $at = self::readAt((array) ($row->fieldSources[$field] ?? []), $value) ?? $updated;
            if ($at !== null) { $out[(string) $field] = $at; }
        }
        return $out;
    }

    /**
     * Each value of a row in hand, read now: a pass reads its rows' relative dates as the pass end will, its field
     * sources stamped with the time it stores them.
     *
     * @param array<string,mixed> $fields @return array<string, int>
     */
    public static function readNow(array $fields): array
    {
        return array_fill_keys(array_map('strval', array_keys($fields)), Clock::now());
    }

    /**
     * When a field's value was read: the latest `at` of the sources that gave that value, else the latest of any.
     *
     * @param list<mixed> $sources the field's sources ({value, at, ...})
     */
    public static function readAt(array $sources, mixed $value): ?int
    {
        $want = is_scalar($value) ? self::same((string) $value) : null;
        $match = null;
        $latest = null;
        foreach ($sources as $s) {
            if (!is_array($s) || ($t = self::time($s['at'] ?? null)) === null) { continue; }
            $latest = max($latest ?? $t, $t);
            if ($want !== null && is_scalar($s['value'] ?? null) && self::same((string) $s['value']) === $want) { $match = max($match ?? $t, $t); }
        }
        return $match ?? $latest;
    }

    /** A stored time (ISO 8601) as unix seconds; null for none. */
    private static function time(mixed $at): ?int
    {
        if (!is_string($at) || preg_match('/^\d{4}-\d{2}-\d{2}/', trim($at)) !== 1) { return null; }
        $t = strtotime(trim($at), Clock::now());
        return $t === false ? null : $t;
    }

    /** A value as compared with its sources' values: trimmed, lower case, spaces collapsed. */
    private static function same(string $v): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($v)));
    }

    /** Lower case, accents off, every run of other marks than a letter, a digit or "+" one space. */
    private static function fold(string $s): string
    {
        $s = mb_strtolower(\App\Lib\Harvester\Language\LocaleNumbers::ascii($s));
        if (class_exists(\Normalizer::class) && is_string($d = \Normalizer::normalize($s, \Normalizer::FORM_D))) {
            $s = (string) preg_replace('/\p{Mn}+/u', '', $d);
        }
        return trim((string) preg_replace('/[^\p{L}\p{N}+]+/u', ' ', $s));
    }

    /** @var array{0: string, 1: string}|null the count pattern and the day pattern */
    private static ?array $patterns = null;

    /** @return array{0: string, 1: string} */
    private static function patterns(): array
    {
        if (self::$patterns !== null) { return self::$patterns; }
        $alt = static function (string $category): string {
            $words = array_values(array_unique(array_filter(array_map(static fn(string $w): string => self::fold($w), Vocabulary::words('relative_dates', $category)), 'strlen')));
            usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            return $words === [] ? '(?!)' : implode('|', array_map(static fn(string $w): string => str_replace(' ', '\s+', preg_quote($w, '/')), $words));
        };
        $units = implode('|', array_map(static fn(string $u): string => '(?<' . $u . '>' . $alt($u) . ')', array_keys(self::SECONDS)));
        $lead = '(?:(?:' . $alt('lead') . ')\s+)?';
        return self::$patterns = [
            '/^' . $lead . '(?:(?<before>' . $alt('ago_before') . ')\s+)?(?:(?<more>' . $alt('more') . ')\s+)?(?<n>\d{1,4}|' . $alt('one') . ')\s*(?<plus>\+)?\s*'
                . '(?:' . $units . ')(?:\s+(?<after>' . $alt('ago_after') . '))?$/u',
            '/^' . $lead . '(?:(?<today>' . $alt('today') . ')|(?<yesterday>' . $alt('yesterday') . '))$/u',
        ];
    }
}

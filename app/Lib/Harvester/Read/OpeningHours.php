<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * Opening hours as a value (app/Config/opening_hours.json). A Google Maps place gives its status at the moment it was read
 * ("Open · Closes 9 PM", "Closed · Opens 6 PM", "Open 24 hours"): that is no opening hours, and an hours column must never
 * hold it. On production (2026-11-24, the operator's "Climbing gyms in London", eb7532132a5ecb84) 46 of 50 rows' "Opening
 * hours" held it, from the Maps records' opening_hours.
 *
 * - ofMapsPlace(): a Maps record's weekly hours when it gives them (a day-by-day list or table, or a text that is no status),
 *   formatted "Monday: 9 AM-10 PM; Tuesday: ..."; null otherwise: the column stays empty.
 * - isStatusLine(): a value whose state, before its separator ("·"), is one of the states maps write, in their languages.
 * - hoursColumn(): a column named for opening hours (column_words).
 */
final class OpeningHours
{
    /** @var ?array{states: array<string, true>, separators: list<string>, words: array<string, true>} */
    private static ?array $data = null;

    /** The weekly hours a Maps place record gives, formatted; null when it gives none (its status line alone, or nothing). @param array<string, mixed> $record */
    public static function ofMapsPlace(array $record): ?string
    {
        foreach (['operating_hours', 'opening_hours', 'hours', 'open_hours', 'working_hours'] as $key) {
            $v = $record[$key] ?? null;
            if (is_array($v)) {
                $weekly = self::weekly($v);
                if ($weekly !== null) { return $weekly; }
                continue;
            }
            if (is_string($v) && trim($v) !== '' && !self::isStatusLine($v)) { return trim($v); }
        }
        return null;
    }

    /** A status line maps give at read time ("Open · Closes 9 PM", "Geschlossen · Öffnet um 10:00"), not opening hours. */
    public static function isStatusLine(string $value): bool
    {
        $d = self::data();
        $v = trim($value);
        if ($v === '') { return false; }
        foreach ($d['separators'] as $sep) {
            $at = mb_strpos($v, $sep);
            if ($at !== false) { $v = mb_substr($v, 0, $at); }
        }
        return isset($d['states'][implode(' ', IdentityTokens::sequence($v))]);
    }

    /** Whether a column is one of opening hours: a word of its name is one of column_words ("Opening hours", "horaires"). */
    public static function hoursColumn(string $name): bool
    {
        $words = IdentityTokens::sequence(str_replace('_', ' ', $name));
        return array_intersect_key(array_flip($words), self::data()['words']) !== [];
    }

    /**
     * Day-by-day hours: {monday: "9 AM-10 PM", ...}, [{day: "Monday", hours: "..."}, ...] or ["Monday: ...", ...], as one text;
     * null when it holds none.
     * @param array<mixed> $v
     */
    private static function weekly(array $v): ?string
    {
        $parts = [];
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                $day = $x['day'] ?? $x['name'] ?? (is_string($k) ? $k : null);
                $hours = $x['hours'] ?? $x['time'] ?? $x['value'] ?? null;
                if (is_array($hours)) { $hours = implode(', ', array_filter(array_map(static fn($h): string => is_scalar($h) ? trim((string) $h) : '', $hours), 'strlen')); }
                if (is_scalar($day) && is_scalar($hours) && trim((string) $hours) !== '') { $parts[] = ucfirst(trim((string) $day)) . ': ' . trim((string) $hours); }
                continue;
            }
            if (!is_scalar($x) || trim((string) $x) === '') { continue; }
            $parts[] = is_string($k) ? ucfirst(trim($k)) . ': ' . trim((string) $x) : trim((string) $x);
        }
        $parts = array_values(array_filter($parts, static fn(string $p): bool => !self::isStatusLine($p)));
        return $parts === [] ? null : implode('; ', $parts);
    }

    /** @return array{states: array<string, true>, separators: list<string>, words: array<string, true>} */
    private static function data(): array
    {
        if (self::$data === null) {
            $raw = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/opening_hours.json'), true);
            $states = [];
            foreach ((array) ($raw['states'] ?? []) as $s) { $states[implode(' ', IdentityTokens::sequence((string) $s))] = true; }
            $words = [];
            foreach ((array) ($raw['column_words'] ?? []) as $w) { foreach (IdentityTokens::sequence((string) $w) as $t) { $words[$t] = true; } }
            self::$data = ['states' => $states, 'separators' => array_values(array_map('strval', (array) ($raw['separators'] ?? []))), 'words' => $words];
        }
        return self::$data;
    }
}

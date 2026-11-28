<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

/**
 * A search provider's record a row's values were read from instead of a page (a Maps place, a Google Jobs posting, a search
 * result with its snippet), as the text those values are checked against: its content fields, one a line ("address:
 * Refshalevej 173C, 1432 København"), never its ids, coordinates, images or rank, which no value is read from. Kept with the
 * row's source (record_text), so a value read from it stays checkable after the search is gone.
 */
final class ProviderRecord
{
    public const MAPS = 'maps';
    public const JOBS = 'jobs';
    public const SERP = 'serp';

    /** Most characters kept of a record (a job posting's description is long; its first part says what values are read from). */
    public const MAX_CHARS = 6000;

    /** A record's fields that hold no value a row reads: ids, coordinates, images, its rank, its kind's marker. */
    private const SKIP = ['thumbnail', 'image', 'images', 'place_id', 'feature_id', 'cid', 'data_id', 'job_id', 'position', 'latitude', 'longitude',
        'gps_coordinates', 'maps', 'jobs', 'place_url', 'type_id', 'reviews_link', 'photos_link', 'serpapi_link'];

    /** The record's text: each content field as "name: value" (a list's values each), capped at MAX_CHARS. @param array<string, mixed> $record */
    public static function text(array $record): string
    {
        $lines = [];
        foreach ($record as $k => $v) {
            $k = (string) $k;
            if (str_starts_with($k, '__') || in_array(strtolower($k), self::SKIP, true)) { continue; }
            foreach (self::values($v) as $s) { $lines[] = $k . ': ' . $s; }
        }
        return mb_substr(implode("\n", $lines), 0, self::MAX_CHARS);
    }

    /** @return list<string> */
    private static function values(mixed $v): array
    {
        if (is_bool($v) || $v === null) { return []; }
        if (is_scalar($v)) { return trim((string) $v) === '' ? [] : [trim((string) $v)]; }
        $out = [];
        if (is_array($v)) {
            array_walk_recursive($v, static function (mixed $x) use (&$out): void {
                if (is_string($x) && trim($x) !== '') { $out[] = trim($x); }
                elseif (is_int($x) || is_float($x)) { $out[] = (string) $x; }
            });
        }
        return $out;
    }
}

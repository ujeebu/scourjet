<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The text a person wrote in a change to a search, as the content check reads it (spec 4.3, the
 * facade's updateDataset and patchDataset): the request when it changes, the columns' names and
 * descriptions that are new or renamed, the sites to skip that are added, a place the person gave and
 * what one row is. Only what changed is checked; anything else in a patch (the limits, the schedule,
 * the search's state) is no text.
 */
final class PersonEdits
{
    /** True when $patch may hold text a person wrote (quick: no reading, no comparing). @param array<string, mixed> $patch */
    public static function touches(array $patch): bool
    {
        return isset($patch['objective']) || isset($patch['schema']) || isset($patch['sources']['exclude_hosts'])
            || isset($patch['sources']['location']) || isset($patch['sources']['entity_type']);
    }

    /**
     * The person's text $patch changes on $ds, as content check fields (request, columns, column_descriptions,
     * skipped_sites); [] when it changes none. @param array<string, mixed> $patch @return array<string, string|list<string>>
     */
    public static function changed(Dataset $ds, array $patch): array
    {
        $out = [];
        if (isset($patch['objective']) && is_string($patch['objective']) && self::text($patch['objective']) !== self::text($ds->objective)) {
            $out['request'] = self::text($patch['objective']);
        }
        if (isset($patch['schema']) && is_array($patch['schema'])) {
            $old = [];
            $oldDesc = [];
            foreach ((array) $ds->schema as $f) {
                if (!is_array($f)) { continue; }
                $old[] = mb_strtolower(self::text($f['name'] ?? ''));
                $oldDesc[] = self::text($f['description'] ?? '');
            }
            $names = [];
            $descs = [];
            foreach ($patch['schema'] as $f) {
                if (!is_array($f)) { continue; }
                $n = self::text($f['name'] ?? '');
                if ($n !== '' && !in_array(mb_strtolower($n), $old, true)) { $names[] = $n; }
                $d = self::text($f['description'] ?? '');
                if ($d !== '' && !in_array($d, $oldDesc, true)) { $descs[] = $d; }
            }
            if ($names !== []) { $out['columns'] = $names; }
            if ($descs !== []) { $out['column_descriptions'] = $descs; }
        }
        // A place the person gave (location_source caller: the plan card's "Where", the API's location), and what one row is
        // (the plan card's "One row", sources.entity_type), when they change.
        $src = is_array($patch['sources'] ?? null) ? $patch['sources'] : [];
        if (isset($src['location']) && ($src['location_source'] ?? null) === 'caller' && self::text($src['location']) !== ''
            && self::text($src['location']) !== self::text($ds->sources['location'] ?? '')) {
            $out['location'] = self::text($src['location']);
        }
        if (isset($src['entity_type']) && self::text($src['entity_type']) !== '' && self::text($src['entity_type']) !== self::text($ds->sources['entity_type'] ?? '')) {
            $out['kind'] = self::text($src['entity_type']);
        }
        $hosts = $patch['sources']['exclude_hosts'] ?? null;
        if (is_array($hosts)) {
            $had = array_map(static fn($h): string => mb_strtolower(trim((string) $h)), (array) ($ds->sources['exclude_hosts'] ?? []));
            $added = array_values(array_filter(array_map(static fn($h): string => is_scalar($h) ? trim((string) $h) : '', $hosts),
                static fn(string $h): bool => $h !== '' && !in_array(mb_strtolower($h), $had, true)));
            if ($added !== []) { $out['skipped_sites'] = $added; }
        }
        return $out;
    }

    /**
     * A person's text as compared for a change: trimmed, its line ends as one (review item 12: a form sends CRLF, the stored text
     * has LF, and the same words must not count as a change, asked of the model again).
     */
    public static function text(mixed $s): string
    {
        return is_scalar($s) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $s)) : '';
    }

    /** The search's request and columns, given as context with a change (PersonText's search_* fields). @return array<string, string|list<string>> */
    public static function contextOf(Dataset $ds): array
    {
        return ['search_request' => $ds->objective, 'search_columns' => self::names((array) $ds->schema)];
    }

    /**
     * The request as it was checked when the search was made (createFromPrompt: the request, the person's own columns, the
     * caller's location), so checking it again hits the cached verdict. @return array<string, string|list<string>>
     */
    public static function requestText(Dataset $ds): array
    {
        $own = array_values(array_filter((array) $ds->schema, static fn($f): bool => is_array($f) && !empty($f['user'])));
        $location = ($ds->sources['location_source'] ?? null) === 'caller' ? (string) ($ds->sources['location'] ?? '') : '';
        return ['prompt' => $ds->objective, 'columns' => self::names($own), 'location' => $location];
    }

    /** A schema's columns as check fields: their names and descriptions. @param array<int, mixed> $schema @return array<string, list<string>> */
    public static function columnText(array $schema): array
    {
        $descs = array_values(array_filter(array_map(static fn($f): string => is_array($f) ? trim((string) ($f['description'] ?? '')) : '', $schema)));
        return ['columns' => self::names($schema)] + ($descs !== [] ? ['column_descriptions' => $descs] : []);
    }

    /** @param array<int, mixed> $schema @return list<string> */
    private static function names(array $schema): array
    {
        return array_values(array_filter(array_map(static fn($f): string => is_array($f) ? trim((string) ($f['name'] ?? '')) : '', $schema)));
    }
}

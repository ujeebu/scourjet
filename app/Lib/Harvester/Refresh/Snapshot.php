<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The rows as a refresh session found them: the dataset version its changes are told against (ChangeSetBuilder). Per row:
 * its values, whether it was cut, the sources it was seen on (each with its kind: Snapshot::LISTING, SEARCH, RECORD or OWN),
 * and per field the value each page or record gave last (`by_url`), with when that source first gave it (`first`).
 */
final class Snapshot
{
    /** A page that lists entries (a directory, a results page of a site, an article's list): it can prove an entry gone. */
    public const LISTING = 'listing';
    /** A search's results (Maps places, job postings, a web search): ranked and changing, they never prove an entry gone. */
    public const SEARCH = 'search';
    /** A data API's record, by its API and id. */
    public const RECORD = 'record';
    /** The entity's own page, read as one record. */
    public const OWN = 'own';

    /**
     * @param list<DatasetRow> $rows every stored row, cut ones included
     * @return array{search: string, at: int, rows: array<string, array<string, mixed>>}
     */
    public static function of(string $searchId, array $rows, int $at): array
    {
        $out = [];
        foreach ($rows as $r) { $out[$r->id] = self::row($r); }
        return ['search' => $searchId, 'at' => $at, 'rows' => $out];
    }

    /** @return array<string, mixed> */
    public static function row(DatasetRow $r): array
    {
        $byUrl = [];
        $first = [];
        foreach ($r->fieldSources as $field => $entries) {
            $latest = [];
            foreach ((array) $entries as $e) {
                if (!is_array($e) || !is_string($e['url'] ?? null) || $e['url'] === '') { continue; }
                $url = $e['url'];
                $at = (string) ($e['at'] ?? '');
                // The latest value a source gave (by when it gave it; the later entry on a tie).
                if (!isset($latest[$url]) || strcmp($at, $latest[$url]['at']) >= 0) { $latest[$url] = ['value' => $e['value'] ?? null, 'at' => $at]; }
                if (!isset($first[(string) $field][$url]) || strcmp($at, (string) $first[(string) $field][$url]['at']) < 0) {
                    $first[(string) $field][$url] = ['at' => $at, 'host' => (string) ($e['host'] ?? '')] + (is_scalar($e['record'] ?? null) && (string) $e['record'] !== '' ? ['record' => (string) $e['record']] : []);
                }
            }
            foreach ($latest as $url => $l) { $byUrl[(string) $field][$url] = $l['value']; }
        }
        $sources = [];
        foreach ($r->sources as $s) {
            if (!is_array($s) || !is_string($s['url'] ?? null) || $s['url'] === '') { continue; }
            $sources[] = array_filter([
                'url' => $s['url'],
                'host' => (string) ($s['host'] ?? (parse_url($s['url'], PHP_URL_HOST) ?: '')),
                'kind' => self::kindOf($s, $r->source),
                'record' => self::recordKey($s['record'] ?? null),
                'detail' => is_string($s['detail_url'] ?? null) && $s['detail_url'] !== '' ? $s['detail_url'] : null,
            ], static fn($v): bool => $v !== null);
        }
        if ($sources === [] && is_string($r->source['url'] ?? null) && $r->source['url'] !== '') {
            // A row saved before its sources were listed: its first sighting is its source.
            $sources[] = ['url' => $r->source['url'], 'host' => (string) ($r->source['host'] ?? ''), 'kind' => self::kindOf($r->source, $r->source)];
        }
        return [
            'fields' => $r->fields,
            'cut' => $r->reviewState === 'cut',
            'sources' => $sources,
            'by_url' => $byUrl,
            'first' => $first,
        ];
    }

    /**
     * What kind of source a row's source entry is: a search's result (an unreadable page: a Maps place, a job posting), a data
     * API's record, the entity's own page (a page read as one record), else a listing.
     *
     * @param array<string, mixed> $entry one of the row's sources
     * @param array<string, mixed> $first the row's first sighting (its `source`)
     */
    public static function kindOf(array $entry, array $first): string
    {
        if (($entry['readable'] ?? true) === false) { return self::SEARCH; }
        if (self::recordKey($entry['record'] ?? null) !== null) { return self::RECORD; }
        $how = (string) ($first['source'] ?? '');
        if (($entry['url'] ?? null) === ($first['url'] ?? null)) {
            if ($how === 'single-page') { return self::OWN; }
            if (in_array($how, ['maps', 'jobs', 'news', 'serp', 'search'], true)) { return self::SEARCH; }
        }
        return self::LISTING;
    }

    /** A data API record's key ("api:id"), or null when $record names none. */
    public static function recordKey(mixed $record): ?string
    {
        if (!is_array($record) || !is_string($record['api'] ?? null) || $record['api'] === '' || !is_scalar($record['id'] ?? null) || (string) $record['id'] === '') { return null; }
        return $record['api'] . ':' . $record['id'];
    }
}

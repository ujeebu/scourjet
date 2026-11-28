<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Service\Rows;

/**
 * The age limit of a data API's terms applied to the stored rows (the parked data_api_terms; ApiTerms::maxAgeSeconds,
 * docs/data-apis.md "Terms"): every value from such an API carries its expiry (its field source's `expires_at`, set as the
 * record is read and moved on when a later read gives the value again: MergePolicy), and once it passes:
 * - the value is cleared (the cell empty) unless another of its sources that does not expire, or a later read, still gives it;
 *   a later read of the same API that gave another value (a channel's subscribers since) takes its place;
 * - the row's notes say it (`notes.expired`: the column, the API, when it was read, when it expired and was cleared, why), never
 *   the value itself;
 * - the API's data is taken out of the row: the expired field sources, the record's text kept with its sightings, the record as
 *   used and its place on the row's source; its id and identity keys stay, so a refresh can read the record again by them.
 * An entry written before the switch (no `expires_at`) expires from when it was read (`at`) by its API's terms.
 *
 * It runs at each pass's start (RunCoordinator, before the stored rows are read) and from the scheduler's tick
 * (bin/scourjet-scheduler.php), only for a search whose rows' next expiry has passed (Rows::nextExpiry: a stored count).
 * For the refresh core: valueExpiresAt() says when a value expires, nextExpiry() when a search's first one does; a refresh that
 * reads the record before then keeps the value (and with DataUse::wantsRefresh the person asked for it).
 */
final class ValueExpiry
{
    /** The row notes' key. */
    public const NOTE = 'expired';

    /** Notes kept a row (the newest; one a column). */
    private const MAX_NOTES = 20;

    public static function on(): bool
    {
        return ApiTerms::on();
    }

    /**
     * When a field source entry (or a sighting) expires, as unix seconds; null when it does not: no `expires_at`, and no API
     * among its record whose terms set an age limit.
     *
     * @param array<string, mixed> $e
     */
    public static function expiryOf(array $e, ?DataApis $apis = null): ?int
    {
        if (is_string($e['expires_at'] ?? null) && $e['expires_at'] !== '') {
            $t = strtotime($e['expires_at'], \App\Lib\Clock::now());
            return $t === false ? null : $t;
        }
        $api = self::apiOf($e, $apis);
        $max = $api?->terms()->maxAgeSeconds();
        if ($max === null) { return null; }
        $at = is_string($e['at'] ?? null) ? strtotime($e['at'], \App\Lib\Clock::now()) : false;
        return $at === false ? null : $at + $max;
    }

    /** The data API a field source entry or sighting came from (its record: {api, ...} or "data_api:<id>"), null for a page's. */
    public static function apiOf(array $e, ?DataApis $apis = null): ?ApiDescription
    {
        $r = $e['record'] ?? null;
        $id = is_array($r) && is_string($r['api'] ?? null) ? $r['api'] : (is_string($r) && str_starts_with($r, 'data_api:') ? substr($r, 9) : '');
        return $id !== '' ? ($apis ?? DataApis::installed())->get($id) : null;
    }

    /**
     * When the value a row holds in a column expires (ISO 8601, UTC): the latest expiry of the sources that give it; null when
     * one of them does not expire (a page's, a person's), or the column is empty. What a refresh schedules its re-reads by.
     */
    public static function valueExpiresAt(DatasetRow $r, string $field, ?DataApis $apis = null): ?string
    {
        $v = self::text($r->fields[$field] ?? null);
        if ($v === '') { return null; }
        $latest = null;
        foreach ((array) ($r->fieldSources[$field] ?? []) as $e) {
            if (!is_array($e) || self::text($e['value'] ?? null) !== $v) { continue; }
            $x = self::expiryOf($e, $apis);
            if ($x === null) { return null; }
            $latest = max($latest ?? $x, $x);
        }
        return $latest === null ? null : gmdate('Y-m-d\TH:i:s\Z', $latest);
    }

    /** The first moment any of a row's data from an API with an age limit expires (unix seconds); null when none does. */
    public static function earliest(DatasetRow $r, ?DataApis $apis = null): ?int
    {
        $first = null;
        $see = static function (array $e) use (&$first, $apis): void {
            if (!empty($e['expired'])) { return; }   // a sighting already emptied of the record's data
            $x = self::expiryOf($e, $apis);
            if ($x !== null) { $first = min($first ?? $x, $x); }
        };
        foreach ($r->fieldSources as $entries) {
            foreach ((array) $entries as $e) { if (is_array($e)) { $see($e); } }
        }
        foreach ($r->sources as $s) { if (is_array($s) && !self::emptied($s)) { $see($s); } }
        return $first;
    }

    /**
     * The row with its data whose expiry passed by $now taken out (the class's rules); null when nothing expired.
     */
    public static function apply(DatasetRow $r, int $now, ?DataApis $apis = null): ?DatasetRow
    {
        $fields = $r->fields;
        $fieldSources = $r->fieldSources;
        $notes = $r->notes;
        $changed = false;
        $cleared = gmdate('Y-m-d\TH:i:s\Z', $now);
        foreach ($fieldSources as $field => $entries) {
            $keep = [];
            $gone = [];
            foreach ((array) $entries as $e) {
                $x = is_array($e) ? self::expiryOf($e, $apis) : null;
                if ($x !== null && $x <= $now) { $gone[] = [$e, $x]; } else { $keep[] = $e; }
            }
            if ($gone === []) { continue; }
            $changed = true;
            $field = (string) $field;
            $v = self::text($fields[$field] ?? null);
            $fromGone = array_values(array_filter($gone, static fn(array $g): bool => self::text($g[0]['value'] ?? null) === $v));
            $stillGiven = array_filter($keep, static fn($e): bool => is_array($e) && self::text($e['value'] ?? null) === $v);
            if ($v !== '' && $fromGone !== [] && $stillGiven === []) {
                [$e, $x] = $fromGone[0];
                $api = self::apiOf($e, $apis);
                // A later read of the same API that gave another value (a channel's subscribers since): that value, as now read.
                $newer = self::latestFrom($keep, $api?->id(), $apis);
                if ($newer !== null) {
                    $fields[$field] = $newer['value'];
                    if ($keep === []) { unset($fieldSources[$field]); } else { $fieldSources[$field] = array_values($keep); }
                    continue;
                }
                unset($fields[$field]);
                $age = $api?->terms()->ageWords() ?? '';
                $name = $api?->name() ?? 'its data API';
                $notes[self::NOTE] = array_values(array_filter((array) ($notes[self::NOTE] ?? []), static fn($n): bool => !is_array($n) || ($n['field'] ?? null) !== $field));
                $notes[self::NOTE][] = ['field' => $field, 'api' => $api?->id() ?? '', 'source' => $name, 'read' => (string) ($e['at'] ?? ''),
                    'expired' => gmdate('Y-m-d\TH:i:s\Z', $x), 'cleared' => $cleared,
                    'why' => $name . "'s terms: its data is refreshed or removed within " . ($age !== '' ? $age : '? days') . ' of being read'];
                $notes[self::NOTE] = array_slice($notes[self::NOTE], -self::MAX_NOTES);
            }
            if ($keep === []) { unset($fieldSources[$field]); } else { $fieldSources[$field] = array_values($keep); }
        }
        $sources = $r->sources;
        foreach ($sources as $i => $s) {
            if (!is_array($s) || self::emptied($s)) { continue; }
            $x = self::expiryOf($s, $apis);
            if ($x === null || $x > $now) { continue; }
            // The record's data goes; its address, id and keys stay (a refresh reads it again by them).
            unset($s['record_text'], $s['address']);
            $s['expired'] = $cleared;
            $sources[$i] = $s;
            $changed = true;
        }
        $source = $r->source;
        $x = isset($source['expires_at']) || is_array($source['record'] ?? null) ? self::expiryOf($source + ['at' => (string) ($r->sources[0]['at'] ?? '')], $apis) : null;
        if ($x !== null && $x <= $now && !self::emptied($source)) {
            unset($source['raw'], $source['address'], $source['page_countries'], $source['record_text']);
            if (is_array($source['record'] ?? null)) { unset($source['record']['fields']); }
            $source['expired'] = $cleared;
            $changed = true;
        }
        return $changed ? $r->with(['fields' => $fields, 'fieldSources' => $fieldSources, 'sources' => $sources, 'source' => $source, 'notes' => $notes]) : null;
    }

    /**
     * A search's rows with their expired data taken out (apply()), when the first expiry of its rows has passed (Rows::nextExpiry,
     * a stored count: no row is read while none is due). How many rows changed.
     */
    public static function sweep(Rows $rows, string $datasetId, int $now, ?DataApis $apis = null): int
    {
        $next = $rows->nextExpiry($datasetId, static fn(DatasetRow $r): ?int => self::earliest($r, $apis));
        if ($next === 0 || $next > $now) { return 0; }
        $n = 0;
        foreach ($rows->rows($datasetId, ['includeCut' => true]) as $r) {
            if ((self::earliest($r, $apis) ?? PHP_INT_MAX) > $now) { continue; }
            $done = $rows->updateRow($datasetId, $r->id, static fn(DatasetRow $fresh): ?DatasetRow => self::apply($fresh, $now, $apis));
            if ($done !== null) { $n++; }
        }
        return $n;
    }

    /** The first expiry of a search's rows (ISO 8601, UTC), null when none of them expires: when a refresh must read them again. */
    public static function nextExpiry(Rows $rows, string $datasetId, ?DataApis $apis = null): ?string
    {
        $next = $rows->nextExpiry($datasetId, static fn(DatasetRow $r): ?int => self::earliest($r, $apis));
        return $next === 0 ? null : gmdate('Y-m-d\TH:i:s\Z', $next);
    }

    /** The note on a row's column whose value was cleared, when the cell is still empty (null: none). @return ?array<string, string> */
    public static function noteOn(DatasetRow $r, string $field): ?array
    {
        if (self::text($r->fields[$field] ?? null) !== '') { return null; }
        foreach (array_reverse((array) ($r->notes[self::NOTE] ?? [])) as $n) {
            if (is_array($n) && ($n['field'] ?? null) === $field) { return array_map('strval', $n); }
        }
        return null;
    }

    /**
     * The data API whose terms keep a row's value out of a copy shared beyond the search (a share link, an example: it is
     * redistributed, and frozen, never refreshed): its name when every source of the value is such an API's (no resale, or an
     * age limit); null when another source gives it too, or none restricts it.
     */
    public static function notShared(DatasetRow $r, string $field, ?DataApis $apis = null): ?string
    {
        $v = self::text($r->fields[$field] ?? null);
        if ($v === '') { return null; }
        $by = null;
        foreach ((array) ($r->fieldSources[$field] ?? []) as $e) {
            if (!is_array($e) || self::text($e['value'] ?? null) !== $v) { continue; }
            $api = self::apiOf($e, $apis);
            // Its API's terms restrict all its data, or this value's field is one a sold dataset may not carry (a publisher's abstract).
            $field = $api !== null && array_intersect(array_map('strval', (array) ($e['record_field'] ?? [])), $api->noResalePaths()) !== [];
            if ($api === null || (!$api->terms()->restricts() && !$field)) { return null; }
            $by ??= $api->name();
        }
        return $by;
    }

    /** The latest kept field source from that API that holds a value (its read: `at`), null when none. @param list<mixed> $entries */
    private static function latestFrom(array $entries, ?string $api, ?DataApis $apis = null): ?array
    {
        if ($api === null) { return null; }
        $best = null;
        foreach ($entries as $e) {
            if (!is_array($e) || self::text($e['value'] ?? null) === '' || self::apiOf($e, $apis)?->id() !== $api) { continue; }
            if ($best === null || strcmp((string) ($e['at'] ?? ''), (string) ($best['at'] ?? '')) > 0) { $best = $e; }
        }
        return $best;
    }

    /** A sighting or source already emptied of its record's data. */
    private static function emptied(array $s): bool
    {
        return is_string($s['expired'] ?? null) && $s['expired'] !== '';
    }

    /** A value as text, as the workbook compares a cell with its sources. */
    private static function text(mixed $v): string
    {
        if ($v === null || $v === []) { return ''; }
        if (is_array($v)) { return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        return is_bool($v) ? ($v ? 'yes' : 'no') : trim((string) $v);
    }
}

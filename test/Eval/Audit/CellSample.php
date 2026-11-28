<?php
namespace App\Test\Eval\Audit;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Read\Traceability;

/**
 * The cells of a dataset (one stored row's value in one column) and a stratified sample of them
 * for the accuracy audit (bin/audit-sample.php).
 *
 * A cell's fill path is how its value came to be, from its field sources (the entry whose
 * value the cell shows):
 * - `merged`: the column's entries come from two hosts or more (the value was chosen among them);
 * - `gap_fill`: read by a gap fill (`via` fill);
 * - `detail`: read on the entity's own page by the detail phase or a reveal (`via` detail, reveal);
 * - `maps`: a maps place (a page that is not readable, or a maps host);
 * - `listing`: read on a listing the row was seen on;
 * - `enrichment`: read on another page than any listing it was seen on (an enrichment fetch).
 *
 * The sample is stratified by column × fill path (each stratum gets an equal share, what a small
 * stratum cannot fill going to the others), and within a stratum spread across hosts (one cell
 * per host in turn). Every order comes from a hash of the seed, so the same seed draws the same
 * cells.
 */
final class CellSample
{
    public const PATHS = ['listing', 'detail', 'gap_fill', 'maps', 'merged', 'enrichment'];

    /**
     * Every non-empty cell of the rows that are not cut.
     *
     * @param list<DatasetRow> $rows
     * @param list<array> $schema the dataset's schema
     * @return list<array{id: string, row: string, column: string, type: string, entity: string, value: string,
     *     raw: ?string, path: string, host: string, url: string, readable: bool, flags: list<string>, hosts: list<string>}>
     */
    public static function cells(array $rows, array $schema): array
    {
        $types = [];
        foreach ($schema as $f) { [$n, $t] = Normalizer::describe($f); $types[$n] = $t; }
        $idField = Normalizer::identityFieldName($schema);
        $out = [];
        foreach ($rows as $row) {
            if ($row->reviewState === 'cut') { continue; }
            $entity = is_scalar($row->fields[$idField] ?? null) ? trim((string) $row->fields[$idField]) : '';
            $listings = [];
            foreach (array_merge([$row->source], $row->sources) as $s) {
                if (is_array($s) && ($s['url'] ?? '') !== '') { $listings[(string) $s['url']] = true; }
            }
            foreach ($types as $col => $type) {
                $v = $row->fields[$col] ?? null;
                if (!is_scalar($v) || trim((string) $v) === '') { continue; }
                $value = trim((string) $v);
                $entries = array_values(array_filter((array) ($row->fieldSources[$col] ?? []), 'is_array'));
                $entry = $entries[0] ?? [];
                foreach ($entries as $e) {
                    if (is_scalar($e['value'] ?? null) && trim((string) $e['value']) === $value) { $entry = $e; break; }
                }
                if ($entry === []) {
                    $entry = ['url' => (string) ($row->source['url'] ?? ''), 'host' => (string) ($row->source['host'] ?? '')]
                        + (array_key_exists('readable', $row->source) ? ['readable' => $row->source['readable']] : []);
                }
                $hosts = [];
                foreach ($entries as $e) { if (($h = self::hostOf($e)) !== '') { $hosts[$h] = true; } }
                $out[] = [
                    'id' => $row->id . '.' . $col,
                    'row' => $row->id,
                    'column' => $col,
                    'type' => $type,
                    'entity' => $entity,
                    'value' => $value,
                    'raw' => is_scalar($entry['raw'] ?? null) ? (string) $entry['raw'] : null,
                    'path' => self::path($entry, count($hosts), $listings),
                    'host' => self::hostOf($entry),
                    'url' => (string) ($entry['url'] ?? ''),
                    'readable' => ($entry['readable'] ?? true) !== false,
                    'flags' => array_values(array_map('strval', (array) ($entry['flags'] ?? []))),
                    'hosts' => array_keys($hosts),
                ];
            }
        }
        return $out;
    }

    /** @param array<string, true> $listings the urls of the listings the row was seen on */
    public static function path(array $entry, int $hosts, array $listings): string
    {
        $via = (string) ($entry['via'] ?? '');
        $host = self::hostOf($entry);
        return match (true) {
            $hosts >= 2 => 'merged',
            $via === 'fill' => 'gap_fill',
            $via === 'detail' || $via === 'reveal' => 'detail',
            ($entry['readable'] ?? true) === false || preg_match('/(^|\.)maps\.google\./', $host) === 1 => 'maps',
            isset($listings[(string) ($entry['url'] ?? '')]) => 'listing',
            default => 'enrichment',
        };
    }

    /**
     * $n cells drawn from $cells: stratified by column × fill path, spread across hosts.
     *
     * @param list<array> $cells
     * @return list<array> in stratum order, then draw order
     */
    public static function draw(array $cells, int $n, string $seed): array
    {
        $strata = [];
        foreach ($cells as $c) { $strata[$c['column'] . ' × ' . $c['path']][] = $c; }
        ksort($strata);
        $quota = self::allocate(array_map('count', $strata), $n);
        $out = [];
        foreach ($strata as $key => $members) {
            $byHost = [];
            foreach ($members as $c) { $byHost[$c['host']][] = $c; }
            foreach ($byHost as $h => $list) {
                usort($list, static fn(array $a, array $b): int => strcmp(self::rank($seed, $a['id']), self::rank($seed, $b['id'])));
                $byHost[$h] = $list;
            }
            $hosts = array_map('strval', array_keys($byHost));
            usort($hosts, static fn(string $a, string $b): int => strcmp(self::rank($seed, "host:$a"), self::rank($seed, "host:$b")));
            $taken = 0;
            for ($round = 0; $taken < $quota[$key]; $round++) {
                foreach ($hosts as $h) {
                    if ($taken >= $quota[$key]) { break; }
                    if (isset($byHost[$h][$round])) { $out[] = $byHost[$h][$round]; $taken++; }
                }
            }
        }
        return $out;
    }

    /**
     * The probability draw() takes each cell, over its seeds (a seed orders a stratum's hosts and each host's cells at random):
     * its stratum's quota (allocate) is taken in whole rounds of one cell per host with cells left, then a part round from
     * hosts in random order. So a cell of a host with m cells in a stratum with R whole rounds is taken with probability
     * (min(m, R) + (m > R ? the part round's cells / its hosts : 0)) / m. The audit's labels carry it (the planning log).
     *
     * @param list<array> $cells
     * @return array<string, float> cell id => probability
     */
    public static function inclusion(array $cells, int $n): array
    {
        $strata = [];
        foreach ($cells as $c) { $strata[$c['column'] . ' × ' . $c['path']][] = $c; }
        ksort($strata);
        $quota = self::allocate(array_map('count', $strata), $n);
        $out = [];
        foreach ($strata as $key => $members) {
            $byHost = [];
            foreach ($members as $c) { $byHost[$c['host']] = ($byHost[$c['host']] ?? 0) + 1; }
            [$rounds, $taken] = [0, 0];
            while (true) {
                $next = count(array_filter($byHost, static fn(int $m): bool => $m > $rounds));
                if ($next === 0 || $taken + $next > $quota[$key]) { break; }
                $taken += $next;
                $rounds++;
            }
            $part = count(array_filter($byHost, static fn(int $m): bool => $m > $rounds));
            $extra = $part > 0 ? ($quota[$key] - $taken) / $part : 0.0;
            foreach ($members as $c) {
                $m = $byHost[$c['host']];
                $out[(string) $c['id']] = (min($m, $rounds) + ($m > $rounds ? $extra : 0.0)) / $m;
            }
        }
        return $out;
    }

    /**
     * An equal share of $n per stratum; what a stratum has too few cells for goes to the others.
     * The remainder of an uneven split goes to the strata first in key order.
     *
     * @param array<string, int> $sizes
     * @return array<string, int>
     */
    public static function allocate(array $sizes, int $n): array
    {
        $quota = array_fill_keys(array_keys($sizes), 0);
        $left = min($n, array_sum($sizes));
        $open = array_keys($sizes);
        // The strata too small for an equal share take all they have, until none is.
        do {
            $small = array_values(array_filter($open, static fn(string $k): bool => $sizes[$k] * count($open) <= $left));
            foreach ($small as $k) { $quota[$k] = $sizes[$k]; $left -= $sizes[$k]; }
            $open = array_values(array_diff($open, $small));
        } while ($small !== [] && $open !== []);
        foreach ($open as $i => $k) {
            $quota[$k] = intdiv($left, count($open)) + ($i < $left % count($open) ? 1 : 0);
        }
        return $quota;
    }

    /**
     * Whether the value is shown by its page, by the engine's own test (Traceability): `traced`,
     * `untraced`, `not_checked` (a column the test does not check), `stub` (every saved copy is a
     * consent wall or an empty shell), `no_copy` (the page was not saved) or `no_page` (a maps
     * place: no page to save).
     *
     * @param list<string> $bodies the page's saved copies
     */
    public static function trace(array $cell, array $bodies, ?string $idField): string
    {
        if (!$cell['readable']) { return 'no_page'; }
        if ($bodies === []) { return 'no_copy'; }
        $checked = in_array($cell['type'], ['phone', 'email', 'url'], true) || $cell['column'] === $idField;
        $real = array_values(array_filter($bodies, static fn(string $b): bool => !Traceability::isStub($b)));
        if ($real === []) { return 'stub'; }
        if (!$checked) { return 'not_checked'; }
        foreach ($real as $b) {
            if (Traceability::untraced([$cell['column'] => $cell['value']], [$cell['column'] => $cell['type']], $idField, $b) === []) { return 'traced'; }
        }
        return 'untraced';
    }

    /**
     * The snippet of the copy that shows the value (else of the first real copy, else the first),
     * with the read mode of that copy.
     *
     * @param list<array{body: string, mode: string}> $copies
     * @return ?array{text: string, anchor: string, highlight: ?array{0: int, 1: int}, page_chars: int, mode: string}
     */
    public static function snippet(array $cell, array $copies): ?array
    {
        if ($copies === []) { return null; }
        $best = null;
        foreach ($copies as $c) {
            $s = PageSnippet::around($c['body'], $cell['value'], $cell['type'], $cell['entity']) + ['mode' => $c['mode']];
            if ($s['anchor'] === 'value') { return $s; }
            $rank = ['markup' => 0, 'entity' => 1, 'entity_part' => 2, 'entity_word' => 3, 'none' => 4][$s['anchor']] + (Traceability::isStub($c['body']) ? 5 : 0);
            if ($best === null || $rank < $best[0]) { $best = [$rank, $s]; }
        }
        return $best[1];
    }

    public static function hostOf(array $e): string
    {
        $h = strtolower((string) ($e['host'] ?? '') ?: (string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    private static function rank(string $seed, string $id): string
    {
        return hash('sha256', "$seed|$id");
    }
}

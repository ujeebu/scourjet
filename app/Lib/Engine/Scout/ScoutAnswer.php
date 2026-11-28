<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Enrich\PageLinks;

/**
 * A quick first answer to a search's request (the parked scout_answer): rows from a model with web search, each with the page
 * it cites, and the addresses it cites. Never trusted as rows: its citations are sources for the planner (ScoutPrompt, the
 * plan check's cited addresses) and its rows candidates whose pages the pass reads (ScoutReads).
 *
 * $searched: the answer came from a model that searched the web, so the pages it cites exist (it read them); an answer from
 * memory cites addresses that may not.
 */
final class ScoutAnswer
{
    /** @param list<ScoutRow> $rows */
    public function __construct(public readonly string $from, public readonly bool $searched, public readonly array $rows) {}

    /**
     * An answer stored as the battery's scorer reads a search (Test\Eval\HeadToHead\ArmSearch: its dataset's columns, its rows
     * with their values, row source, sources and each value's own source).
     *
     * @param array<string, mixed> $stored
     */
    public static function fromStoredSearch(array $stored, string $from, bool $searched): self
    {
        $columns = array_values(array_filter(array_map(static fn($f): string => is_array($f) ? (string) ($f['name'] ?? '') : (is_string($f) ? $f : ''),
            (array) ($stored['dataset']['schema'] ?? [])), 'strlen'));
        $rows = [];
        foreach ((array) ($stored['rows'] ?? []) as $r) {
            if (!is_array($r)) { continue; }
            $fields = is_array($r['fields'] ?? null) ? $r['fields'] : [];
            $page = is_string($r['source']['url'] ?? null) ? $r['source']['url'] : '';
            if ($page === '') {
                foreach ((array) ($r['sources'] ?? []) as $s) { if (is_array($s) && is_string($s['url'] ?? null) && $s['url'] !== '') { $page = $s['url']; break; } }
            }
            $valueSources = [];
            foreach ((array) ($r['fieldSources'] ?? []) as $col => $list) {
                foreach ((array) $list as $s) {
                    if (is_array($s) && is_string($s['url'] ?? null) && $s['url'] !== '') { $valueSources[(string) $col][] = $s['url']; }
                }
            }
            $rows[] = new ScoutRow(self::values($fields, $columns), self::url($page), $valueSources);
        }
        return new self($from, $searched, $rows);
    }

    /**
     * An answer's JSON rows as the first answer's prompt asks for them (LiveScoutSource): objects holding the columns, a
     * source_url and value_sources (column => page).
     *
     * @param list<mixed> $objects
     * @param list<string> $columns
     */
    public static function fromObjects(array $objects, array $columns, string $from, bool $searched): self
    {
        $rows = [];
        foreach ($objects as $o) {
            if (!is_array($o)) { continue; }
            $fields = [];
            foreach ($o as $k => $v) {
                if (in_array($k, ['source_url', 'value_sources'], true) || !is_scalar($v)) { continue; }
                $fields[(string) $k] = (string) $v;
            }
            $valueSources = [];
            foreach ((array) ($o['value_sources'] ?? []) as $col => $u) {
                foreach (is_array($u) ? $u : [$u] as $x) { if (is_string($x) && self::url($x) !== '') { $valueSources[(string) $col][] = self::url($x); } }
            }
            $values = self::values($fields, $columns);
            if (array_filter($values, static fn(string $v): bool => trim($v) !== '') === []) { continue; }
            $rows[] = new ScoutRow($values, self::url(is_string($o['source_url'] ?? null) ? $o['source_url'] : ''), $valueSources);
        }
        return new self($from, $searched, $rows);
    }

    /** @return list<string> every address it cites, once each (pageKey): its rows' pages first, then its values' */
    public function citations(): array
    {
        $out = [];
        foreach ($this->rows as $r) { if ($r->page !== '') { $out[self::pageKey($r->page)] ??= $r->page; } }
        foreach ($this->rows as $r) {
            foreach ($r->valueSources as $urls) { foreach ($urls as $u) { if (self::url($u) !== '') { $out[self::pageKey($u)] ??= $u; } } }
        }
        return array_values($out);
    }

    /** @return array<string, true> the cited addresses by pageKey (the plan check's verified addresses) */
    public function citedKeys(): array
    {
        return array_fill_keys(array_map(self::pageKey(...), $this->citations()), true);
    }

    /**
     * The pages its rows cite, each once, with the names of the rows that cite it: the pages the most rows cite first, then
     * in the order cited. A row with no page or no name is no candidate.
     *
     * @return list<array{url: string, rows: list<string>}>
     */
    public function pages(): array
    {
        $byKey = [];
        $order = [];
        foreach ($this->rows as $r) {
            $name = $r->name();
            if ($r->page === '' || $name === '') { continue; }
            $k = self::pageKey($r->page);
            if (!isset($byKey[$k])) { $byKey[$k] = ['url' => $r->page, 'rows' => []]; $order[$k] = count($order); }
            if (!in_array($name, $byKey[$k]['rows'], true)) { $byKey[$k]['rows'][] = $name; }
        }
        $keys = array_keys($byKey);
        usort($keys, static fn(string $a, string $b): int => [count($byKey[$b]['rows']), $order[$a]] <=> [count($byKey[$a]['rows']), $order[$b]]);
        return array_map(static fn(string $k): array => $byKey[$k], $keys);
    }

    /**
     * The sites its rows cite, by bare host, the most rows first (then in the order cited): the rows on each and its pages
     * (pages() order).
     *
     * @return array<string, array{rows: int, pages: list<array{url: string, rows: list<string>}>}>
     */
    public function hosts(): array
    {
        $out = [];
        foreach ($this->pages() as $p) {
            $h = self::host($p['url']);
            if ($h === '') { continue; }
            $out[$h] ??= ['rows' => 0, 'pages' => []];
            $out[$h]['rows'] += count($p['rows']);
            $out[$h]['pages'][] = $p;
        }
        $order = array_flip(array_keys($out));
        uksort($out, static fn(string $a, string $b): int => [$out[$b]['rows'], $order[$a]] <=> [$out[$a]['rows'], $order[$b]]);
        return $out;
    }

    /**
     * What a plan keeps of it (its body's v2.scout, read by the pass: ScoutReads::forPass): where it came from, whether it was
     * searched, its rows, and its cited pages with the rows citing each, at most $maxPages (those the most rows cite), the rows
     * of the pages left out counted.
     *
     * @return array<string, mixed>
     */
    public function toBody(int $maxPages): array
    {
        $pages = $this->pages();
        $kept = array_slice($pages, 0, max(0, $maxPages));
        $left = 0;
        foreach (array_slice($pages, count($kept)) as $p) { $left += count($p['rows']); }
        return ['from' => $this->from, 'searched' => $this->searched, 'rows' => count($this->rows), 'pages' => $kept]
            + ($left > 0 ? ['rows_left_out' => $left] : []);
    }

    /**
     * The key one page is compared by: its canonical address (Enrich\PageLinks::canonical: no fragment, the scheme and host in
     * lower case, no closing slash), on https, the host without its www.
     */
    public static function pageKey(string $url): string
    {
        $c = PageLinks::canonical(trim($url));
        if (preg_match('#^[a-z][a-z0-9+.-]*://(?:www\.)?([^/?]+)(.*)$#i', $c, $m) !== 1) { return $c; }
        return 'https://' . strtolower($m[1]) . $m[2];
    }

    /** A page's bare host (no www), lower case; '' for no web address. */
    public static function host(string $url): string
    {
        $h = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** A web address as cited, trimmed; '' when it is none (no http or https scheme, no host). */
    private static function url(string $u): string
    {
        $u = trim($u);
        return preg_match('#^https?://[^/\s?\#]+#i', $u) === 1 ? $u : '';
    }

    /**
     * A row's values in the answer's column order, then any other key it holds, each a trimmed string.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $columns
     * @return array<string, string>
     */
    private static function values(array $fields, array $columns): array
    {
        $out = [];
        foreach ($columns as $c) {
            if (array_key_exists($c, $fields) && is_scalar($fields[$c])) { $out[$c] = trim((string) $fields[$c]); }
        }
        foreach ($fields as $k => $v) {
            if (!array_key_exists((string) $k, $out) && is_scalar($v)) { $out[(string) $k] = trim((string) $v); }
        }
        return $out;
    }
}

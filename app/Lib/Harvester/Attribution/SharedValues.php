<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityKeys, Normalizer};

/**
 * Contact values one host gave to several distinct entities (shared_min_entities of
 * app/Config/attribution.json or more): a group's or a directory's own phone, email or website
 * rather than each entity's. Each entity's sighting of the value is judged again on the saved
 * copies of the page it was read from (Attribution):
 *
 * - shown only as the site's own (SITE_CONTACT) or outside the entity's own block
 *   (OUTSIDE_BLOCK): the sighting is removed, and the value is no longer the entity's unless
 *   another source gave it too; the row's notes keep what was removed;
 * - anything else (shown in the entity's own block, or where the page cannot tell: not shown,
 *   fewer than two names to tell blocks by): the value stays, its sighting flagged SHARED.
 *
 * Only the schema's contact fields are read (Attribution::contactTypes). A row the user marked
 * kept is never changed but by the flag. A sighting whose page has no saved copy is left as it is.
 */
final class SharedValues
{
    /** @var callable(string): list<string> */
    private $copies;
    /** @var array<string,string> */
    private readonly array $types;
    private readonly string $identityField;
    /** @var array<string, array<string, array<string,string>>> page url => row id => field => verdict */
    private array $listingCache = [];

    /** @param callable(string $url): list<string> $copies the saved copies (bodies) of a page */
    public function __construct(array $schema, callable $copies)
    {
        $this->copies = $copies;
        $this->types = Attribution::contactTypes($schema);
        $this->identityField = Normalizer::identityFieldName($schema) ?? '';
    }

    /**
     * What to change in $rows (cut rows are left out).
     *
     * @param list<DatasetRow> $rows every stored row of the dataset
     * @return list<array{row:string, field:string, value:string, host:string, url:string, action:string, reason:string}>
     *         action `shared` (flag the sighting) or `drop` (remove it), with the Attribution reason
     */
    public function changes(array $rows): array
    {
        $min = PageLayout::vocabulary()['shared_min_entities'];
        $byId = [];
        $groups = [];
        $atListing = [];
        foreach ($rows as $r) {
            if ($r->reviewState === 'cut') { continue; }
            $byId[$r->id] = $r;
            foreach ($r->sources as $s) {
                if (is_array($s) && is_string($s['url'] ?? null)) { $atListing[$s['url']][$r->id] = true; }
            }
            foreach ($r->fieldSources as $f => $entries) {
                $type = $this->types[$f] ?? '';
                if (!in_array($type, Attribution::CONTACT_TYPES, true)) { continue; }
                foreach ((array) $entries as $e) {
                    $k = is_array($e) && is_scalar($e['value'] ?? null) ? PageLayout::valueKey($type, (string) $e['value']) : '';
                    $h = self::hostOf($e);
                    if ($k !== '' && $h !== '') { $groups[$h . "\0" . $f . "\0" . $k][$r->id] = true; }
                }
            }
        }
        $out = [];
        foreach ($groups as $g => $ids) {
            if (count($ids) < $min || self::entities(array_map(static fn($id): DatasetRow => $byId[(string) $id], array_keys($ids)), $this->identityField) < $min) { continue; }
            [$host, $field, $key] = explode("\0", $g);
            $type = $this->types[$field];
            foreach (array_keys($ids) as $id) {
                $id = (string) $id;
                $row = $byId[$id];
                foreach ((array) $row->fieldSources[$field] as $e) {
                    if (self::hostOf($e) !== $host || PageLayout::valueKey($type, (string) $e['value']) !== $key) { continue; }
                    $verdict = $this->verdict($row, (string) $field, $e, $byId, $atListing);
                    if ($verdict === null) { continue; }
                    $value = (string) $e['value'];
                    $base = ['row' => $id, 'field' => (string) $field, 'value' => $value, 'host' => $host, 'url' => (string) ($e['url'] ?? '')];
                    if (in_array($verdict, [Attribution::SITE_CONTACT, Attribution::OUTSIDE_BLOCK], true) && $row->reviewState !== 'kept') {
                        $out[] = $base + ['action' => 'drop', 'reason' => $verdict];
                    } elseif (!in_array(Attribution::SHARED, (array) ($e['flags'] ?? []), true)) {
                        $out[] = $base + ['action' => 'shared', 'reason' => Attribution::SHARED];
                    }
                }
            }
        }
        return $out;
    }

    /**
     * $row with $changes (changes() for it) made, or null when nothing changes.
     *
     * @param list<array{row:string, field:string, value:string, host:string, url:string, action:string, reason:string}> $changes
     * @param array<string,string> $types field => type
     */
    public static function apply(DatasetRow $row, array $changes, array $types): ?DatasetRow
    {
        $fs = $row->fieldSources;
        $fields = $row->fields;
        $notes = $row->notes;
        $changed = false;
        foreach ($changes as $c) {
            if (($c['row'] ?? null) !== $row->id) { continue; }
            $f = $c['field'];
            $type = $types[$f] ?? '';
            $k = PageLayout::valueKey($type, $c['value']);
            $entries = (array) ($fs[$f] ?? []);
            $hit = false;
            foreach ($entries as $n => $e) {
                if (!is_array($e) || self::hostOf($e) !== $c['host'] || (string) ($e['url'] ?? '') !== (string) ($c['url'] ?? '')
                    || PageLayout::valueKey($type, (string) ($e['value'] ?? '')) !== $k) { continue; }
                $hit = true;
                if ($c['action'] !== 'drop') {
                    $flag = (string) ($c['reason'] ?? Attribution::SHARED);   // shared, or practice
                    if (!in_array($flag, (array) ($e['flags'] ?? []), true)) {
                        $entries[$n]['flags'] = array_values(array_merge((array) ($e['flags'] ?? []), [$flag]));
                        $changed = true;
                    }
                } else {
                    unset($entries[$n]);
                    $changed = true;
                }
            }
            if (!$hit) { continue; }
            $entries = array_values($entries);
            if ($c['action'] !== 'drop') { $fs[$f] = $entries; continue; }
            if ($entries === []) { unset($fs[$f]); } else { $fs[$f] = $entries; }
            $shown = $fields[$f] ?? null;
            if (is_scalar($shown) && PageLayout::valueKey($type, (string) $shown) === $k) {
                $still = array_filter($entries, static fn(array $e): bool => PageLayout::valueKey($type, (string) ($e['value'] ?? '')) === $k);
                if ($still === []) {
                    $next = self::best($entries);
                    if ($next === null) { unset($fields[$f]); } else { $fields[$f] = $next; }
                }
            }
            $notes['attribution'][] = ['field' => $f, 'value' => $c['value'], 'host' => $c['host'], 'reason' => $c['reason']];
        }
        return $changed ? $row->with(['fields' => $fields, 'fieldSources' => $fs, 'notes' => $notes]) : null;
    }

    /**
     * How the entity's page shows the value: OWN, UNKNOWN, a reason it is not the entity's, or
     * null when no saved copy of the page is left to judge it on.
     */
    private function verdict(DatasetRow $row, string $field, array $e, array $byId, array $atListing): ?string
    {
        $url = (string) ($e['url'] ?? '');
        $bodies = $url !== '' ? ($this->copies)($url) : [];
        if ($bodies === []) { return null; }
        $verdicts = [];
        $ownPage = in_array((string) ($e['via'] ?? ''), ['fill', 'detail', 'reveal'], true) || !isset($atListing[$url]);
        if ($ownPage) {
            $name = is_scalar($row->fields[$this->identityField] ?? null) ? [(string) $row->fields[$this->identityField]] : [];
            if (Attribution::ownSiteOf($row->fields, $this->types, self::hostOf($e), (string) ($name[0] ?? ''))) { return Attribution::OWN; }
            foreach ($bodies as $b) {
                $page = PageLayout::of($b, $url);
                $practice = Attribution::practicePage($page, self::hostOf($e), $name, Attribution::websitesOf([$row->fields], $this->types));
                $verdicts[] = Attribution::singleVerdicts($page, [$field => $e['value']], $this->types, $name, self::hostOf($e), $practice)[$field] ?? Attribution::UNKNOWN;
            }
        } else {
            if (!isset($this->listingCache[$url])) {
                $entities = [];
                $ids = array_map('strval', array_keys($atListing[$url]));
                foreach ($ids as $id) {
                    $r = $byId[$id];
                    $vals = [$this->identityField => (string) ($r->fields[$this->identityField] ?? '')];
                    foreach ($r->fieldSources as $f => $entries) {
                        foreach ((array) $entries as $x) {
                            if (is_array($x) && ($x['url'] ?? '') === $url && is_scalar($x['value'] ?? null) && $f !== $this->identityField) { $vals[$f] = (string) $x['value']; }
                        }
                    }
                    $entities[] = $vals;
                }
                $merged = [];
                foreach ($bodies as $b) {
                    foreach (Attribution::listingVerdicts(PageLayout::of($b, $url), $entities, $this->types, $this->identityField, (string) parse_url($url, PHP_URL_HOST)) as $i => $fv) {
                        foreach ($fv as $f => $v) { $merged[$ids[$i]][$f][] = $v; }
                    }
                }
                $this->listingCache = count($this->listingCache) > 64 ? [] : $this->listingCache;
                $this->listingCache[$url] = $merged;
            }
            $verdicts = $this->listingCache[$url][$row->id][$field] ?? [];
        }
        return self::combine($verdicts);
    }

    /**
     * How many distinct entities $rows are: rows of one name, or that link the same own page (or
     * a page with the same record number on one host: a profile in two languages), are one
     * entity the matcher has not merged yet.
     *
     * @param list<DatasetRow> $rows
     */
    private static function entities(array $rows, string $identityField): int
    {
        $parent = [];
        $find = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) { $parent[$i] = $parent[$parent[$i]]; $i = $parent[$i]; }
            return $i;
        };
        $owner = [];
        foreach ($rows as $i => $r) {
            $parent[$i] = $i;
            $keys = [];
            $name = Attribution::labelKey((string) (is_scalar($r->fields[$identityField] ?? null) ? $r->fields[$identityField] : ''));
            if ($name !== '') { $keys[] = 'n:' . $name; }
            $links = [(string) ($r->source['detail_url'] ?? '')];
            foreach ($r->sources as $s) { $links[] = is_array($s) ? (string) ($s['detail_url'] ?? '') : ''; }
            foreach (array_filter($links) as $l) {
                $host = self::hostOf(['url' => $l]);
                $path = rtrim(strtolower(rawurldecode((string) parse_url($l, PHP_URL_PATH))), '/');
                $keys[] = 'd:' . $host . $path;
                if (preg_match('/(\d{4,})\D*$/', $path, $m) === 1) { $keys[] = 'i:' . $host . ':' . $m[1]; }
            }
            foreach ($keys as $k) {
                if (isset($owner[$k])) { $parent[$find($i)] = $find($owner[$k]); } else { $owner[$k] = $i; }
            }
        }
        $roots = [];
        foreach (array_keys($rows) as $i) { $roots[$find($i)] = true; }
        return count($roots);
    }

    /** One verdict from several copies' verdicts: own wins, then the site's own, then outside its block, then unknown. */
    private static function combine(array $verdicts): string
    {
        foreach ([Attribution::OWN, Attribution::PRACTICE, Attribution::SITE_CONTACT, Attribution::OUTSIDE_BLOCK] as $v) {
            if (in_array($v, $verdicts, true)) { return $v; }
        }
        return Attribution::UNKNOWN;
    }

    /** The value backed by the most hosts among $entries, those seen without a distrust flag first (null: none). */
    private static function best(array $entries): mixed
    {
        $score = [];
        $value = [];
        foreach ($entries as $e) {
            if (!is_array($e) || !is_scalar($e['value'] ?? null) || trim((string) $e['value']) === '') { continue; }
            $v = (string) $e['value'];
            $trusted = array_intersect(EntityKeys::DISTRUST_FLAGS, (array) ($e['flags'] ?? [])) === [] ? 1 : 0;
            $score[$v][0] = max($score[$v][0] ?? 0, $trusted);
            $score[$v][1][self::hostOf($e)] = true;
            $value[$v] = $e['value'];
        }
        if ($score === []) { return null; }
        uksort($score, static fn($a, $b): int => [$score[$b][0], count($score[$b][1])] <=> [$score[$a][0], count($score[$a][1])]);
        return $value[(string) array_key_first($score)];
    }

    private static function hostOf(mixed $e): string
    {
        if (!is_array($e)) { return ''; }
        $h = strtolower(trim((string) ($e['host'] ?? '')));
        if ($h === '') { $h = strtolower((string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: '')); }
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}

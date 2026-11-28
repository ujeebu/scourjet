<?php
namespace App\Test\Eval\Replay;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * What run 3 read, recovered from what it saved, so a replay can answer where the run paid an
 * outside service and saved nothing but the result:
 *
 * - search results: the frontier keeps every query of the search and the listing urls each one
 *   led to (cursors whose parent is the query); a maps query's places are the rows the run took
 *   from it (`source.source` maps, `source.query`). Served as the search API's answer.
 * - the reading LLM: a page's text goes to the reading LLM, whose answer the run did not save.
 *   The rows did: every value keeps the url it was read on (`fieldSources`), and every sighting
 *   its listing url and the entry's own link (`detail_url`). Given a page's text, the oracle
 *   finds the page the run read (the one whose recorded entries the text names most) and answers
 *   with the entries recorded for it that the text names. An entry is named when its identity
 *   value appears in the text (case, accents and punctuation folded).
 *
 * The oracle never invents an entry the run did not save; an entry the run read but dropped (the
 * row gate, a cut) is unknown to it. Counts of what it answered are kept (stats()).
 */
final class ReplayOracle
{
    /** @var array<string, list<array<string, string>>> page url => the entries the run read there */
    private array $pages = [];
    /** @var array<string, list<array{folded: string, entry: array<string, string>, digits: list<string>}>> page url => its named entries */
    private array $named = [];
    /** @var array<string, list<string>> query => listing urls it led to, in frontier order */
    private array $organic = [];
    /** @var array<string, list<array<string, mixed>>> query => maps places */
    private array $maps = [];
    /** @var array<string, int> */
    private array $stats = ['listing_reads' => 0, 'listing_reads_answered' => 0, 'listing_entries' => 0,
        'record_reads' => 0, 'record_reads_answered' => 0, 'serp_organic' => 0, 'serp_maps' => 0];

    /** @param array<string, string> $fieldTypes field => type, in schema order */
    private function __construct(private readonly string $identityField, private readonly array $fieldTypes)
    {
        $this->fields = array_keys($fieldTypes);
    }

    /** @var list<string> */
    private readonly array $fields;

    /**
     * @param list<DatasetRow> $rows the run's rows
     * @param array{cursors?: list<array>} $frontier the run's frontier
     * @param list<array{name: string, type?: string, role?: string}> $schema the dataset's
     */
    public static function fromRun(array $rows, array $frontier, array $schema): self
    {
        $identity = null;
        $types = [];
        foreach ($schema as $f) {
            $types[(string) $f['name']] = (string) ($f['type'] ?? 'string');
            if (($f['role'] ?? '') === 'identity' && $identity === null) { $identity = (string) $f['name']; }
        }
        $o = new self($identity ?? (string) array_key_first($types), $types);
        foreach ($rows as $row) { $o->addRow($row); }
        $o->index();
        $cursors = (array) ($frontier['cursors'] ?? []);
        $byId = [];
        foreach ($cursors as $c) { $byId[(string) $c['id']] = $c; }
        foreach ($cursors as $c) {
            $parent = $byId[(string) ($c['parent'] ?? '')] ?? null;
            if ($parent !== null && ($parent['kind'] ?? '') === 'serp_query' && ($c['kind'] ?? '') === 'listing') {
                $o->organic[(string) $parent['value']][] = (string) $c['value'];
            }
        }
        return $o;
    }

    private function addRow(DatasetRow $row): void
    {
        // Each url the row was read on: the values read there, and the entry's own link from its sighting.
        $byUrl = [];
        foreach ($row->fieldSources as $field => $seen) {
            if (!in_array($field, $this->fields, true)) { continue; }
            foreach ((array) $seen as $e) {
                $url = is_array($e) ? (string) ($e['url'] ?? '') : '';
                $v = is_array($e) && is_scalar($e['value'] ?? null) ? (string) $e['value'] : '';
                if ($url === '' || $v === '' || isset($byUrl[$url][$field])) { continue; }
                $byUrl[$url][$field] = $v;
            }
        }
        foreach (array_merge([$row->source], $row->sources) as $s) {
            $url = is_array($s) ? (string) ($s['url'] ?? '') : '';
            if ($url !== '' && isset($byUrl[$url]) && (string) ($s['detail_url'] ?? '') !== '') {
                $byUrl[$url]['_detail_url'] = (string) $s['detail_url'];
            }
        }
        // A page that gave only other fields (an entry's own page read for its phone) named the
        // entry all the same: it is known by the row's name.
        $name = $row->fields[$this->identityField] ?? null;
        foreach ($byUrl as $url => $entry) {
            if (!isset($entry[$this->identityField])) {
                if (!is_scalar($name) || (string) $name === '') { continue; }
                $entry = [$this->identityField => (string) $name] + $entry;
            }
            $this->pages[$url][] = $entry;
        }
        if (($row->source['source'] ?? '') === 'maps' && (string) ($row->source['query'] ?? '') !== '') {
            $url = (string) ($row->source['url'] ?? '');
            $e = $byUrl[$url] ?? [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $this->maps[(string) $row->source['query']][] = array_filter([
                'title' => $e[$this->identityField] ?? ($row->fields[$this->identityField] ?? null),
                'phone' => $this->first($e, 'phone'),
                'website' => $this->first($e, 'url'),
                'cid' => $q['cid'] ?? null,
                'link' => isset($q['cid']) ? null : $url,
            ], static fn($v): bool => $v !== null && $v !== '');
        }
    }

    /** The value read on that page for the first field of a type (phone, url). */
    private function first(array $entry, string $type): ?string
    {
        foreach ($this->fieldTypes as $name => $t) {
            if ($t === $type && isset($entry[$name])) { return $entry[$name]; }
        }
        return null;
    }

    private function index(): void
    {
        $this->named = [];
        foreach ($this->pages as $url => $entries) {
            foreach ($entries as $e) {
                $folded = self::fold((string) ($e[$this->identityField] ?? ''));
                if ($folded === '') { continue; }
                $digits = [];
                foreach ($e as $k => $v) {
                    $d = preg_replace('/\D/', '', (string) $v) ?? '';
                    if ($k !== '_detail_url' && strlen($d) >= 8) { $digits[] = substr($d, -8); }
                }
                $this->named[$url][] = ['folded' => $folded, 'entry' => $e, 'digits' => $digits];
            }
        }
        ksort($this->named);
    }

    // ── The search API ──────────────────────────────────────────────────────────

    /** The /serp answer for a query: its listing urls (organic) or its places (maps). Page 2 and later: none. */
    public function serp(string $query, string $type, int $page): array
    {
        if ($page > 1) {
            return $type === 'maps' ? ['maps_results' => []] : ['organic_results' => []];
        }
        if ($type === 'maps') {
            $this->stats['serp_maps']++;
            $places = $this->maps[$query] ?? [];
            foreach ($places as $i => &$p) { $p['position'] = $i + 1; }
            return ['maps_results' => $places];
        }
        $this->stats['serp_organic']++;
        $out = [];
        foreach ($this->organic[$query] ?? [] as $i => $url) {
            $out[] = ['title' => $url, 'link' => $url, 'description' => '', 'position' => $i + 1];
        }
        return ['organic_results' => $out];
    }

    // ── The reading LLM ─────────────────────────────────────────────────────────

    /** @return list<array<string, string>> the entries of a listing page the text names */
    public function rows(string $text): array
    {
        $this->stats['listing_reads']++;
        [$url, $hits] = $this->bestPage(self::fold($text), self::digits($text));
        if ($url === null) { return []; }
        $this->stats['listing_reads_answered']++;
        $this->stats['listing_entries'] += count($hits);
        return array_map(fn(array $e): array => $e + array_fill_keys($this->fields, '') + ['_detail_url' => ''], $hits);
    }

    /** @return array<string, string> the record a page's text describes, [] when it names none */
    public function record(string $text): array
    {
        $this->stats['record_reads']++;
        $folded = self::fold($text);
        $digits = self::digits($text);
        $best = null;
        $bestScore = [0, 0, 0];
        foreach ($this->named as $url => $entries) {
            foreach ($entries as $n) {
                if (!str_contains($folded, $n['folded'])) { continue; }
                $phones = count(array_filter($n['digits'], static fn(string $d): bool => str_contains($digits, $d)));
                // The most values the text shows, then a page of one entry (its own page), then fewest entries.
                $score = [$phones + count($n['entry']), count($entries) === 1 ? 1 : 0, -count($entries)];
                if ($score > $bestScore) { [$best, $bestScore] = [$n['entry'], $score]; }
            }
        }
        if ($best === null) { return []; }
        $this->stats['record_reads_answered']++;
        unset($best['_detail_url']);
        return $best;
    }

    /** @return array{0: ?string, 1: list<array<string, string>>} the page whose entries the text names most, and those entries */
    private function bestPage(string $folded, string $digits): array
    {
        $bestUrl = null;
        $best = [];
        foreach ($this->named as $url => $entries) {
            $hits = [];
            foreach ($entries as $n) {
                if (str_contains($folded, $n['folded'])) { $hits[] = $n['entry']; }
            }
            if (count($hits) > count($best)) { [$bestUrl, $best] = [(string) $url, $hits]; }
        }
        return [$bestUrl, $best];
    }

    /** @return array<string, int> */
    public function stats(): array
    {
        return $this->stats;
    }

    /** Lower case, accents and punctuation folded to single spaces, padded so words match whole. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (class_exists(\Normalizer::class)) {
            $s = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s) ?? $s;
        }
        $s = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '');
        return $s === '' ? '' : " $s ";
    }

    private static function digits(string $s): string
    {
        return preg_replace('/\D/', '', $s) ?? '';
    }
}
